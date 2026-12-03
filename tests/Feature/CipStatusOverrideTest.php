<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipEvent;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\Assignments;
use App\Support\Cip\Engine;
use App\Support\Cip\PersonStatus;
use App\Support\Cip\Phase;
use App\Support\Cip\PostApproval;
use App\Support\Cip\Status;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CipStatusOverrideTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
    }

    private function user(string $accountType): User
    {
        $user = User::factory()->create([
            'name' => 'Ada Admin',
            'status' => 'approved',
            'account_type' => $accountType,
        ]);
        $user->forceFill([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'onboarding_completed_at' => now(),
        ])->save();

        return $user;
    }

    private function application(User $creator): CipApplication
    {
        $provider = CipProvider::firstOrCreate(['code' => 'GAL'], ['name' => 'Galaxy']);
        $application = Applications::create($provider, $creator);
        CipPerson::create([
            'application_id' => $application->id,
            'role' => CipPerson::ROLE_MAIN_APPLICANT,
            'first_name' => 'Chen',
            'last_name' => 'Wei',
        ]);

        return $application;
    }

    public function test_an_administrator_can_pull_approved_back_to_assessment_feedback(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($admin);
        $application->forceFill([
            'status' => Status::GRANTED,
            'decision' => CipApplication::DECISION_GRANTED,
            'decided_at' => '2026-08-10',
            'phase' => Phase::POST_APPROVAL,
        ])->save();

        $this->actingAs($admin)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/status', [
                'status' => Status::ASSESSMENT_FEEDBACK,
                'note' => 'The Unit asked for another scan.',
            ])
            ->assertOk()
            ->assertJsonPath('application.status', Status::ASSESSMENT_FEEDBACK)
            ->assertJsonPath('application.phase', Phase::PRE_APPROVAL);

        $fresh = $application->fresh();
        $this->assertSame(Status::ASSESSMENT_FEEDBACK, $fresh->status);
        $this->assertNull($fresh->decision);
        $this->assertSame(Phase::PRE_APPROVAL, $fresh->phase);

        $event = CipEvent::query()->where('action', 'status_changed')->latest('id')->first();
        $this->assertTrue($event->meta['override'] ?? false);
        $this->assertSame(Status::GRANTED, $event->from_status);
        $this->assertSame(Status::ASSESSMENT_FEEDBACK, $event->to_status);
        $this->assertSame('The Unit asked for another scan.', $event->meta['note']);

        // The sentence and the reason are separate fields. They used to be one
        // string joined by a colon, which ran the fact and somebody's own
        // words together into a line that was hard to read at a glance.
        $this->actingAs($admin)
            ->getJson('/portal/cip/applications/'.$application->uuid.'/events')
            ->assertOk()
            ->assertJsonPath(
                'events.0.what',
                'Ada Admin overrode the status from Approved to Assessment Feedback',
            )
            ->assertJsonPath('events.0.reason', 'The Unit asked for another scan.');
    }

    public function test_an_administrator_overrides_without_a_reason(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($admin);
        $application->forceFill(['status' => Status::GRANTED])->save();

        $this->actingAs($admin)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/status', [
                'status' => Status::ASSESSMENT_FEEDBACK,
            ])
            ->assertOk();

        // The firm's administrators skip the reason; the pull back is still
        // an override on the trail.
        $this->assertSame(Status::ASSESSMENT_FEEDBACK, $application->fresh()->status);
    }

    /** Overrides are the administrators' alone, in both lanes. */
    public function test_an_officer_cannot_pull_a_status_backwards_even_with_a_reason(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $officer->forceFill(['name' => 'Rita Reviewer'])->save();
        $application = $this->application($admin);
        $application->forceFill(['status' => Status::GRANTED])->save();
        Assignments::assign($application->fresh(), $officer, $admin);

        $this->assertSame([], Engine::availableOverrides($application->fresh(), $officer));
        // Nor shown the list greyed out: overrides are not theirs to see.
        $this->assertSame([], Engine::lockedStatuses($application->fresh(), $officer));

        $this->actingAs($officer)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/status', [
                'status' => Status::ASSESSMENT_FEEDBACK,
                'note' => 'The Unit asked for another scan.',
            ])
            ->assertForbidden();

        $this->assertSame(Status::GRANTED, $application->fresh()->status);
    }

    public function test_an_officer_may_still_move_forward_along_the_map(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $application = $this->application($admin);
        Assignments::assign($application->fresh(), $officer, $admin);

        $this->actingAs($officer)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/status', [
                'status' => Status::REVIEW_APPLICATION,
            ])
            ->assertOk()
            ->assertJsonPath('application.status', Status::REVIEW_APPLICATION);
    }

    public function test_an_officer_cannot_jump_off_the_lifecycle_map(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $application = $this->application($admin);
        Assignments::assign($application->fresh(), $officer, $admin);
        $this->assertSame(Status::REVIEW_APPLICATION, $application->fresh()->status);

        $this->actingAs($officer)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/status', [
                'status' => Status::UPDATE_REQUIRED,
                'note' => 'The provider already owes a replacement scan.',
            ])
            ->assertForbidden();

        $this->assertSame(Status::REVIEW_APPLICATION, $application->fresh()->status);

        // The administrator may.
        $this->actingAs($admin)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/status', [
                'status' => Status::UPDATE_REQUIRED,
                'note' => 'The provider already owes a replacement scan.',
            ])
            ->assertOk()
            ->assertJsonPath('application.status', Status::UPDATE_REQUIRED);
    }

    /**
     * A person's own outcome, and taking it back.
     *
     * Setting it is a mapped move, the officer's as much as an
     * administrator's. Taking it back is the override, and that is the
     * administrator's alone. Neither may type a status the documents or the
     * application decide; see CipPersonStatusTest for those rules.
     */
    public function test_an_officer_may_set_a_person_apart_but_only_an_administrator_pulls_them_back(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $application = $this->application($admin);
        $application->forceFill([
            'status' => Status::GRANTED,
            'decision' => CipApplication::DECISION_GRANTED,
        ])->save();
        Assignments::assign($application->fresh(), $officer, $admin);
        PostApproval::enter($application->fresh(), $admin);

        // A dependant: the main applicant's status is the application's own.
        $person = \App\Models\CipPerson::create([
            'application_id' => $application->id,
            'role' => \App\Models\CipPerson::ROLE_DEPENDENT,
            'relationship' => \App\Models\CipPerson::RELATIONSHIP_SPOUSE,
            'first_name' => 'Amira',
            'last_name' => 'Haddad',
            'date_of_birth' => now()->subYears(38),
        ]);
        PersonStatus::settle($application->fresh());
        $person = $person->fresh();
        $this->assertSame(PersonStatus::POST_APPROVAL, $person->post_approval_status);

        $this->actingAs($officer)
            ->postJson('/portal/cip/people/'.$person->uuid.'/status', [
                'status' => PersonStatus::POST_DENIED,
            ])
            ->assertOk()
            ->assertJsonPath('application.dependents.0.status', PersonStatus::POST_DENIED)
            ->assertJsonPath('application.dependents.0.statusApart', true);

        $this->actingAs($officer)
            ->postJson('/portal/cip/people/'.$person->uuid.'/status', [
                'status' => PersonStatus::POST_APPROVAL,
            ])
            ->assertForbidden();
        $this->assertNotNull($person->fresh()->post_approval_apart);

        $this->actingAs($admin)
            ->postJson('/portal/cip/people/'.$person->uuid.'/status', [
                'status' => PersonStatus::POST_APPROVAL,
            ])
            ->assertOk()
            ->assertJsonPath('application.dependents.0.status', PersonStatus::POST_APPROVAL)
            ->assertJsonPath('application.dependents.0.statusApart', false);

        $this->assertNull($person->fresh()->post_approval_apart);

        // A status nobody types: the person's documents decide it.
        $this->actingAs($admin)
            ->postJson('/portal/cip/people/'.$person->uuid.'/status', [
                'status' => PersonStatus::APPLY_FOR_COR,
            ])
            ->assertStatus(422);
    }
}
