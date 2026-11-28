<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipDocument;
use App\Models\CipProvider;
use App\Models\Company;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\Phase;
use App\Support\Cip\Status;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * New Client: a client profile, not an application. No checklist, no
 * requirement gates, any status by hand, its own number series.
 */
class CipClientProfileTest extends TestCase
{
    use RefreshDatabase;

    private ?CipProvider $provider = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
    }

    private function user(string $type, string $email = 'ada@example.com'): User
    {
        $user = User::create(['name' => 'Ada Admin', 'email' => $email, 'password' => bcrypt('password12345')]);
        $user->forceFill([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'onboarding_completed_at' => now(), 'status' => 'approved', 'account_type' => $type,
        ])->save();

        return $user;
    }

    private function create(User $actor, array $body = [])
    {
        if ($this->provider === null) {
            $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy', 'created_by' => $actor->id]);
            $this->provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL', 'company_id' => $company->id]);
        }

        return $this->actingAs($actor)->postJson('/portal/cip/client-profiles', $body + [
            'firstName' => 'Chen', 'lastName' => 'Wei', 'email' => 'chen@example.com',
            'phone' => '+1 868 555 0100', 'providerId' => $this->provider->uuid,
        ]);
    }

    private function record(User $actor, CipApplication $application): array
    {
        $json = $this->actingAs($actor)->getJson('/portal/cip/applications/'.$application->uuid)->assertOk()->json();

        return $json['application'] ?? $json;
    }

    public function test_a_new_client_is_a_profile_with_its_own_number_and_no_checklist(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);

        $body = $this->create($staff)->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $this->assertTrue($application->isClientProfile());
        $this->assertSame(Status::NEW, $application->status);
        $this->assertSame(Phase::PRE_APPROVAL, $application->phase);
        $this->assertSame('GAL-CL-'.now()->format('y').'-00001', $application->internal_number);
        $this->assertNotNull($application->client, 'a hub client is made for messaging and documents');
        $this->assertSame($application->client->uid, $body['clientUid']);
        $this->assertSame('+1 868 555 0100', $application->client->phone);
        $this->assertNotNull($application->folder_id, 'the client has a folder');

        $slots = fn () => CipDocument::whereIn('person_id', $application->people()->pluck('id'))->count();
        $this->assertSame(0, $slots(), 'no checklist slots at creation');

        // Opening the profile does not open a checklist either.
        $this->assertTrue($this->record($staff, $application)['isClientProfile']);
        $this->assertSame(0, $slots(), 'no checklist slots after opening');
    }

    public function test_application_numbers_are_not_used_up_by_clients(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $this->create($staff)->assertCreated();
        $this->create($staff, ['firstName' => 'Li'])->assertCreated();

        $application = DB::transaction(fn () => Applications::create($this->provider, $staff));

        $this->assertSame('GAL'.now()->format('y').'-00001', $application->internal_number);
    }

    public function test_any_status_can_be_set_by_hand_without_lane_changes_locks_or_emails(): void
    {
        Mail::fake();
        $staff = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        $application = CipApplication::where('uuid', $this->create($staff)->json('application.id'))->firstOrFail();

        // An officer can jump straight to a dated stage, a query and a decision.
        foreach ([Status::PENDING_COR, Status::GRANTED, Status::NON_COMPLIANT, Status::NEW] as $to) {
            $this->actingAs($officer)
                ->postJson('/portal/cip/applications/'.$application->uuid.'/status', ['status' => $to])
                ->assertOk();
            $application->refresh();
            $this->assertSame($to, $application->status);
            $this->assertSame(Phase::PRE_APPROVAL, $application->phase, 'a client never changes lane');
            $this->assertNull($application->locked_at, 'a client is never locked');
        }

        Mail::assertNothingQueued();
        Mail::assertNothingSent();
    }

    public function test_the_picker_offers_every_status_to_those_who_may_change_status(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = CipApplication::where('uuid', $this->create($staff)->json('application.id'))->firstOrFail();

        $record = $this->record($staff, $application);
        $offered = array_column($record['availableTransitions'], 'value');

        $this->assertContains(Status::GRANTED, $offered);
        $this->assertContains(Status::PENDING_NIC, $offered);
        $this->assertNotContains(Status::NEW, $offered, 'not the status it already has');
        $this->assertSame([], $record['availableOverrides']);
    }

    public function test_a_client_profiles_details_can_be_edited_without_the_application_form(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = CipApplication::where('uuid', $this->create($staff)->json('application.id'))->firstOrFail();

        $this->actingAs($staff)->patchJson('/portal/cip/client-profiles/'.$application->uuid, [
            'firstName' => 'Chen', 'lastName' => 'Wei-Lin', 'email' => 'chen.wl@example.com', 'phone' => '+1 868 555 0111',
        ])->assertOk();

        $application->refresh();
        $person = $application->people()->first();
        $this->assertSame('WEI-LIN', $person->last_name);
        $this->assertSame('chen.wl@example.com', $person->email);
        $this->assertSame('+1 868 555 0111', $application->client->phone);
        $this->assertDatabaseHas('cip_events', ['application_id' => $application->id, 'action' => 'client_profile_updated']);

        // An ordinary application is edited through its own form, not this one.
        $ordinary = DB::transaction(fn () => Applications::create($this->provider, $staff));
        $this->actingAs($staff)->patchJson('/portal/cip/client-profiles/'.$ordinary->uuid, [
            'firstName' => 'X', 'lastName' => 'Y',
        ])->assertNotFound();
    }

    public function test_a_client_needs_a_name_and_a_provider_the_reader_may_file_under(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);

        $this->create($staff, ['firstName' => ''])->assertStatus(422)->assertJsonValidationErrors('firstName');
        $this->create($staff, ['providerId' => 'not-a-provider'])->assertStatus(422);
        $this->assertSame(0, CipApplication::count());
    }
}
