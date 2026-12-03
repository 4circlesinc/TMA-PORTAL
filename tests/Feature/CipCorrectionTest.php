<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\FileItem;
use App\Models\Folder;
use App\Models\CipCorrection;
use App\Models\CipEvent;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\Phase;
use App\Support\Cip\Status;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Correction Required / Correction Received: the chip shows the pending
 * correction in place of the status, and the file itself never moves.
 */
class CipCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private ?Company $company = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
    }

    private function user(string $type, string $email = 'ada@example.com', string $name = 'Ada Admin'): User
    {
        $user = User::create(['name' => $name, 'email' => $email, 'password' => bcrypt('password12345')]);
        $user->forceFill([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'onboarding_completed_at' => now(), 'status' => 'approved',
            'account_type' => $type,
        ])->save();

        return $user;
    }

    private function application(User $staff, string $status, string $phase = Phase::PRE_APPROVAL): CipApplication
    {
        $this->company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy', 'created_by' => $staff->id]);
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL', 'company_id' => $this->company->id]);
        $application = Applications::create($provider, $staff);

        CipPerson::create([
            'application_id' => $application->id,
            'role' => CipPerson::ROLE_MAIN_APPLICANT,
            'first_name' => 'Chen', 'last_name' => 'Wei',
        ]);

        $application->forceFill([
            'status' => $status,
            'phase' => $phase,
            'decision' => $status === Status::GRANTED || $phase === Phase::POST_APPROVAL
                ? CipApplication::DECISION_GRANTED : null,
            'cip_number' => '10T1G12661P',
        ])->save();

        return $application->refresh();
    }

    private function request(User $actor, CipApplication $application, array $body = [])
    {
        return $this->actingAs($actor)->postJson(
            '/portal/cip/applications/'.$application->uuid.'/corrections',
            $body + ['document' => 'cor', 'requestedAt' => '2026-11-20', 'reason' => 'Surname misspelt'],
        );
    }

    private function show(User $actor, CipApplication $application): array
    {
        $json = $this->actingAs($actor)->getJson('/portal/cip/applications/'.$application->uuid)
            ->assertOk()->json();

        return $json['application'] ?? $json;
    }

    public function test_requesting_a_correction_flags_the_file_without_moving_its_status(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::GRANTED);

        $this->request($staff, $application)
            ->assertOk()
            ->assertJsonPath('application.correction.state', 'pending')
            ->assertJsonPath('application.canRequestCorrection', false)
            ->assertJsonPath('application.correction.label', 'Pending Correction')
            ->assertJsonPath('application.correction.documents', ['COR'])
            ->assertJsonPath('application.canReceiveCorrection', true);

        $this->assertSame(Status::GRANTED, $application->refresh()->status);
        $this->assertDatabaseHas('cip_corrections', [
            'application_id' => $application->id, 'document' => 'cor',
            'reason' => 'Surname misspelt', 'requested_by' => $staff->id, 'received_at' => null,
        ]);
        $this->assertDatabaseHas('cip_events', [
            'application_id' => $application->id, 'action' => CipEvent::ACTION_CORRECTION_REQUESTED,
        ]);
    }

    public function test_pending_corrections_are_a_tab_only_while_one_is_open(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::GRANTED);

        $this->actingAs($staff)
            ->getJson('/portal/cip/applications?facets=1')
            ->assertOk()
            ->assertJsonPath('phaseCounts.pending_correction', 0);

        $this->request($staff, $application)->assertOk();

        $open = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=pending_correction&facets=1')
            ->assertOk()
            ->assertJsonPath('phaseCounts.pending_correction', 1)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('applications.0.id', $application->uuid);

        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/corrections/received', [
                'document' => 'cor', 'receivedAt' => '2026-11-25', 'details' => 'Reissued',
            ])
            ->assertOk();

        $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=pending_correction&facets=1')
            ->assertOk()
            ->assertJsonPath('phaseCounts.pending_correction', 0)
            ->assertJsonPath('total', 0);
    }

    public function test_receiving_closes_the_request_and_the_file_still_progresses(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::GRANTED);
        $this->request($staff, $application)->assertOk();

        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/corrections/received', [
                'document' => 'cor', 'receivedAt' => '2026-11-25', 'details' => 'Reissued with corrected surname',
            ])
            ->assertOk()
            ->assertJsonPath('application.correction.state', 'received')
            ->assertJsonPath('application.correction.label', 'Correction Received')
            ->assertJsonPath('application.canReceiveCorrection', false)
            ->assertJsonPath('application.canRequestCorrection', true)
            ->assertJsonPath('application.corrections.0.requestedBy', 'Ada Admin')
            ->assertJsonPath('application.corrections.0.receivedBy', 'Ada Admin')
            ->assertJsonPath('application.corrections.0.receivedAt', '2026-11-25');

        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/status', ['status' => Status::POST_APPROVAL])
            ->assertOk();

        // The history survives the move.
        $payload = $this->show($staff, $application);
        $this->assertSame(Status::POST_APPROVAL, $payload['status']);
        $this->assertSame('2026-11-20', $payload['corrections'][0]['requestedAt']);
        $this->assertDatabaseHas('cip_events', [
            'application_id' => $application->id, 'action' => CipEvent::ACTION_CORRECTION_RECEIVED,
        ]);
    }

    public function test_a_correction_can_be_requested_at_any_post_approval_stage_alongside_another(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::PENDING_NIC, Phase::POST_APPROVAL);

        $this->request($staff, $application)->assertOk();
        $this->request($staff, $application, ['document' => 'passport'])
            ->assertOk()
            ->assertJsonPath('application.correction.documents', ['COR', 'Passport'])
            ->assertJsonPath('application.openCorrectionDocuments', ['cor', 'passport']);

        $this->assertSame(Status::PENDING_NIC, $application->refresh()->status);
    }

    public function test_corrections_are_refused_before_approval(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::PENDING_REVIEW);

        $this->request($staff, $application)->assertStatus(422)->assertJsonValidationErrors('document');
        $this->assertDatabaseCount('cip_corrections', 0);
    }

    public function test_receiving_without_an_open_request_is_refused(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::GRANTED);

        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$application->uuid.'/corrections/received', [
                'document' => 'nic', 'receivedAt' => '2026-11-25', 'details' => 'x',
            ])
            ->assertStatus(422);
    }

    public function test_an_unknown_document_is_refused(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::GRANTED);

        $this->request($staff, $application, ['document' => 'birth_certificate'])
            ->assertStatus(422)->assertJsonValidationErrors('document');
    }

    public function test_the_provider_side_sees_corrections_but_cannot_record_them(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::GRANTED);
        $this->request($staff, $application)->assertOk();

        $contact = $this->user(Role::CLIENT, 'gil@galaxy.example', 'Gil Contact');
        CompanyMember::create([
            'company_id' => $this->company->id, 'user_id' => $contact->id,
            'name' => 'Gil Contact', 'email' => 'gil@galaxy.example',
            'role' => 'member', 'status' => CompanyMember::STATUS_ACTIVE,
            'invited_by' => $staff->id,
        ]);

        $payload = $this->show($contact, $application);
        $this->assertSame('pending', $payload['correction']['state']);
        $this->assertFalse($payload['canRequestCorrection']);

        $this->request($contact, $application, ['document' => 'nic'])->assertForbidden();
    }

    public function test_the_provider_uploads_the_corrected_document_without_closing_the_correction(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::GRANTED);
        $this->request($staff, $application)->assertOk();

        $contact = $this->user(Role::CLIENT, 'gil@galaxy.example', 'Gil Contact');
        CompanyMember::create([
            'company_id' => $this->company->id, 'user_id' => $contact->id,
            'name' => 'Gil Contact', 'email' => 'gil@galaxy.example',
            'role' => 'member', 'status' => CompanyMember::STATUS_ACTIVE,
            'invited_by' => $staff->id,
        ]);

        $url = '/portal/cip/applications/'.$application->uuid.'/corrections/file';
        $headers = ['Accept' => 'application/json'];
        $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, '%PDF-1.4 corrected');

        $this->actingAs($staff)->post($url, ['document' => 'cor', 'file' => $pdf('cor-corrected.pdf')], $headers)->assertForbidden();
        $this->actingAs($contact)->post($url, [
            'document' => 'nic',
            'file' => $pdf('nic.pdf'),
        ], $headers)->assertStatus(422);

        $this->actingAs($contact)->post($url, ['document' => 'cor', 'file' => $pdf('cor-corrected.pdf')], $headers)
            ->assertOk()
            ->assertJsonPath('application.correction.state', 'pending')
            ->assertJsonPath('application.canUploadCorrection', true)
            ->assertJsonPath('application.corrections.0.fileName', 'cor-corrected (Correction).pdf');

        $this->assertSame(Status::GRANTED, $application->refresh()->status);
        $this->assertNotNull(CipCorrection::first()->file_id);
        $this->assertDatabaseHas('cip_corrections', [
            'application_id' => $application->id, 'document' => 'cor', 'received_at' => null,
        ]);
        $this->assertDatabaseHas('cip_events', [
            'application_id' => $application->id, 'action' => CipEvent::ACTION_CORRECTION_FILED,
        ]);
    }

    public function test_recording_receipt_files_the_attachment_in_the_applicants_folder(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::GRANTED);
        $this->request($staff, $application, ['document' => 'nic'])->assertOk();

        $this->actingAs($staff)->post('/portal/cip/applications/'.$application->uuid.'/corrections/received', [
            'document' => 'nic',
            'receivedAt' => '2026-11-29',
            'details' => 'Corrected certificate',
            'attachment' => UploadedFile::fake()->createWithContent('nic-corrected.pdf', '%PDF-1.4 nic'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('application.corrections.0.fileName', 'nic-corrected (Correction).pdf');

        $file = FileItem::query()->where('name', 'nic-corrected (Correction).pdf')->first();
        $this->assertNotNull($file);
        $this->assertSame('Main Applicant', Folder::find($file->folder_id)?->name);
        $this->assertSame($file->id, CipCorrection::first()->file_id);
        $this->assertSame(Status::GRANTED, $application->refresh()->status);
    }

    public function test_requesting_a_correction_files_the_attachment_in_the_applicants_folder(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::GRANTED);

        $this->actingAs($staff)->post('/portal/cip/applications/'.$application->uuid.'/corrections', [
            'document' => 'nic',
            'requestedAt' => '2026-11-20',
            'reason' => 'Name misspelt',
            'attachment' => UploadedFile::fake()->createWithContent('nic-to-correct.pdf', '%PDF-1.4 nic'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('application.corrections.0.fileName', 'nic-to-correct (Correction).pdf');

        $file = FileItem::query()->where('name', 'nic-to-correct (Correction).pdf')->first();
        $this->assertNotNull($file);
        $this->assertSame('Main Applicant', Folder::find($file->folder_id)?->name);
        $this->assertSame($file->id, CipCorrection::first()->file_id);
    }

    /** A dependant's COR is their own, and so is a correction of it. */
    public function test_a_dependant_has_corrections_of_their_own(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::POST_APPROVED, Phase::POST_APPROVAL);
        $spouse = CipPerson::create([
            'application_id' => $application->id,
            'role' => CipPerson::ROLE_DEPENDENT,
            'relationship' => CipPerson::RELATIONSHIP_SPOUSE,
            'first_name' => 'Mei', 'last_name' => 'Wei',
        ]);

        $this->request($staff, $application, ['personId' => $spouse->uuid])
            ->assertOk()
            ->assertJsonPath('application.correction', null)
            ->assertJsonPath('application.canRequestCorrection', true)
            ->assertJsonPath('application.personCorrections.'.$spouse->uuid.'.correction.state', 'pending')
            ->assertJsonPath('application.personCorrections.'.$spouse->uuid.'.canReceiveCorrection', true);

        $this->assertDatabaseHas('cip_corrections', ['application_id' => $application->id, 'person_id' => $spouse->id, 'document' => 'cor']);

        // The application's own COR correction is a separate one.
        $this->request($staff, $application)->assertOk()->assertJsonPath('application.correction.state', 'pending');

        // Receiving the dependant's closes theirs, not the application's.
        $this->actingAs($staff)->postJson('/portal/cip/applications/'.$application->uuid.'/corrections/received', [
            'document' => 'cor', 'receivedAt' => '2026-11-25', 'details' => 'Reissued', 'personId' => $spouse->uuid,
        ])->assertOk()
            ->assertJsonPath('application.correction.state', 'pending')
            ->assertJsonPath('application.personCorrections.'.$spouse->uuid.'.correction.state', 'received');
    }

    public function test_a_correction_cannot_name_somebody_on_another_file(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($staff, Status::POST_APPROVED, Phase::POST_APPROVAL);
        $other = Applications::create(CipProvider::first(), $staff);
        $stranger = CipPerson::create([
            'application_id' => $other->id, 'role' => CipPerson::ROLE_DEPENDENT, 'first_name' => 'Lee', 'last_name' => 'Wong',
        ]);

        $this->request($staff, $application, ['personId' => $stranger->uuid])->assertNotFound();
    }
}
