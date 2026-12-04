<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\Company;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\Engine;
use App\Support\Cip\Phase;
use App\Support\Cip\Review;
use App\Support\Cip\Status;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;
use Throwable;

/**
 * Withdrawn ends a file's processing. Only an administrator may take a
 * withdrawn file back to an open status; nobody, the system included, may
 * move it on by any other route.
 */
class CipWithdrawnTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
    }

    private function user(string $type, string $email): User
    {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => bcrypt('password12345')]);
        $user->forceFill([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'onboarding_completed_at' => now(), 'status' => 'approved',
            'account_type' => $type,
            'preferences' => $type === Role::ADMINISTRATOR ? ['notifyProviderCopies' => true] : null,
        ])->save();

        return $user;
    }

    private function application(User $staff, string $status, string $phase = Phase::PRE_APPROVAL): CipApplication
    {
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy', 'created_by' => $staff->id]);
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL', 'company_id' => $company->id]);
        $application = Applications::create($provider, $staff);

        CipPerson::create([
            'application_id' => $application->id,
            'role' => CipPerson::ROLE_MAIN_APPLICANT,
            'first_name' => 'Chen', 'last_name' => 'Wei',
        ]);

        $application->forceFill([
            'status' => $status,
            'phase' => $phase,
            'cip_number' => '10T1G12661P',
            'submitted_at' => '2026-02-01',
            'accepted_at' => '2026-02-18',
            'locked_at' => now(),
        ])->save();

        return $application->fresh();
    }

    public function test_staff_can_withdraw_an_open_file(): void
    {
        $officer = $this->user(Role::COMPLIANCE_OFFICER, 'olive@example.com');
        $application = $this->application($officer, Status::PENDING_REVIEW);

        $withdrawn = Engine::apply($application, Status::WITHDRAWN, $officer);

        $this->assertSame(Status::WITHDRAWN, $withdrawn->status);
        $this->assertSame('Withdrawn', Status::label(Status::WITHDRAWN));
    }

    public function test_a_withdrawn_file_has_no_next_step_for_anyone(): void
    {
        $officer = $this->user(Role::COMPLIANCE_OFFICER, 'olive@example.com');
        $application = $this->application($officer, Status::WITHDRAWN);

        $this->assertSame([], Engine::availableTransitions($application, $officer));

        foreach (Status::ALL as $to) {
            $this->assertFalse(Engine::canTransition($application, $to), "withdrawn must not move to {$to}");
        }
    }

    public function test_no_one_but_an_administrator_can_move_a_withdrawn_file_on(): void
    {
        $officer = $this->user(Role::COMPLIANCE_OFFICER, 'olive@example.com');
        $application = $this->application($officer, Status::WITHDRAWN);

        $this->assertThrowsType(InvalidArgumentException::class, fn () => Engine::apply($application, Status::PENDING_REVIEW, $officer));
        $this->assertThrowsType(AuthorizationException::class, fn () => Engine::set($application, Status::PENDING_REVIEW, $officer, ['note' => 'Reopen']));
        // The system (a null actor) is refused too: no checklist or scheduled job moves it.
        $this->assertThrowsType(AuthorizationException::class, fn () => Engine::set($application, Status::PENDING_REVIEW, null));
    }

    public function test_the_checklist_does_not_move_a_withdrawn_file(): void
    {
        $officer = $this->user(Role::COMPLIANCE_OFFICER, 'olive@example.com');
        $application = $this->application($officer, Status::WITHDRAWN);

        $settled = Review::settle($application, null);

        $this->assertSame(Status::WITHDRAWN, $settled->status);
    }

    public function test_an_administrator_can_reopen_a_withdrawn_file(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $application = $this->application($admin, Status::WITHDRAWN);

        $reopened = Engine::set($application, Status::PENDING_REVIEW, $admin, ['note' => 'Provider asked to resume']);

        $this->assertSame(Status::PENDING_REVIEW, $reopened->status);
    }

    public function test_withdrawing_a_post_approval_file_keeps_its_lane_and_decision(): void
    {
        $officer = $this->user(Role::COMPLIANCE_OFFICER, 'olive@example.com');
        $application = $this->application($officer, Status::APPLY_FOR_COR, Phase::POST_APPROVAL);
        $application->forceFill(['decision' => Status::GRANTED])->save();

        $withdrawn = Engine::apply($application->fresh(), Status::WITHDRAWN, $officer);

        $this->assertSame(Status::WITHDRAWN, $withdrawn->status);
        $this->assertSame(Phase::POST_APPROVAL, $withdrawn->phase);
        $this->assertSame(Status::GRANTED, $withdrawn->decision);
    }

    public function test_a_closed_file_cannot_be_withdrawn(): void
    {
        $officer = $this->user(Role::COMPLIANCE_OFFICER, 'olive@example.com');
        $application = $this->application($officer, Status::CLOSED, Phase::POST_APPROVAL);

        $this->assertFalse(Engine::canTransition($application, Status::WITHDRAWN));
    }

    public function test_a_withdrawn_file_is_archived_out_of_its_lane(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $application = $this->application($admin, Status::PENDING_REVIEW);
        Engine::apply($application, Status::WITHDRAWN, $admin);

        $archive = $this->actingAs($admin)
            ->getJson('/portal/cip/applications?phase=closed')
            ->assertOk()->json();
        $this->assertCount(1, $archive['applications']);
        $this->assertSame($application->uuid, $archive['applications'][0]['id']);

        $lane = $this->actingAs($admin)
            ->getJson('/portal/cip/applications?phase=pre_approval')
            ->assertOk()->json();
        $this->assertCount(0, $lane['applications']);
    }

    private function assertThrowsType(string $expected, callable $call): void
    {
        try {
            $call();
        } catch (Throwable $thrown) {
            $this->assertInstanceOf($expected, $thrown);

            return;
        }

        $this->fail("Expected {$expected} to be thrown.");
    }
}
