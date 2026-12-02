<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipDocument;
use App\Models\CipProvider;
use App\Models\Company;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\NewClientForm;
use App\Support\Clients\ClientCustomFields;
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
        // The definitions are memoised statically; one test's fields must not reach the next.
        ClientCustomFields::flush();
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
    public function test_a_new_client_keeps_every_field_from_the_form(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);

        $body = $this->create($staff, [
            'gender' => 'Female',
            'dateOfBirth' => '1990-04-12',
            'countryOfBirth' => 'Jamaica',
            'countryOfResidence' => 'Jamaica',
            'occupation' => 'Engineer',
            'passportNumber' => 'P1234567',
            'netWorth' => 2500000,
            'emailNotifications' => false,
            'investmentType' => array_key_first(\App\Support\Cip\InvestmentType::ALL),
            'sponsored' => 0,
            'cipNumber' => 'CIP-0042',
        ])->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $person = $application->people()->firstOrFail();
        $this->assertSame('Female', $person->gender);
        $this->assertSame('1990-04-12', $person->date_of_birth->toDateString());
        $this->assertSame('Jamaica', $person->country_of_residence);
        $this->assertSame('Engineer', $person->occupation);
        $this->assertSame('P1234567', $person->passport_number);
        $this->assertSame('2500000', (string) $person->net_worth);
        $this->assertFalse($person->email_notifications);
        $this->assertNotNull($person->region);
        $this->assertSame(array_key_first(\App\Support\Cip\InvestmentType::ALL), $application->investment_type);
        $this->assertFalse((bool) $application->sponsored);
        $this->assertSame('CIP-0042', $application->fresh()->cip_number);
    }

    public function test_an_administrator_decides_which_new_client_fields_are_required(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);

        $this->actingAs($admin)->putJson('/portal/cip/new-client-form', ['required' => ['gender', 'occupation']])
            ->assertOk()
            ->assertJsonPath('fields.0.key', 'passportPhoto');
        $this->assertSame(['gender', 'occupation'], NewClientForm::required());

        $this->create($admin)->assertStatus(422)->assertJsonValidationErrors(['gender', 'occupation']);
        $this->create($admin, ['gender' => 'Male', 'occupation' => 'Pilot'])->assertCreated();
    }

    public function test_only_an_administrator_changes_the_new_client_form(): void
    {
        $officer = $this->user(Role::REVIEWING_OFFICER);

        $this->actingAs($officer)->getJson('/portal/cip/new-client-form')->assertOk()
            ->assertJsonPath('canEdit', false);
        $this->actingAs($officer)->putJson('/portal/cip/new-client-form', ['required' => ['gender']])
            ->assertForbidden();
        $this->assertSame([], NewClientForm::required());
    }

    public function test_unknown_fields_cannot_be_made_required(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);

        $this->actingAs($admin)->putJson('/portal/cip/new-client-form', ['required' => ['gender', 'firstName', 'nope']])
            ->assertOk();
        $this->assertSame(['gender'], NewClientForm::required());
    }

    public function test_custom_client_fields_are_saved_and_required_ones_enforced(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $field = ClientCustomFields::create('Referral source', 'select', ['Website', 'Agent'], true);

        $this->create($admin)->assertStatus(422)->assertJsonValidationErrors('custom.'.$field['id']);

        $body = $this->create($admin, ['custom' => [$field['id'] => 'Agent']])->assertCreated()->json('application');

        $client = CipApplication::where('uuid', $body['id'])->firstOrFail()->client;
        $this->assertSame('Agent', $client->data[ClientCustomFields::VALUE_KEY][$field['id']] ?? null);
    }
    public function test_a_passport_photo_becomes_the_new_clients_face(): void
    {
        \Illuminate\Support\Facades\Storage::fake(config('filesystems.avatar_disk', 'public'));
        \Illuminate\Support\Facades\Storage::fake(config('filesystems.default'));
        $admin = $this->user(Role::ADMINISTRATOR);

        $img = imagecreatetruecolor(600, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 210, 220));
        $path = tempnam(sys_get_temp_dir(), 'cip').'.jpg';
        imagejpeg($img, $path, 90);
        $photo = new \Illuminate\Http\UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true);

        $this->create($admin);
        $body = $this->actingAs($admin)->post('/portal/cip/client-profiles', [
            'firstName' => 'Lena', 'lastName' => 'Park', 'providerId' => $this->provider->uuid,
            'passportPhoto' => $photo,
        ], ['Accept' => 'application/json'])->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $this->assertNotNull($application->people()->first()?->photo_url, 'the person wears the photo');
        $this->assertNotNull($application->client?->photo_url, 'the hub client wears the photo');

        // Filed in the applicant's folder under the slot's name, not only worn as a face.
        $person = $application->people()->first();
        $slot = CipDocument::where('person_id', $person->id)->where('type', 'passport_photo')->first();
        $this->assertNotNull($slot?->file, 'the photo is filed as a document');
        $this->assertSame('LENA PARK - Passport Photo.jpg', $slot->file->name);
        $this->assertSame($person->folder_id, $slot->file->folder_id);

        // Opened as an image with its filed name, not downloaded as an unnamed binary.
        $response = $this->actingAs($admin)->get('/portal/cip/people/'.$person->uuid.'/passport-photo')->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('LENA PARK - Passport Photo.jpg', (string) $response->headers->get('Content-Disposition'));
    }
    public function test_a_new_client_can_start_at_any_stage_and_status(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);

        $post = $this->create($admin, ['stage' => Phase::POST_APPROVAL, 'status' => Status::PENDING_NIC])
            ->assertCreated()->json('application');
        $file = CipApplication::where('uuid', $post['id'])->firstOrFail();
        $this->assertSame(Phase::POST_APPROVAL, $file->phase);
        $this->assertSame(Status::PENDING_NIC, $file->status);
        $this->assertTrue($file->isClientProfile());

        $pre = $this->create($admin, ['firstName' => 'Ana', 'stage' => Phase::PRE_APPROVAL, 'status' => Status::BACKGROUND_CHECK])
            ->assertCreated()->json('application');
        $file = CipApplication::where('uuid', $pre['id'])->firstOrFail();
        $this->assertSame(Phase::PRE_APPROVAL, $file->phase);
        $this->assertSame(Status::BACKGROUND_CHECK, $file->status);

        // A status from the other stage is refused rather than landing in the wrong lane.
        $this->create($admin, ['stage' => Phase::PRE_APPROVAL, 'status' => Status::PENDING_NIC])
            ->assertStatus(422)->assertJsonValidationErrors('status');

        // Statuses shared by both stages are allowed in either.
        $this->create($admin, ['firstName' => 'Bo', 'stage' => Phase::POST_APPROVAL, 'status' => Status::UPDATE_REQUIRED])
            ->assertCreated();
    }
}
