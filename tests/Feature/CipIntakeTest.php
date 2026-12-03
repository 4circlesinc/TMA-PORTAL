<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipApplicationAssignment;
use App\Models\CipDocument;
use App\Models\CipDocumentRequirement;
use App\Models\CipEvent;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\FileItem;
use App\Models\FileVersion;
use App\Models\Folder;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\AdditionalDocuments;
use App\Support\Cip\ApplicantType;
use App\Support\Cip\CipAccess;
use App\Support\Cip\Confirmation;
use App\Support\Cip\CorRequirements;
use App\Support\Cip\Countries;
use App\Support\Cip\Dependents;
use App\Support\Cip\DocumentSlots;
use App\Support\Cip\DocumentTypes;
use App\Support\Cip\Intake;
use App\Support\Cip\InvestmentType;
use App\Support\Cip\NicRequirements;
use App\Support\Cip\PassportPhoto;
use App\Support\Cip\PassportRequirements;
use App\Support\Cip\Phase;
use App\Support\Cip\Status;
use App\Support\Cip\Submission;
use App\Support\Cip\Tree;
use App\Support\Clients\ClientDirectory;
use App\Support\Files\FolderProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Intake (section 2 Application Creation, section 3 Investment Types).
 *
 * "All fields are required" is the brief's own sentence, so the interesting
 * cases are the refusals: a half-filled application must not reach the
 * caseload, and the two derived answers — the region and the internal number
 * — must come from the server whatever the form sends.
 */
class CipIntakeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
    }

    private function user(string $type): User
    {
        return User::factory()->create([
            'status' => 'approved',
            'account_type' => $type,
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'onboarding_completed_at' => now(),
            // Administrators start with provider-email copies off (Cip\Copies); these have them on.
            'preferences' => $type === Role::ADMINISTRATOR ? ['notifyProviderCopies' => true] : null,
        ]);
    }

    /**
     * A provider the way the product registers one: a company made a provider.
     *
     * Most fixtures go through a company because that is how staff create a
     * firm in the hub. The wizard also offers register rows with no company
     * (library sync, a deleted company that nullified the link) — those are
     * tested on their own, not by omitting the company here.
     */
    private function provider(string $code = 'GAL', ?Company $company = null): CipProvider
    {
        $company ??= Company::create([
            'uid' => strtolower($code).'-firm-'.uniqid(),
            'name' => $code.' Provider',
        ]);

        $provider = CipProvider::create([
            'name' => $code.' Provider',
            'code' => $code,
            'company_id' => $company->id,
        ]);

        return $provider;
    }

    /**
     * A real square image of a given size, as an upload.
     *
     * Drawn rather than fixtured: the rules are about pixel dimensions, and a
     * test that has to ship a 600×600 JPEG to prove 599 is refused proves it
     * badly. UploadedFile::fake()->image() would do the drawing, but not the
     * bytes — the validator reads them with GD.
     */
    private function photo(int $width = 600, ?int $height = null): UploadedFile
    {
        $img = imagecreatetruecolor($width, $height ?? $width);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 210, 220));

        $path = tempnam(sys_get_temp_dir(), 'cip').'.jpg';
        imagejpeg($img, $path, 90);

        return new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true);
    }

    /** A scanned document — the bytes are never inspected, only the size. */
    private function scan(string $name = 'scan.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 40, 'application/pdf');
    }

    /**
     * @return array<string, mixed>
     *
     * Flat rather than nested for the same reason the request is: this is a
     * multipart body, and `sponsor[firstName]` is how one carries a sponsor.
     */
    private function payload(CipProvider $provider, array $overrides = []): array
    {
        $merged = array_merge([
            'providerId' => $provider->uuid,
            'firstName' => 'John',
            'lastName' => 'Smith',
            'gender' => 'Male',
            'dateOfBirth' => '1985-04-12',
            'countryOfBirth' => 'Lebanon',
            'countryOfResidence' => 'United Arab Emirates',
            'occupation' => 'Engineer',
            'passportNumber' => 'X1234567',
            'passportPhoto' => $this->photo(),
            'investmentType' => InvestmentType::REAL_ESTATE,
            'sponsored' => '0',
        ], $this->cipRequiredDocumentFiles(
            ApplicantType::PRINCIPAL_APPLICANT,
            $overrides['phase'] ?? Phase::PRE_APPROVAL,
            $overrides['gender'] ?? 'Male',
            $overrides['investmentType'] ?? InvestmentType::REAL_ESTATE,
        ), $overrides);

        if (isset($merged['dependents']) && is_array($merged['dependents'])) {
            $phase = $merged['phase'] ?? Phase::PRE_APPROVAL;
            $merged['dependents'] = array_map(
                fn ($row) => is_array($row) ? $this->dependentPerson($row, $phase) : $row,
                $merged['dependents'],
            );
        }

        return $merged;
    }

    /**
     * A dependent row with the uploads Document Requirements asks of their type.
     *
     * @param  array<string, mixed>  $person
     * @return array<string, mixed>
     */
    private function dependentPerson(array $person, string $phase = Phase::PRE_APPROVAL): array
    {
        $relationship = $person['relationship'] ?? CipPerson::RELATIONSHIP_QUALIFIED;
        $type = $relationship === CipPerson::RELATIONSHIP_SPOUSE
            ? ApplicantType::SPOUSE
            : $this->dependentTypeFromDob($person['dateOfBirth'] ?? null);

        $photo = Intake::photoRequirement($type, $phase);
        $files = $this->cipRequiredDocumentFiles($type, $phase, $person['gender'] ?? 'Male');
        if ($photo?->required) {
            $files['passportPhoto'] = $this->photo();
        }

        return array_merge($files, $person);
    }

    private function dependentTypeFromDob(?string $dob): string
    {
        if (! $dob) {
            return ApplicantType::DEPENDENT_16_OVER;
        }

        $birth = Carbon::parse($dob);

        return $birth->copy()->addYears(ApplicantType::cutoff())->isAfter(now())
            ? ApplicantType::DEPENDENT_UNDER_16
            : ApplicantType::DEPENDENT_16_OVER;
    }

    /** The whole sponsor block section 4 asks for when Sponsored is Yes. */
    private function sponsor(array $overrides = []): array
    {
        return ['sponsor' => array_merge([
            'firstName' => 'Maryam',
            'lastName' => 'Haddad',
            'gender' => 'Female',
            'dateOfBirth' => '1960-02-02',
            'countryOfBirth' => 'Lebanon',
            'countryOfResidence' => 'Lebanon',
            'occupation' => 'Retired',
            'passportNumber' => 'S7654321',
            'passportPhoto' => $this->photo(),
        ], $this->cipRequiredDocumentFiles(ApplicantType::SPONSOR, Phase::PRE_APPROVAL, 'Female'), $overrides)];
    }

    /** Post the intake the way the form does — multipart, not JSON. */
    private function file(User $actor, array $payload)
    {
        return $this->actingAs($actor)
            ->post('/portal/cip/applications', $payload, ['Accept' => 'application/json']);
    }

    /**
     * The form's answers without the uploads.
     *
     * The real Edit application posts a filed slot as nothing at all — the
     * scan is already in the person's folder, and sending one is how a
     * replacement is offered. A test that re-posted the whole intake payload
     * would be refused for trying to replace a photo it never chose.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function edits(CipProvider $provider, array $overrides = []): array
    {
        return $this->cipWithoutUploads($this->payload($provider, $overrides));
    }

    /**
     * A reviewing officer on this file, when the test is about holding it
     * rather than merely seeing it. Seeing the caseload no longer requires
     * an assignment; tests that name a holder still write one.
     */
    private function holder(CipApplication $application): User
    {
        $officer = $this->user(Role::REVIEWING_OFFICER);

        CipApplicationAssignment::firstOrCreate([
            'application_id' => $application->id,
            'user_id' => $officer->id,
            'status' => CipApplicationAssignment::STATUS_ACTIVE,
        ], [
            'role' => 'reviewing_officer',
            'assigned_by' => $officer->id,
            'starts_at' => now(),
        ]);

        return $officer;
    }

    /** The same form, posted back at an application that already exists. */
    private function edit(User $actor, CipApplication $application, array $payload)
    {
        return $this->actingAs($actor)->post(
            '/portal/cip/applications/'.$application->uuid,
            $payload,
            ['Accept' => 'application/json'],
        );
    }

    public function test_the_additional_documents_box_takes_more_files_than_any_named_slot(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');
        $many = Intake::MAX_DOCUMENTS_PER_SLOT + 2;

        // Distinct bytes each: the filing drops a scan whose checksum is
        // already on the person, and that is a different rule from this one.
        $box = [];
        for ($i = 1; $i <= $many; $i++) {
            $box[] = UploadedFile::fake()->create("extra-{$i}.pdf", 40 + $i, 'application/pdf');
        }

        // The open box carries no cap: every paper nobody wrote a rule for
        // belongs here, and there are as many of those as there are.
        $application = $this->file($staff, $this->payload($provider, [
            'additionalDocuments' => $box,
        ]))->assertCreated()->json('application');

        $person = CipApplication::where('uuid', $application['id'])->firstOrFail()
            ->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $slot = CipDocument::where('person_id', $person->id)
            ->where('type', AdditionalDocuments::KEY)
            ->firstOrFail();

        $this->assertSame($many, FileItem::where('folder_id', $slot->file->folder_id)->count());

        // A named requirement is still a slot: the usual ceiling holds there.
        $bio = [];
        for ($i = 1; $i <= Intake::MAX_DOCUMENTS_PER_SLOT + 1; $i++) {
            $bio[] = UploadedFile::fake()->create("bio-{$i}.pdf", 40 + $i, 'application/pdf');
        }

        $this->file($staff, $this->payload($this->provider('ORB'), ['passportBioPage' => $bio]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('passportBioPage');
    }

    public function test_a_complete_application_is_filed_as_a_numbered_draft(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff,
            $this->payload($provider))
            ->assertCreated()
            ->json('application');

        // Section 7: numbered the moment it exists, and shown as the internal number
        // until a CIP number arrives.
        $this->assertSame('GAL'.now()->format('y').'-00001', $body['internalNumber']);
        $this->assertSame($body['internalNumber'], $body['number']);
        $this->assertNull($body['cipNumber']);

        // It starts in New Applications — the same queue the chip and the
        // dashboard name.
        $this->assertSame(Status::NEW, $body['status']);

        // The applicant is on it, or the number names nobody.
        $this->assertSame('JOHN SMITH', $body['applicant']['name']);
        $this->assertSame(1, $body['familySize']);
        $this->assertSame('F1', $body['familyLabel']);

        $person = CipPerson::query()
            ->where('role', CipPerson::ROLE_MAIN_APPLICANT)
            ->first();
        $this->assertNotNull($person);
        $this->assertSame('X1234567', $person->passport_number);
        $this->assertSame(
            [],
            $body['applicant']['outstanding'],
            'every Document Requirements required upload was filed with the application',
        );
    }

    public function test_the_region_is_derived_from_the_country_never_asked(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'countryOfResidence' => 'Saint Lucia',
            // A form that tried to dictate the region is ignored.
            'region' => 'Antarctica',
        ]))->assertCreated()->json('application');

        $this->assertSame('Caribbean', $body['applicant']['region']);
        $this->assertSame('Caribbean', Countries::region('Saint Lucia'));
    }

    public function test_the_main_applicants_net_worth_email_and_notification_choice_are_kept(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);

        $body = $this->file($staff, $this->payload($this->provider('GAL'), [
            'netWorth' => '2500000',
            'email' => 'applicant@example.com',
            'emailNotifications' => '0',
        ]))->assertCreated()->json('application');

        $this->assertSame('2500000', $body['applicant']['netWorth']);
        $this->assertSame('applicant@example.com', $body['applicant']['email']);
        $this->assertFalse($body['applicant']['emailNotifications']);

        // Encrypted at rest: the figure is not readable in the column.
        $raw = \DB::table('cip_people')->where('role', CipPerson::ROLE_MAIN_APPLICANT)->value('net_worth');
        $this->assertNotSame('2500000', $raw);
    }

    public function test_net_worth_and_email_are_optional_but_never_malformed(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider))->assertCreated()->json('application');
        $this->assertNull($body['applicant']['netWorth']);
        $this->assertTrue($body['applicant']['emailNotifications'], 'applicants are opted in until they opt out');

        $this->file($staff, $this->payload($provider, ['netWorth' => '-5', 'email' => 'not-an-email']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['netWorth', 'email']);
    }

    public function test_every_mandatory_field_is_refused_when_missing(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        // Section 2: "All fields are required."
        foreach ([
            'firstName', 'lastName', 'gender', 'dateOfBirth', 'countryOfBirth',
            'countryOfResidence', 'occupation', 'passportNumber', 'passportPhoto',
            'investmentType', 'sponsored',
        ] as $field) {
            $payload = $this->payload($provider);
            unset($payload[$field]);

            $this->file($staff,
                $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertSame(0, CipApplication::count(), 'no half-filled application should exist');
    }

    public function test_other_investment_type_must_say_what_it_is(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        // Section 3: choosing Other reveals a required "Specify Investment Type".
        $this->file($staff,
            $this->payload($provider, [
                'investmentType' => InvestmentType::OTHER,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('investmentTypeOther');

        $body = $this->file($staff,
            $this->payload($provider, [
                'investmentType' => InvestmentType::OTHER,
                'investmentTypeOther' => 'Government bond variant',
            ]))
            ->assertCreated()
            ->json('application');

        // The free text is what the record then calls itself.
        $this->assertSame('Government bond variant', $body['investmentType']);
    }

    public function test_enterprise_project_must_pick_a_category(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff,
            $this->payload($provider, [
                'investmentType' => InvestmentType::ENTERPRISE_PROJECT,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('investmentTypeOther');

        $this->file($staff,
            $this->payload($provider, [
                'investmentType' => InvestmentType::ENTERPRISE_PROJECT,
                'investmentTypeOther' => 'not-a-category',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('investmentTypeOther');

        $body = $this->file($staff,
            $this->payload($provider, [
                'investmentType' => InvestmentType::ENTERPRISE_PROJECT,
                'investmentTypeOther' => InvestmentType::ENTERPRISE_MARKETING,
            ]))
            ->assertCreated()
            ->json('application');

        $this->assertSame('Enterprise Project — Marketing', $body['investmentType']);
        $this->assertSame(InvestmentType::ENTERPRISE_PROJECT, $body['investmentTypeValue']);
        $this->assertSame(InvestmentType::ENTERPRISE_MARKETING, $body['investmentTypeOther']);
    }

    public function test_gender_and_country_come_from_the_offered_lists(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff,
            $this->payload($provider, ['gender' => 'Other']))
            ->assertStatus(422)->assertJsonValidationErrors('gender');

        $this->file($staff,
            $this->payload($provider, ['countryOfBirth' => 'Atlantis']))
            ->assertStatus(422)->assertJsonValidationErrors('countryOfBirth');

        $this->file($staff,
            $this->payload($provider, ['dateOfBirth' => now()->addYear()->toDateString()]))
            ->assertStatus(422)->assertJsonValidationErrors('dateOfBirth');
    }

    public function test_a_provider_contact_files_under_their_own_firm_only(): void
    {
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy']);
        $mine = $this->provider('GAL', $company);
        $theirs = $this->provider('BLU');

        $contact = $this->user(Role::CLIENT);
        CompanyMember::create([
            'company_id' => $company->id,
            'user_id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'role' => 'member',
            'status' => CompanyMember::STATUS_ACTIVE,
        ]);

        // The wizard offers them one firm, and says so.
        $form = $this->actingAs($contact)->getJson('/portal/cip/applications/form')
            ->assertOk()->json();
        $this->assertSame(['GAL Provider'], collect($form['providers'])->pluck('name')->all());
        $this->assertTrue($form['providerFixed']);

        // Section 1: Service Providers create applications.
        $this->file($contact,
            $this->payload($mine))
            ->assertCreated();

        // Another firm's code is not theirs to file under, even if named.
        $this->file($contact,
            $this->payload($theirs))
            ->assertStatus(422);
    }

    public function test_the_form_offers_each_provider_with_its_logo(): void
    {
        $logo = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy', 'logo_url' => 'https://example.test/galaxy.png']);
        $this->provider('GAL', $logo);
        $this->provider('BLU');

        $providers = collect($this->actingAs($this->user(Role::ADMINISTRATOR))
            ->getJson('/portal/cip/applications/form')->assertOk()->json('providers'))
            ->keyBy('code');

        $this->assertSame('https://example.test/galaxy.png', $providers['GAL']['logoUrl']);
        $this->assertNull($providers['BLU']['logoUrl']);
    }

    public function test_a_provider_contact_can_file_a_post_approval_application(): void
    {
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy']);
        $provider = $this->provider('GAL', $company);

        $contact = $this->user(Role::CLIENT);
        CompanyMember::create([
            'company_id' => $company->id,
            'user_id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'role' => 'member',
            'status' => CompanyMember::STATUS_ACTIVE,
        ]);

        // The post-approval form is theirs to open, not staff's alone.
        $this->actingAs($contact)
            ->getJson('/portal/cip/applications/form?phase='.Phase::POST_APPROVAL)
            ->assertOk();

        // A file approved before the portal saw it arrives with the Unit's
        // own number, and the provider side is who brings it in.
        $body = $this->file($contact, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12662P',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))
            ->assertCreated()
            ->json('application');

        $this->assertSame(Phase::POST_APPROVAL, $body['phase']);
        $this->assertSame(Status::POST_APPROVAL, $body['status']);

        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $this->assertSame(Phase::POST_APPROVAL, $application->phase);
        $this->assertSame('10T1G12662P', $application->cip_number);
        $this->assertSame($contact->id, $application->created_by);
    }

    public function test_a_private_client_files_under_the_private_bucket(): void
    {
        $private = $this->provider(CipProvider::PRIVATE_CLIENT_CODE);
        $account = $this->user(Role::CLIENT);
        Client::create(['uid' => 'asem', 'name' => 'Asem', 'user_id' => $account->id, 'data' => []]);

        $form = $this->actingAs($account)->getJson('/portal/cip/applications/form')->assertOk()->json();
        $this->assertSame(['PRI'], collect($form['providers'])->pluck('code')->all());

        $body = $this->file($account,
            $this->payload($private))
            ->assertCreated()->json('application');

        $this->assertStringStartsWith('PRI', $body['internalNumber']);
    }

    /**
     * Section 10, applied to the person who filed it: an officer's own
     * application is already theirs, and assignment is what starts the review.
     *
     * The client hub assignment is written too — section 8's column and the
     * Assigned tab read that list — so the officer who entered the file is
     * named on the worklist, not left as Unassigned beside a CIP-only row.
     */
    public function test_an_officer_who_files_an_application_is_given_it(): void
    {
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $provider = $this->provider('GAL');

        $body = $this->file($officer, $this->payload($provider))
            ->assertCreated()
            ->json('application');

        $application = CipApplication::query()->where('uuid', $body['id'])->firstOrFail();

        // They hold it, in the reviewing job, and the row says they gave it
        // to themselves rather than that it arrived from nowhere.
        $assignment = CipApplicationAssignment::query()
            ->where('application_id', $application->id)
            ->where('status', CipApplicationAssignment::STATUS_ACTIVE)
            ->firstOrFail();
        $this->assertSame($officer->id, $assignment->user_id);
        $this->assertSame(CipAccess::REVIEWING_OFFICER, $assignment->role);
        $this->assertSame($officer->id, $assignment->assigned_by);

        // The cache section 8's table reads agrees with the table that owns the answer.
        $this->assertSame($officer->id, $application->assigned_officer_id);

        // And the file is under way, not sitting in New Applications
        // pretending nobody has it.
        $this->assertSame(Status::REVIEW_APPLICATION, $application->status);

        // The same person on the client list the column and Assigned tab draw.
        $this->assertNotNull($application->client_id);
        $this->assertTrue(
            $application->client->assignments()->live()->where('user_id', $officer->id)->exists(),
        );
        $this->assertSame(
            $officer->name,
            $body['assignedTo'][0]['name'] ?? null,
        );
    }

    /**
     * A CRO who enters a post-approval file holds it the same way.
     *
     * Post-approval intake used to skip self-assign because the NEW-only
     * gate never fired after the status was already POST_APPROVAL, leaving
     * every officer-filed post-approval row as Unassigned.
     */
    public function test_an_officer_who_files_post_approval_is_given_it(): void
    {
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $provider = $this->provider('GAL');

        $body = $this->file($officer, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12999P',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))
            ->assertCreated()
            ->json('application');

        $application = CipApplication::query()->where('uuid', $body['id'])->firstOrFail();

        $this->assertSame(Status::POST_APPROVAL, $application->status);
        $this->assertSame($officer->id, $application->assigned_officer_id);
        $this->assertTrue(
            CipApplicationAssignment::query()
                ->where('application_id', $application->id)
                ->where('user_id', $officer->id)
                ->where('status', CipApplicationAssignment::STATUS_ACTIVE)
                ->exists(),
        );
        $this->assertTrue(
            $application->client->assignments()->live()->where('user_id', $officer->id)->exists(),
        );
        $this->assertSame($officer->name, $body['assignedTo'][0]['name'] ?? null);
    }

    /**
     * The queue New Applications exists to be.
     *
     * A service provider files applications and never carries one, so theirs
     * waits for an administrator to route it rather than being handed back to
     * the person outside the firm who sent it in.
     */
    public function test_a_provider_contacts_application_waits_to_be_assigned(): void
    {
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy']);
        $provider = $this->provider('GAL', $company);

        $contact = $this->user(Role::CLIENT);
        CompanyMember::create([
            'company_id' => $company->id,
            'user_id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'role' => 'member',
            'status' => CompanyMember::STATUS_ACTIVE,
        ]);

        $body = $this->file($contact, $this->payload($provider))
            ->assertCreated()
            ->json('application');

        $application = CipApplication::query()->where('uuid', $body['id'])->firstOrFail();

        $this->assertSame(0, CipApplicationAssignment::query()
            ->where('application_id', $application->id)->count());
        $this->assertNull($application->assigned_officer_id);
        $this->assertSame(Status::NEW, $application->status);
    }

    /**
     * An administrator filing on somebody's behalf is doing the routing, not
     * the reviewing, so the file stays theirs to hand out.
     */
    public function test_an_administrators_filing_is_not_assigned_to_themselves(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($admin, $this->payload($provider))
            ->assertCreated()
            ->json('application');

        $application = CipApplication::query()->where('uuid', $body['id'])->firstOrFail();

        $this->assertSame(0, CipApplicationAssignment::query()
            ->where('application_id', $application->id)->count());
        $this->assertSame(Status::NEW, $application->status);
    }

    public function test_a_post_approval_application_can_be_created_at_intake(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12661P',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))
            ->assertCreated()
            ->json('application');

        $this->assertSame(Phase::POST_APPROVAL, $body['phase']);
        $this->assertSame(Status::POST_APPROVAL, $body['status']);
        $this->assertNotNull($body['postApprovalAt']);

        $application = CipApplication::where('uuid', $body['id'])->first();
        $this->assertSame(Phase::POST_APPROVAL, $application->phase);
        $this->assertSame(Status::POST_APPROVAL, $application->status);
        $this->assertNotNull($application->post_approval_at);

        $main = $application->people()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->first();
        $this->assertTrue(
            $main->documents()->where('type', CorRequirements::OATH_OF_ALLEGIANCE)->whereNotNull('file_id')->exists()
        );
        $this->assertTrue(
            $main->documents()->where('type', CorRequirements::PROOF_OF_PAYMENT)->whereNotNull('file_id')->exists()
        );
        $this->assertTrue(
            $main->documents()->where('type', CorRequirements::LETTER_OF_CONFIRMATION)->exists(),
            'Real Estate COR documents belong on the post-approval checklist even when filed at intake.',
        );
        $this->assertFalse(
            $main->documents()->where('type', NicRequirements::R3_FORM)->exists(),
            'Stage 2 NIC documents wait until the COR has been received.',
        );
        $this->assertFalse(
            $main->documents()->where('type', PassportRequirements::EPP_FORM)->exists(),
            'Stage 3 passport documents wait until the NIC has been received.',
        );
    }

    public function test_post_approval_intake_demands_required_cor_documents(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $form = $this->actingAs($staff)
            ->getJson('/portal/cip/applications/form?phase=post_approval')
            ->assertOk()
            ->json('requirements.principal');
        $keys = collect($form)->pluck('key')->all();
        $this->assertContains(CorRequirements::OATH_OF_ALLEGIANCE, $keys);
        $this->assertNotContains(NicRequirements::R3_FORM, $keys);
        $this->assertNotContains(PassportRequirements::EPP_FORM, $keys);

        $payload = $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12663P',
        ]);
        unset($payload['oathOfAllegiance'], $payload['proofOfPayment']);

        $this->file($staff, $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['oathOfAllegiance', 'proofOfPayment']);
    }

    public function test_donation_post_approval_intake_does_not_demand_real_estate_documents(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12662P',
            'investmentType' => InvestmentType::NATIONAL_ECONOMIC_FUND,
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))
            ->assertCreated()
            ->json('application');

        $main = CipApplication::where('uuid', $body['id'])->first()
            ->people()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->first();

        $this->assertFalse(
            $main->documents()->where('type', CorRequirements::LETTER_OF_CONFIRMATION)->exists()
        );
    }

    /**
     * Section 7: a post-approval filing is named by the Unit's number from the
     * moment it exists.
     *
     * The file was approved before the portal saw it, so there is no
     * submission step left to record the number and nothing would ever move
     * it off the internal one.
     */
    public function test_post_approval_intake_records_the_cip_number(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            // Read off a letter, pasted with the spaces it came with.
            'cipNumber' => ' 10T1G 12664P ',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))
            ->assertCreated()
            ->json('application');

        $this->assertSame('10T1G12664P', $body['cipNumber']);
        $this->assertSame('10T1G12664P', $body['number']);

        $application = CipApplication::where('uuid', $body['id'])->first();
        $this->assertSame('10T1G12664P', $application->cip_number);
        $this->assertStringStartsWith('GAL', $application->internal_number);
        $this->assertTrue(
            $application->events()->where('action', CipEvent::ACTION_NUMBER_ASSIGNED)->exists(),
            'Adopting the Unit’s number is an audited event like recording one.',
        );
    }

    public function test_post_approval_intake_demands_the_cip_number(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cipNumber']);
    }

    /** One CIP number, one application — the rule submission already keeps. */
    public function test_post_approval_intake_refuses_a_cip_number_already_in_use(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12665P',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))->assertCreated();

        $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            // Same number, different case: the same number to everyone but
            // the database.
            'cipNumber' => '10t1g12665p',
            'firstName' => 'Mary',
            'passportNumber' => 'Z9999999',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cipNumber']);
    }

    /**
     * A pre-approval filing has no CIP number yet, so one sent early is a
     * mistake worth refusing rather than storing.
     */
    public function test_pre_approval_intake_refuses_a_cip_number_from_anyone_but_an_administrator(): void
    {
        // An officer: an administrator may enter the Unit's number at any
        // stage, a new filing included.
        $staff = $this->user(Role::REVIEWING_OFFICER);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, ['cipNumber' => '10T1G12666P']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cipNumber']);
    }

    /**
     * A number typed wrong at intake is fixed on the same form that took it.
     *
     * Post-approval files arrive numbered, so the digit read off a letter is
     * the one thing on them most likely to be a typo, and Edit application is
     * where somebody looking at the letter already is.
     */
    public function test_editing_a_post_approval_application_corrects_the_cip_number(): void
    {
        $provider = $this->provider('GAL');

        $body = $this->file($this->user(Role::ADMINISTRATOR), $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12670P',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->first();
        $officer = $this->holder($application);

        // The form is told it may ask, and put the recorded number back.
        $record = $this->actingAs($officer)
            ->getJson('/portal/cip/applications/'.$application->uuid)
            ->assertOk()->json('application');
        $this->assertSame('10T1G12670P', $record['cipNumber']);
        $this->assertTrue($record['canEditCipNumber']);

        $this->edit($officer, $application, $this->edits($provider, [
            'cipNumber' => '10T1G12671P',
        ]))->assertOk();

        $this->assertSame('10T1G12671P', $application->fresh()->cip_number);
        $this->assertTrue(
            $application->events()
                ->where('action', CipEvent::ACTION_NUMBER_ASSIGNED)
                ->get()
                ->contains(fn ($e) => ($e->meta['previous'] ?? null) === '10T1G12670P'),
            'A correction is audited with the number it replaced.',
        );
    }

    /**
     * The whole firm may correct people on a post-approval file; the Unit's
     * identifier stays with the capability that owns it.
     *
     * Nothing reachable today sits in the gap — the scope keeps a plain
     * employee off CIP rows entirely, and every account type that can open
     * the form holds cip.compliance. This pins the guard rather than the
     * gap, so widening who may edit a post-approval file later cannot
     * quietly widen who may renumber it: {@see Submission::correct} is the
     * only way in, and it asks.
     */
    public function test_correcting_the_cip_number_needs_the_compliance_capability(): void
    {
        $provider = $this->provider('GAL');

        $body = $this->file($this->user(Role::ADMINISTRATOR), $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12672P',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->first();
        $employee = $this->user(Role::EMPLOYEE);

        $this->assertFalse(
            CipAccess::can($employee, 'cip.compliance'),
            'An employee holds no compliance capability, so the form must not offer them the field.',
        );

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('You cannot change this application’s CIP number.');
        Submission::correct($application, $employee, '10T1G12673P');
    }

    /**
     * Identity is an administrator's to change, on the intake form too.
     *
     * The form is the other door onto the eight fields the person-edit
     * request governs — name, date of birth, passport number and the rest.
     * Leaving it open would mean an officer refused at one door and waved
     * through at the other, so a change here is refused and they ask instead.
     */
    /**
     * Typing into a new application is not editing somebody's identity.
     *
     * The wizard autosaves onto a DRAFT row and PATCHes it on every save, so
     * the applicant's own name arrives as a "change" to what is already there.
     * Guarding that asked an administrator for permission to fill in the form,
     * and nobody else could file at all.
     */
    public function test_the_provider_side_can_type_the_applicant_details_on_its_own_draft(): void
    {
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy']);
        $provider = $this->provider('GAL', $company);

        $contact = $this->user(Role::CLIENT);
        CompanyMember::create([
            'company_id' => $company->id,
            'user_id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'role' => 'member',
            'status' => CompanyMember::STATUS_ACTIVE,
        ]);

        $draft = Intake::createDraft($provider, $contact, [
            'firstName' => 'Vernon',
            'lastName' => 'Francis',
            'dateOfBirth' => '1990-01-01',
        ]);
        $this->assertSame(Status::DRAFT, $draft->fresh()->status);

        // Correcting a date of birth they typed a moment ago is filling in
        // the form, not amending a filing.
        //
        // Through the autosave door the wizard actually uses. POSTing the
        // application itself files the draft (3109a819) and rightly asks for
        // the whole document set, which is a different question from whether
        // the identity guard lets a provider contact type their own answers.
        Intake::update($draft->fresh('people'), $contact, $this->edits($provider, [
            'firstName' => 'Vernon',
            'lastName' => 'Francis',
            'dateOfBirth' => '1991-02-02',
        ]));

        $main = $draft->fresh('people')->people
            ->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);

        $this->assertSame('1991-02-02', $main->date_of_birth->toDateString());
        $this->assertSame(Status::DRAFT, $draft->fresh()->status);
    }

    /**
     * The identity guard, asked of itself.
     *
     * The wizard autosaves via the draft controller, which scopes by
     * created_by. What matters here is that the identity guard does not
     * refuse them on a draft, which is what blocked filing.
     */
    public function test_the_identity_guard_lets_anyone_type_details_on_a_draft(): void
    {
        $provider = $this->provider('GAL');
        $officer = $this->user(Role::REVIEWING_OFFICER);

        $draft = Intake::createDraft($provider, $officer, [
            'firstName' => 'Vernon',
            'lastName' => 'Francis',
            'dateOfBirth' => '1990-01-01',
        ]);
        $this->assertSame(Status::DRAFT, $draft->fresh()->status);

        Intake::update($draft->fresh('people'), $officer, $this->edits($provider, [
            'firstName' => 'Vernon',
            'lastName' => 'Francis',
            'dateOfBirth' => '1991-02-02',
        ]));

        $main = $draft->fresh('people')->people
            ->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $this->assertSame('1991-02-02', $main->date_of_birth->toDateString());
    }

    /**
     * The guard still stands the moment the filing exists.
     *
     * The draft carve-out must not become a way around it: once the
     * application is filed, identity is an administrator's to change.
     */
    public function test_the_identity_guard_still_refuses_once_the_application_is_filed(): void
    {
        $provider = $this->provider('GAL');

        $body = $this->file($this->user(Role::ADMINISTRATOR), $this->payload($provider))
            ->assertCreated()->json('application');
        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $this->assertNotSame(Status::DRAFT, $application->status);

        $officer = $this->holder($application);

        $this->edit($officer, $application, $this->edits($provider, [
            'occupation' => 'Architect',
        ]))->assertStatus(422);
    }

    public function test_an_officer_cannot_change_identity_on_the_edit_form(): void
    {
        $provider = $this->provider('GAL');

        $body = $this->file($this->user(Role::ADMINISTRATOR), $this->payload($provider))
            ->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->first();
        $officer = $this->holder($application);

        $this->edit($officer, $application, $this->edits($provider, ['occupation' => 'Architect']))
            ->assertStatus(422);

        $this->assertSame(
            'Engineer',
            $application->fresh()->people()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->first()->occupation,
        );

        // The same form, posted back untouched, is not a correction — so the
        // officer can still edit everything else on it.
        $this->edit($officer, $application, $this->edits($provider))->assertOk();
    }

    /**
     * Taking somebody off the file changes what the file can say.
     *
     * The one person still owing a paper is removed on Edit application:
     * everybody left is ready, and no document is left to judge that would
     * ever tell the application so. The edit reads the checklist itself.
     */
    public function test_removing_the_person_holding_the_package_moves_a_post_approval_file_on(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        \Illuminate\Support\Facades\Mail::fake();
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12681P',
        ]))->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();

        $this->edit($staff, $application, $this->edits($provider, [
            'cipNumber' => '10T1G12681P',
            'dependents' => [[
                'firstName' => 'Lina',
                'lastName' => 'Smith',
                'dateOfBirth' => '2016-09-09',
                'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
            ]],
        ]))->assertOk();

        // The main applicant hands everything over and has it accepted.
        $main = $application->fresh()->people()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->first();
        $slots = \App\Support\Cip\Review::constrainToPack(
            \App\Models\CipDocument::query()->where('person_id', $main->id)->where('required', true),
            \App\Support\Cip\Pack::COR,
            $application->fresh(),
        )->get();
        $this->assertNotEmpty($slots);

        foreach ($slots as $slot) {
            if (! $slot->file_id) {
                $upload = $slot->type === \App\Support\Cip\DocumentTypes::PASSPORT_PHOTO
                    ? UploadedFile::fake()->image('photo.jpg', 600, 600)
                    : UploadedFile::fake()->create($slot->type.'.pdf', 40, 'application/pdf');
                \App\Support\Cip\DocumentSlots::fill($main->fresh(['application', 'documents']), $slot->type, $upload, $staff);
            }
            if ($slot->fresh()->status !== \App\Support\Cip\DocumentStatus::READY_FOR_SUBMISSION) {
                $this->actingAs($staff)->postJson('/portal/cip/documents/'.$slot->uuid.'/approve')->assertOk();
            }
        }

        // Lina still owes hers, but a dependant walks on their own: the file
        // goes on on the main applicant's papers alone.
        $this->assertSame(Status::APPLY_FOR_COR, $application->fresh()->status);

        $this->edit($staff, $application->fresh(), $this->edits($provider, [
            'cipNumber' => '10T1G12681P',
            'dependents' => [],
        ]))->assertOk();

        $this->assertSame(Status::APPLY_FOR_COR, $application->fresh()->status);
        $this->assertSame(Status::APPLY_FOR_COR, $main->fresh()->post_approval_status);
    }

    /**
     * Post-approval Edit is the same form as a new post-approval filing.
     *
     * A dependent who was not on the file at intake can be added later —
     * the PAD tree and checklist have to open for them the same way they
     * would have at create, or they would be a name with nowhere to file.
     */
    public function test_editing_a_post_approval_application_can_add_a_dependent(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12680P',
        ]))->assertCreated()->json('application');

        $this->assertTrue($body['canEditApplication']);
        $this->assertSame([], $body['dependents']);

        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();

        $saved = $this->edit($staff, $application, $this->edits($provider, [
            'cipNumber' => '10T1G12680P',
            'dependents' => [[
                'firstName' => 'Lina',
                'lastName' => 'Smith',
                'dateOfBirth' => '2016-09-09',
                'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
            ]],
        ]))->assertOk()->json('application');

        $this->assertCount(1, $saved['dependents']);
        $this->assertSame('LINA SMITH', $saved['dependents'][0]['name']);

        $application->refresh()->load('people.documents');
        $lina = $application->people->firstWhere('role', CipPerson::ROLE_DEPENDENT);
        $this->assertNotNull($lina);
        // On the step the file itself is on, not a status of her own.
        $this->assertSame(Status::POST_APPROVAL, $application->status);
        $this->assertSame(Status::POST_APPROVAL, $lina->post_approval_status);
        $this->assertTrue(
            $lina->documents->isNotEmpty(),
            'A dependent added on Edit must get the post-approval checklist.',
        );

        $postRoot = Folder::find($application->post_approval_folder_id);
        $this->assertNotNull($postRoot);
        $this->assertContains(
            'Dependent 1',
            Folder::where('parent_id', $postRoot->id)->pluck('name')->all(),
        );
    }

    public function test_an_officer_can_add_a_dependent_on_post_approval_edit(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $provider = $this->provider('GAL');

        $body = $this->file($this->user(Role::ADMINISTRATOR), $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12681P',
        ]))->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $officer = $this->holder($application);

        $this->edit($officer, $application, $this->edits($provider, [
            'cipNumber' => '10T1G12681P',
            'dependents' => [[
                'firstName' => 'Omar',
                'lastName' => 'Smith',
                'dateOfBirth' => '2010-05-05',
                'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
            ]],
        ]))->assertOk();

        $this->assertSame(
            1,
            $application->fresh()->people()->where('role', CipPerson::ROLE_DEPENDENT)->count(),
        );
    }

    public function test_an_officer_cannot_change_a_dependents_identity_on_the_edit_form(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $provider = $this->provider('GAL');

        $body = $this->file($this->user(Role::ADMINISTRATOR), $this->payload($provider, [
            'dependents' => [[
                'firstName' => 'Lina',
                'lastName' => 'Smith',
                'dateOfBirth' => '2016-09-09',
                'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
            ]],
        ]))->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $officer = $this->holder($application);
        $linaId = $body['dependents'][0]['id'];

        $this->edit($officer, $application, $this->edits($provider, [
            'dependents' => [[
                'id' => $linaId,
                'firstName' => 'Lina',
                'lastName' => 'Jones',
                'dateOfBirth' => '2016-09-09',
                'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
            ]],
        ]))->assertStatus(422);

        $this->assertSame(
            'SMITH',
            $application->fresh()->people()->where('role', CipPerson::ROLE_DEPENDENT)->first()->last_name,
        );
    }

    public function test_the_provider_side_cannot_save_a_filed_post_approval_edit(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $company = Company::create(['uid' => 'galaxy-pad', 'name' => 'Galaxy PAD']);
        $provider = $this->provider('GAL', $company);

        $contact = $this->user(Role::CLIENT);
        CompanyMember::create([
            'company_id' => $company->id,
            'user_id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'role' => 'member',
            'status' => CompanyMember::STATUS_ACTIVE,
        ]);

        $body = $this->file($contact, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12682P',
        ]))->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $this->assertFalse(CipAccess::canEditApplication($contact, $application));

        $this->edit($contact, $application, $this->edits($provider, [
            'cipNumber' => '10T1G12682P',
            'occupation' => 'Architect',
        ]))->assertNotFound();
    }

    /**
     * Confirm submission freezes the scans, not the names.
     *
     * Edit application still offers the details, so Save has to land them.
     * A replacement scan in the same post is the one thing that must not.
     */
    public function test_a_locked_application_still_saves_a_detail_correction(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider))->assertCreated()->json('application');
        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $application->forceFill(['locked_at' => now()])->save();

        $this->edit($staff, $application, $this->edits($provider, [
            'firstName' => 'Jonathan',
            'occupation' => 'Retired Engineer',
        ]))->assertOk();

        $person = $application->fresh()->people()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->first();
        $this->assertSame('JONATHAN', $person->first_name);
        $this->assertSame('Retired Engineer', $person->occupation);
    }

    public function test_a_locked_application_still_refuses_a_replacement_scan(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider))->assertCreated()->json('application');
        $application = CipApplication::where('uuid', $body['id'])->firstOrFail();
        $application->forceFill(['locked_at' => now()])->save();

        $edit = $this->edits($provider, ['occupation' => 'Retired Engineer']);
        $edit['passportBioPage'] = [$this->scan('new-bio.pdf')];

        $this->edit($staff, $application, $edit)
            ->assertStatus(422)
            ->assertJsonPath('message', Confirmation::LOCKED_MESSAGE);

        $this->assertSame(
            'Engineer',
            $application->fresh()->people()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->first()->occupation,
        );
    }

    /** Re-posting the number the form was drawn with is not a change. */
    public function test_editing_without_touching_the_cip_number_leaves_it_alone(): void
    {
        $provider = $this->provider('GAL');

        $body = $this->file($this->user(Role::ADMINISTRATOR), $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12674P',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->first();
        // An administrator, because the occupation moves here and identity
        // fields are an administrator's to change — see the test below.
        $admin = $this->user(Role::ADMINISTRATOR);
        $before = $application->events()->where('action', CipEvent::ACTION_NUMBER_ASSIGNED)->count();

        $this->edit($admin, $application, $this->edits($provider, [
            'cipNumber' => '10T1G12674P',
            'occupation' => 'Architect',
        ]))->assertOk();

        $this->assertSame('10T1G12674P', $application->fresh()->cip_number);
        $this->assertSame('Architect', $application->fresh()->people()
            ->where('role', CipPerson::ROLE_MAIN_APPLICANT)->first()->occupation);
        $this->assertSame(
            $before,
            $application->events()->where('action', CipEvent::ACTION_NUMBER_ASSIGNED)->count(),
            'An unchanged number must not write an audit row on every save.',
        );
    }

    /** An empty box does not un-number a file the Unit has numbered. */
    public function test_editing_with_a_blank_cip_number_does_not_clear_it(): void
    {
        $provider = $this->provider('GAL');

        $body = $this->file($this->user(Role::ADMINISTRATOR), $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12675P',
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->first();
        $officer = $this->holder($application);

        $this->edit($officer, $application, $this->edits($provider, ['cipNumber' => '']))
            ->assertOk();

        $this->assertSame('10T1G12675P', $application->fresh()->cip_number);
    }

    /** A pre-approval file gets its number at submission, not on this form. */
    public function test_editing_a_pre_approval_application_refuses_a_cip_number(): void
    {
        $provider = $this->provider('GAL');

        $body = $this->file($this->user(Role::ADMINISTRATOR), $this->payload($provider))
            ->assertCreated()->json('application');

        $application = CipApplication::where('uuid', $body['id'])->first();
        $officer = $this->holder($application);

        $record = $this->actingAs($officer)
            ->getJson('/portal/cip/applications/'.$application->uuid)
            ->assertOk()->json('application');
        $this->assertNull($record['cipNumber']);

        $this->edit($officer, $application, $this->edits($provider, [
            'cipNumber' => '10T1G12676P',
        ]))->assertStatus(422);

        $this->assertNull($application->fresh()->cip_number);
    }

    public function test_intake_defaults_to_pre_approval_when_phase_is_omitted(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider))
            ->assertCreated()
            ->json('application');

        $this->assertSame(Phase::PRE_APPROVAL, $body['phase']);
        $this->assertNull($body['postApprovalAt']);
    }

    public function test_a_stranger_cannot_reach_the_wizard_at_all(): void
    {
        $stranger = $this->user(Role::CLIENT);
        $provider = $this->provider('GAL');

        // 404, not 403: the module does not exist for them.
        $this->actingAs($stranger)->getJson('/portal/cip/applications/form')->assertNotFound();
        $this->file($stranger,
            $this->payload($provider))
            ->assertNotFound();
    }

    public function test_the_module_flag_closes_intake_for_everyone(): void
    {
        config(['services.cip.enabled' => false]);
        $admin = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->actingAs($admin)->getJson('/portal/cip/applications/form')->assertNotFound();
        $this->file($admin,
            $this->payload($provider))
            ->assertNotFound();
    }

    public function test_the_passport_photo_becomes_the_applicants_profile_picture(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff,
            $this->payload($provider))
            ->assertCreated()->json('application');

        // One upload, two jobs: the picture drawn beside the applicant's name
        // is the photo that was filed. The API prefers the library file's
        // revisioned thumb so Upload new version and the Main applicant
        // panel stay on the same face; the 320px avatar still lives on the person.
        $person = CipPerson::firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $this->assertNotNull($person->photo_url);
        $this->assertStringStartsWith('/media/avatars/', $person->photo_url);
        $this->assertNotEmpty($body['applicant']['photoFile']['thumbUrl'] ?? null);
        $this->assertSame(
            $body['applicant']['photoFile']['thumbUrl'],
            $body['applicant']['photo'],
            'the drawn face is the filed passport-photo file',
        );

        // ...and the archival copy is kept separately, because the avatar is
        // 320px and what gets filed with the government cannot be.
        $this->assertNotNull($person->photo_path);
        Storage::disk(config('filesystems.avatar_disk', 'public'))->assertExists($person->photo_path);

        [$width] = getimagesizefromstring(
            (string) (PassportPhoto::read($person)['body'] ?? '')
        );
        $this->assertSame(600, $width, 'the filed photo keeps the resolution it arrived at');
    }

    /**
     * Replacing the passport photo actually replaces the face.
     *
     * filePhoto returns early when the slot is already filled, which is right
     * for an autosave re-sending a photo it already filed, but the Documents
     * list offers Upload new version on a filled photo slot precisely to
     * change it. Taking that door left the new bytes in the slot while
     * photo_path, the avatar and the client's face all still pointed at the
     * first photo, so every row went on drawing the old likeness.
     */
    public function test_uploading_a_new_passport_photo_replaces_the_likeness(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider))->assertCreated();

        $person = CipPerson::query()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->firstOrFail();
        $firstPath = $person->photo_path;
        $firstUrl = $person->photo_url;
        $slot = CipDocument::query()
            ->where('person_id', $person->id)
            ->where('type', DocumentTypes::PASSPORT_PHOTO)
            ->firstOrFail();
        $firstVersions = FileVersion::query()->where('file_id', $slot->file_id)->count();

        // A second, visibly different photo through the Documents list door.
        $this->actingAs($staff)
            ->post('/portal/cip/documents/'.$slot->uuid.'/file', [
                'file' => $this->photo(800),
            ])
            ->assertOk();

        $person->refresh();

        $this->assertNotSame($firstPath, $person->photo_path, 'the filed photo is the new one');
        $this->assertNotSame($firstUrl, $person->photo_url, 'the avatar is redrawn from the new bytes');
        // The slot keeps its file row and gains a version, which is how every
        // other replaced document in the portal records a new copy.
        $this->assertGreaterThan(
            $firstVersions,
            FileVersion::query()->where('file_id', $slot->fresh()->file_id)->count(),
            'the replacement is recorded as a new version of the filed photo',
        );

        [$width] = getimagesizefromstring((string) (PassportPhoto::read($person)['body'] ?? ''));
        $this->assertSame(800, $width, 'the replacement bytes are what is filed');

        // The applicant is the client, so the hub record follows the new face.
        $this->assertSame(
            $person->photo_url,
            $person->fresh()->application?->client?->photo_url,
            "the client's face follows the applicant's",
        );
    }

    /**
     * Upload new version in the file viewer also replaces the likeness.
     *
     * Once a photo is filed, the Documents list only offers that door. The
     * version endpoint rewrote the library file and left photo_path /
     * photo_url alone, so the Main applicant tab kept drawing the old face.
     */
    public function test_a_new_version_of_the_passport_photo_replaces_the_likeness(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider))->assertCreated();

        $person = CipPerson::query()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->firstOrFail();
        $firstPath = $person->photo_path;
        $firstUrl = $person->photo_url;
        $slot = CipDocument::query()
            ->where('person_id', $person->id)
            ->where('type', DocumentTypes::PASSPORT_PHOTO)
            ->firstOrFail();
        $file = FileItem::query()->findOrFail($slot->file_id);

        $this->actingAs($staff)
            ->post('/portal/files/files/'.$file->uuid.'/versions', [
                'file' => $this->photo(800),
                'note' => 'Corrected photo',
            ])
            ->assertCreated();

        $person->refresh();

        $this->assertNotSame($firstPath, $person->photo_path, 'the filed photo is the new one');
        $this->assertNotSame($firstUrl, $person->photo_url, 'the avatar is redrawn from the new bytes');

        [$width] = getimagesizefromstring((string) (PassportPhoto::read($person)['body'] ?? ''));
        $this->assertSame(800, $width, 'the replacement bytes are what is filed');

        $this->assertSame(
            $person->photo_url,
            $person->fresh()->application?->client?->photo_url,
            "the client's face follows the applicant's",
        );
    }

    public function test_a_photo_that_is_not_two_by_two_is_refused(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        // Square but too small to print at two inches.
        $this->file($staff,
            $this->payload($provider, [
                'passportPhoto' => $this->photo(400),
            ]))
            ->assertStatus(422)->assertJsonValidationErrors('passportPhoto');

        // Big enough, but a portrait snapshot — centre-cropping it would cut
        // the head the government wants framed, so it is refused, not fixed.
        $this->file($staff,
            $this->payload($provider, [
                'passportPhoto' => $this->photo(600, 900),
            ]))
            ->assertStatus(422)->assertJsonValidationErrors('passportPhoto');

        // Not an image at all.
        $this->file($staff,
            $this->payload($provider, [
                'passportPhoto' => 'data:image/jpeg;base64,'.base64_encode('not a picture'),
            ]))
            ->assertStatus(422)->assertJsonValidationErrors('passportPhoto');

        $this->assertSame(0, CipApplication::count(), 'nothing is filed without a usable photo');
    }

    public function test_the_filed_photo_is_reachable_only_through_the_application(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff,
            $this->payload($provider))
            ->assertCreated();

        $person = CipPerson::firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $url = '/portal/cip/people/'.$person->uuid.'/passport-photo';

        $this->actingAs($staff)->get($url)
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // A uuid is not an argument for showing someone's face: a reader who
        // cannot open the application cannot see who it is for.
        $stranger = $this->user(Role::CLIENT);
        $this->actingAs($stranger)->get($url)->assertNotFound();
    }

    public function test_saying_yes_to_sponsored_files_the_sponsor_in_the_same_save(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, array_merge(
            ['sponsored' => '1'],
            $this->sponsor(),
        )))->assertCreated()->json('application');

        // Section 4: the sponsor is not a follow-up step somebody can skip.
        $this->assertSame('MARYAM HADDAD', $body['sponsor']['name']);
        $this->assertSame('Sponsor', $body['sponsor']['label']);
        $this->assertSame(2, $body['familySize']);

        $sponsor = CipPerson::firstWhere('role', CipPerson::ROLE_SPONSOR);
        $this->assertNotNull($sponsor->photo_url, 'a sponsor has a face like everyone else');
        $this->assertNotNull($sponsor->folder_id, 'and their own document repository');

        /*
         * Their checklist exists from the first save, mostly unanswered —
         * that is what makes it a checklist rather than a pile of uploads.
         *
         * Asserted as "these are among the outstanding" rather than as the
         * whole list: since phase 3 the list is the firm's requirement
         * templates, and a test that pinned every row would fail the first
         * time somebody edited one in the portal, which is the feature.
         */
        $outstanding = DocumentSlots::outstanding($sponsor);
        $this->assertNotContains('Certified Copy of the Passport Bio Data Page', $outstanding);
        $this->assertNotContains('Certified Copy of Birth Certificate', $outstanding);
    }

    public function test_a_sponsors_required_scans_are_demanded_and_optional_ones_are_not(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $withoutScans = $this->sponsor();
        unset($withoutScans['sponsor']['passportBioPage'], $withoutScans['sponsor']['birthCertificate']);

        $this->file($staff, $this->payload($provider, array_merge(
            ['sponsored' => '1'],
            $withoutScans,
        )))->assertStatus(422)->assertJsonValidationErrors(['sponsor.passportBioPage']);

        $body = $this->file($staff, $this->payload($provider, array_merge(
            ['sponsored' => '1'],
            $this->sponsor(['passportBioPage' => [$this->scan('sponsor-bio.pdf')]]),
        )))->assertCreated()->json('application');

        $sponsor = CipPerson::firstWhere('role', CipPerson::ROLE_SPONSOR);
        $outstanding = DocumentSlots::outstanding($sponsor);
        $this->assertNotContains('Certified Copy of the Passport Bio Data Page', $outstanding, 'the one they sent is answered');
        $this->assertNotContains('Certified Copy of Birth Certificate', $outstanding);

        $slot = CipDocument::where('person_id', $sponsor->id)
            ->where('type', DocumentTypes::PASSPORT_BIO_PAGE)->first();
        $file = FileItem::find($slot->file_id);
        $this->assertSame($sponsor->folder_id, $file->folder_id);
        $this->assertSame('MARYAM HADDAD - Passport Bio Page.pdf', $file->name);

        $this->assertSame(
            [],
            array_intersect(
                [
                    'Scanned Copy of a Passport-Sized Photo (JPEG or PNG & PDF)',
                    'Certified Copy of Passport Bio Data Page',
                    'Certified Copy of Birth Record',
                ],
                $body['applicant']['outstanding'],
            ),
        );
    }

    public function test_a_sponsored_application_will_not_file_without_the_sponsor(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, ['sponsored' => '1']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sponsor.firstName', 'sponsor.passportPhoto']);

        $this->assertSame(0, CipApplication::count());

        // ...and an unsponsored one files with no sponsor at all.
        $body = $this->file($staff, $this->payload($provider))
            ->assertCreated()->json('application');
        $this->assertNull($body['sponsor']);
    }

    public function test_qualified_dependents_are_numbered_from_the_youngest(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'dependents' => [
                ['firstName' => 'Nadia', 'lastName' => 'Smith', 'dateOfBirth' => '1990-01-01',
                    'relationship' => CipPerson::RELATIONSHIP_SPOUSE],
                ['firstName' => 'Omar', 'lastName' => 'Smith', 'dateOfBirth' => '2010-05-05',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED],
                ['firstName' => 'Lina', 'lastName' => 'Smith', 'dateOfBirth' => '2016-09-09',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED],
                ['firstName' => 'Sami', 'lastName' => 'Smith', 'dateOfBirth' => '2013-03-03',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED],
            ],
        ]))->assertCreated()->json('application');

        // Section 5's worked example: youngest first. Lina (2016) is QD1.
        $numbered = collect($body['dependents'])
            ->filter(fn ($d) => $d['relationship'] === CipPerson::RELATIONSHIP_QUALIFIED)
            ->sortBy('dependentOrdinal')
            ->pluck('name')->values()->all();
        $this->assertSame(['LINA SMITH', 'SAMI SMITH', 'OMAR SMITH'], $numbered);

        // A spouse is a dependent but not a *qualified* one, so numbering
        // them would shift every ordinal on the government's form.
        $spouse = collect($body['dependents'])->firstWhere('name', 'NADIA SMITH');
        $this->assertNull($spouse['dependentOrdinal']);
        $this->assertSame('Spouse', $spouse['label']);

        $this->assertSame(5, $body['familySize']);
    }

    public function test_a_photo_row_whose_file_went_missing_is_answered_again_from_the_face(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'dependents' => [
                [
                    'firstName' => 'Lina',
                    'lastName' => 'Smith',
                    'dateOfBirth' => '2016-09-09',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
                    'passportPhoto' => $this->photo(),
                    'passportBioPage' => $this->scan('lina-bio.pdf'),
                    'birthCertificate' => $this->scan('lina-birth.pdf'),
                ],
            ],
        ]))->assertCreated()->json('application');

        $lina = collect($body['dependents'])->firstWhere('name', 'LINA SMITH');
        $person = CipPerson::query()->where('uuid', $lina['id'])->firstOrFail();
        $slot = CipDocument::query()
            ->where('person_id', $person->id)
            ->where('type', DocumentTypes::PASSPORT_PHOTO)
            ->firstOrFail();
        $this->assertTrue($slot->isFilled());
        $filedId = $slot->file_id;

        // The library file goes to the bin; the likeness stays on the person.
        FileItem::query()->findOrFail($filedId)->delete();
        $this->assertFalse($slot->fresh()->isFilled());
        $this->assertNotEmpty($person->fresh()->photo_path);

        $shown = $this->actingAs($staff)
            ->getJson('/portal/cip/applications/'.$body['id'])
            ->assertOk()
            ->json('application');
        $row = collect(collect($shown['dependents'])->firstWhere('name', 'LINA SMITH')['documents'])
            ->firstWhere('type', DocumentTypes::PASSPORT_PHOTO);

        $this->assertTrue($row['uploaded'], 'the row agrees with the face above it');
        $this->assertNotEmpty($row['fileId']);

        $slot = $slot->fresh();
        $this->assertTrue($slot->isFilled());
        $this->assertNotSame($filedId, $slot->file_id, 'a new answer, not the binned file');
        $this->assertSame($person->folder_id, FileItem::query()->findOrFail($slot->file_id)->folder_id);
    }

    public function test_a_dependents_uploads_are_filed_into_their_own_folder(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'dependents' => [
                [
                    'firstName' => 'Lina',
                    'lastName' => 'Smith',
                    'dateOfBirth' => '2016-09-09',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
                    'passportPhoto' => $this->photo(),
                    'passportBioPage' => $this->scan('lina-bio.pdf'),
                    'birthCertificate' => $this->scan('lina-birth.pdf'),
                ],
            ],
        ]))->assertCreated()->json('application');

        $lina = collect($body['dependents'])->firstWhere('name', 'LINA SMITH');
        $this->assertNotNull($lina);
        $this->assertNotEmpty($lina['photo'], 'the passport photo is their face');
        $this->assertContains(
            'Certified Copy of Passport Bio Data Page',
            collect($lina['documents'])->where('uploaded', true)->pluck('label')->all(),
        );

        $person = CipPerson::query()->where('uuid', $lina['id'])->first();
        $this->assertNotNull($person->folder_id);
        $slot = CipDocument::query()
            ->where('person_id', $person->id)
            ->where('type', DocumentTypes::PASSPORT_BIO_PAGE)
            ->first();
        $this->assertNotNull($slot?->file_id);
        $file = FileItem::find($slot->file_id);
        $parent = $file->folder_id === $person->folder_id
            ? true
            : Folder::query()->where('id', $file->folder_id)->where('parent_id', $person->folder_id)->exists();
        $this->assertTrue($parent, 'the bio page landed under the dependent, not the main applicant');
    }

    /**
     * Section 5's worked example, run verbatim.
     *
     * The brief prints a table — Child A aged 8, Child B 12, Child C 18,
     * classified 1, 2, 3 — under the rule "youngest dependent receives the
     * lowest number". The other numbering test uses dates a decade apart to
     * make the sort obvious; this one exists to be the client's own figures,
     * so a future change to the comparison has to disagree with the document
     * out loud.
     */
    public function test_the_briefs_own_worked_example_classifies_the_same_way(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'dependents' => collect([['Child A', 8], ['Child B', 12], ['Child C', 18]])
                ->map(fn (array $child) => [
                    'firstName' => $child[0],
                    'lastName' => 'Example',
                    'dateOfBirth' => now()->subYears($child[1])->toDateString(),
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
                ])->all(),
        ]))->assertCreated()->json('application');

        $classified = collect($body['dependents'])
            ->mapWithKeys(fn ($d) => [$d['name'] => $d['label']])
            ->all();

        $this->assertSame([
            'CHILD A EXAMPLE' => 'Qualified Dependent 1',
            'CHILD B EXAMPLE' => 'Qualified Dependent 2',
            'CHILD C EXAMPLE' => 'Qualified Dependent 3',
        ], $classified);

        $brackets = collect($body['dependents'])
            ->mapWithKeys(fn ($d) => [$d['name'] => $d['ageBracketLabel']])
            ->all();

        $this->assertSame([
            'CHILD A EXAMPLE' => 'Under 16',
            'CHILD B EXAMPLE' => 'Under 16',
            'CHILD C EXAMPLE' => '16 and over',
        ], $brackets);
    }

    public function test_removing_a_dependent_renumbers_the_rest(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, [
            'dependents' => [
                ['firstName' => 'Omar', 'lastName' => 'S', 'dateOfBirth' => '2010-05-05',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED],
                ['firstName' => 'Lina', 'lastName' => 'S', 'dateOfBirth' => '2016-09-09',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED],
            ],
        ]))->assertCreated();

        $application = CipApplication::first();
        $lina = CipPerson::firstWhere('first_name', 'LINA');
        $this->assertSame(1, $lina->dependent_ordinal);

        // The ordinal is a position in a list, so losing QD1 must not leave
        // the application with a QD2 and no QD1.
        $lina->delete();
        Dependents::renumber($application->fresh());

        $this->assertSame(1, CipPerson::firstWhere('first_name', 'OMAR')->dependent_ordinal);

        // ...and the folder follows the new order rather than keeping a stale
        // name. Folders count the dependants; the classification is the
        // government's answer and stays on the person.
        Tree::resyncNames($application->fresh());
        $this->assertSame(
            'Dependent 1',
            Folder::find(CipPerson::firstWhere('first_name', 'OMAR')->folder_id)->name,
        );
    }

    public function test_the_application_gets_a_client_record_and_a_folder_per_person(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        // An administrator exists so the firm's owner is demonstrably not the
        // officer filing — with only one user, every fallback resolves to them.
        $this->user(Role::ADMINISTRATOR);
        $staff = $this->user(Role::ADMINISTRATOR);
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy']);
        $provider = $this->provider('GAL', $company);

        $this->file($staff, $this->payload($provider, array_merge(
            ['sponsored' => '1', 'dependents' => [
                ['firstName' => 'Lina', 'lastName' => 'Smith', 'dateOfBirth' => '2016-09-09',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED],
            ]],
            $this->sponsor(),
        )))->assertCreated();

        $application = CipApplication::first();

        // The applicant becomes a client-hub record, so the Service-Provider
        // path and the Private-Client path have the same shape.
        $client = Client::find($application->client_id);
        $this->assertNotNull($client, 'the applicant is a client record now');
        $this->assertSame('JOHN SMITH', $client->name);
        $this->assertSame($company->id, $client->referred_by_company_id);

        // Section 6's tree, hanging straight off the client's own folder rather than
        // loose in the library — where the firm-wide downloader default would
        // reach it — and with no numbered folder in between: opening a client
        // shows the people.
        $root = Folder::find($application->folder_id);
        $this->assertSame($client->folder_id, $root->id);

        $children = Folder::where('parent_id', $root->id)->pluck('name')->sort()->values()->all();
        $this->assertSame(
            ['Additional Documents', 'Dependent 1', 'Main Applicant', 'Sponsor'],
            $children,
        );

        // Owned by the firm, not the person who pressed Add: an owner's
        // rights cannot be revoked, and folders cascade on user delete.
        $this->assertSame(FolderProvisioner::systemOwnerId(), $root->owner_id);
        $this->assertNotSame($staff->id, $root->owner_id);
    }

    public function test_the_intake_uploads_land_in_document_slots(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider))
            ->assertCreated()->json('application');

        // Section 2's three uploads are answers to requirements from the first save,
        // not loose files Phase 3 would have to find and re-home.
        $documents = collect($body['applicant']['documents']);
        $intake = [
            'Scanned Copy of a Passport-Sized Photo (JPEG or PNG & PDF)',
            'Certified Copy of Passport Bio Data Page',
            'Certified Copy of Birth Record',
        ];

        // The three the form asks for are answered by the save. The rest of
        // the checklist — whatever the firm's templates say — is outstanding,
        // which is the honest state of an application filed a minute ago.
        foreach ($intake as $label) {
            $slot = $documents->firstWhere('label', $label);
            $this->assertNotNull($slot, $label.' has a slot');
            $this->assertTrue($slot['uploaded'], $label.' was filed by the save');
        }
        $this->assertSame(
            [],
            array_intersect($intake, $body['applicant']['outstanding']),
            'nothing the form collected is still outstanding',
        );

        $main = CipPerson::firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $slot = CipDocument::where('person_id', $main->id)
            ->where('type', DocumentTypes::BIRTH_CERTIFICATE)->first();

        // Through Vault and Versions like every other file in the portal, so
        // these are ordinary library objects with ordinary history.
        $file = FileItem::find($slot->file_id);
        $this->assertSame($main->folder_id, $file->folder_id);
        $this->assertSame('JOHN SMITH - Birth Certificate.pdf', $file->name);
        $this->assertDatabaseHas('file_versions', ['file_id' => $file->id, 'version_number' => 1]);
    }

    public function test_a_bio_page_that_is_not_a_document_is_refused(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, [
            'passportBioPage' => UploadedFile::fake()->create('notes.exe', 20),
        ]))->assertStatus(422)->assertJsonValidationErrors('passportBioPage.0');

        $this->file($staff, $this->payload($provider, [
            'birthCertificate' => UploadedFile::fake()->create('huge.pdf', 20480, 'application/pdf'),
        ]))->assertStatus(422)->assertJsonValidationErrors('birthCertificate.0');

        $this->assertSame(0, CipApplication::count());
    }

    /**
     * A requirement can be answered with more than one file.
     *
     * A bio page is often a passport's two pages and a birth certificate
     * arrives with its translation, so a control that keeps only the last file
     * dropped on it loses documents that were sent.
     */
    public function test_a_requirement_takes_more_than_one_file(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, [
            'birthCertificate' => [$this->scan('birth.pdf'), $this->scan('translation.pdf')],
        ]))->assertStatus(201);

        $main = CipPerson::where('role', CipPerson::ROLE_MAIN_APPLICANT)->firstOrFail();
        $slot = CipDocument::where('person_id', $main->id)
            ->where('type', DocumentTypes::BIRTH_CERTIFICATE)->firstOrFail();

        // One requirement, one answer — the second file is filed beside it
        // rather than becoming a version of a document it is not.
        $this->assertSame(1, CipDocument::where('person_id', $main->id)
            ->where('type', DocumentTypes::BIRTH_CERTIFICATE)->count());
        $this->assertDatabaseMissing('file_versions', [
            'file_id' => $slot->file_id, 'version_number' => 2,
        ]);

        $filed = FileItem::where('folder_id', $main->folder_id)
            ->pluck('name')->all();
        $this->assertContains('JOHN SMITH - Birth Certificate.pdf', $filed);
        $this->assertContains('JOHN SMITH - Birth Certificate (2).pdf', $filed);
    }

    /**
     * A file count that does not match is not a reason to refuse.
     *
     * The firm dropped the "Only X of Y files arrived" rule: it turned away
     * whole filings, queued offline ones included, over a count the reader
     * cannot see or fix. Required papers are still checked field by field.
     */
    public function test_a_filing_is_not_refused_over_a_declared_upload_count(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, [
            'additionalDocuments' => [$this->scan('one.pdf'), $this->scan('two.pdf')],
            'uploadCount' => 99,
        ]))->assertStatus(201);

        $this->assertSame(1, CipApplication::count());
    }

    /**
     * A requirement can name the drawer its uploads are filed into.
     *
     * The admin writes "Passport" on the bio-page template and every bio page
     * lands in Main Applicant → Passport. The name is a child of the person's
     * OWN folder, never a path out of it — that is the constraint — and a
     * template naming nothing keeps filing straight into the person's folder,
     * which is what every requirement did before the column existed.
     */
    public function test_a_requirement_naming_a_folder_files_its_uploads_into_it(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        CipDocumentRequirement::query()
            ->where('applicant_type', ApplicantType::PRINCIPAL_APPLICANT)
            ->where('key', DocumentTypes::PASSPORT_BIO_PAGE)
            ->update(['folder' => 'Passport']);

        $this->file($staff, $this->payload($provider, [
            'passportBioPage' => [$this->scan('front.pdf'), $this->scan('back.pdf')],
        ]))->assertCreated();

        $main = CipPerson::where('role', CipPerson::ROLE_MAIN_APPLICANT)->firstOrFail();
        $drawer = Folder::where('parent_id', $main->folder_id)->where('name', 'Passport')->first();
        $this->assertNotNull($drawer, 'the drawer is a child of the person\'s own folder');

        // Both sheets — the answer and the extra file beside it — in the same
        // drawer, or one requirement's papers end up in two places.
        $this->assertSame(
            ['JOHN SMITH - Passport Bio Page.pdf', 'JOHN SMITH - Passport Bio Page (2).pdf'],
            FileItem::where('folder_id', $drawer->id)->orderBy('id')->pluck('name')->all(),
        );

        // The birth certificate's template names no folder, so it files where
        // it always did.
        $birth = CipDocument::where('person_id', $main->id)
            ->where('type', DocumentTypes::BIRTH_CERTIFICATE)->firstOrFail();
        $this->assertSame($main->folder_id, FileItem::find($birth->file_id)->folder_id);
    }

    /** One file on its own is still a list of one — the endpoint takes both. */
    public function test_a_single_file_is_accepted_where_a_list_is_expected(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, [
            'birthCertificate' => $this->scan('birth.pdf'),
        ]))->assertStatus(201);

        $main = CipPerson::where('role', CipPerson::ROLE_MAIN_APPLICANT)->firstOrFail();
        $this->assertNotNull(CipDocument::where('person_id', $main->id)
            ->where('type', DocumentTypes::BIRTH_CERTIFICATE)->value('file_id'));
    }

    public function test_an_edit_asks_the_same_questions_and_keeps_the_people(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $created = $this->file($staff, $this->payload($provider, array_merge(
            ['sponsored' => '1', 'dependents' => [
                ['firstName' => 'Omar', 'lastName' => 'S', 'dateOfBirth' => '2010-05-05',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED],
                ['firstName' => 'Lina', 'lastName' => 'S', 'dateOfBirth' => '2016-09-09',
                    'relationship' => CipPerson::RELATIONSHIP_QUALIFIED],
            ]],
            $this->sponsor(),
        )))->assertCreated()->json('application');

        $mainFolderId = CipPerson::firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT)->folder_id;
        $omarUuid = collect($created['dependents'])->firstWhere('name', 'OMAR S')['id'];

        // The same body the form posts to create, minus the files: they are
        // already filed, and an edit must not demand them a second time.
        $edit = $this->payload($provider, [
            'occupation' => 'Retired Engineer',
            'sponsored' => '1',
            'dependents' => [
                ['id' => $omarUuid, 'firstName' => 'Omar', 'lastName' => 'S',
                    'dateOfBirth' => '2010-05-05', 'relationship' => CipPerson::RELATIONSHIP_QUALIFIED],
            ],
        ]);
        unset($edit['passportPhoto'], $edit['passportBioPage'], $edit['birthCertificate'], $edit['providerId']);
        $edit = array_merge($edit, $this->sponsor());
        unset($edit['sponsor']['passportPhoto']);

        $body = $this->actingAs($staff)
            ->post('/portal/cip/applications/'.$created['id'], $edit, ['Accept' => 'application/json'])
            ->assertOk()->json('application');

        // Still one application, still the same one.
        $this->assertSame(1, CipApplication::count());
        $this->assertSame($created['internalNumber'], $body['internalNumber']);

        // The applicant was changed, not replaced — the folder their documents
        // are filed in is the folder they still have.
        $this->assertSame('Retired Engineer', $body['applicant']['occupation']);
        $this->assertSame($mainFolderId, CipPerson::firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT)->folder_id);
        // An edit does not un-file what was already filed.
        $this->assertSame(
            [],
            $body['applicant']['outstanding'],
            'the filed uploads survive an edit',
        );

        // Lina was dropped from the form, so she is off the application — and
        // Omar, the only one left, is QD1 now.
        $this->assertCount(1, $body['dependents']);
        $this->assertSame('OMAR S', $body['dependents'][0]['name']);
        $this->assertSame(1, $body['dependents'][0]['dependentOrdinal']);
        $this->assertSame('Dependent 1', Folder::find(
            CipPerson::firstWhere('first_name', 'OMAR')->folder_id
        )->name);
    }

    /**
     * The edit form's Service provider field is honoured, and the number
     * follows the firm.
     *
     * The form has always sent the provider back with every save; the server
     * dropped it, so the page said Saved and the firm never changed. An
     * administrator's choice is a transfer, the same move the Transfer
     * dialog makes: the folder goes with it and the application is numbered
     * again under the new firm's code. Keeping the old number left a file
     * listed under Bluemina wearing GAL26-00001.
     */
    public function test_an_administrator_changes_the_service_provider_on_the_edit_form(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $admin = $this->user(Role::ADMINISTRATOR);
        $galaxy = $this->provider('GAL');
        $bluemina = $this->provider('BLU');
        $yy = now()->format('y');

        $created = $this->file($admin, $this->payload($galaxy))->assertCreated()->json('application');
        $application = CipApplication::where('uuid', $created['id'])->first();
        $this->assertSame("GAL{$yy}-00001", $created['internalNumber']);

        // What the real form posts: the new firm, and (from a bundle cached
        // before the number stopped being a field) the number it was
        // opened with. The number is not read; the move decides it.
        $body = $this->edit($admin, $application, $this->edits($bluemina, [
            'internalNumber' => $created['internalNumber'],
            'occupation' => 'Retired Engineer',
        ]))
            ->assertOk()
            // What the table behind the form is corrected from, at once:
            // every file the change moved, with its firm and number now.
            ->assertJsonCount(1, 'moved')
            ->assertJsonPath('moved.0.id', $created['id'])
            ->assertJsonPath('moved.0.provider', 'BLU Provider')
            ->assertJsonPath('moved.0.providerId', $bluemina->uuid)
            ->assertJsonPath('moved.0.internalNumber', "BLU{$yy}-00001")
            ->json('application');

        $this->assertSame($bluemina->uuid, $body['providerId']);
        $this->assertSame('BLU Provider', $body['provider']);
        $this->assertSame("BLU{$yy}-00001", $body['internalNumber']);
        $this->assertSame("BLU{$yy}-00001", $body['number']);
        // The rest of the save landed with it.
        $this->assertSame('Retired Engineer', $body['applicant']['occupation']);
        $this->assertSame((int) $bluemina->id, (int) $application->fresh()->provider_id);

        $event = $application->events()->where('action', CipEvent::ACTION_PROVIDER_TRANSFERRED)->sole();
        $this->assertSame("GAL{$yy}-00001", $event->meta['previousInternalNumber']);
        $this->assertSame("BLU{$yy}-00001", $event->meta['internalNumber']);

        // Saving again with the firm it now has is not another move.
        $this->edit($admin, $application->fresh(), $this->edits($bluemina))
            ->assertOk()
            ->assertJsonCount(0, 'moved');
        $this->assertSame("BLU{$yy}-00001", $application->fresh()->internal_number);
        $this->assertSame(1, $application->events()->where('action', CipEvent::ACTION_PROVIDER_TRANSFERRED)->count());
        // And Bluemina's own next filing follows on.
        $next = $this->file($admin, $this->payload($bluemina, ['firstName' => 'Nadia', 'passportNumber' => 'N1']))
            ->assertCreated()->json('application');
        $this->assertSame("BLU{$yy}-00002", $next['internalNumber']);
    }

    public function test_only_an_administrator_changes_the_service_provider_on_the_edit_form(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $admin = $this->user(Role::ADMINISTRATOR);
        $galaxy = $this->provider('GAL');
        $bluemina = $this->provider('BLU');
        $yy = now()->format('y');

        $created = $this->file($admin, $this->payload($galaxy))->assertCreated()->json('application');
        $application = CipApplication::where('uuid', $created['id'])->first();

        // Refused whole: the correction posted with it is not half-saved.
        // The correction is one an officer MAY make (occupation is not; it
        // is identity, and would be refused for that alone), so the only
        // thing standing between this request and a 200 is the firm.
        $this->edit($this->user(Role::REVIEWING_OFFICER), $application, $this->edits($bluemina, [
            'investmentType' => InvestmentType::NATIONAL_ECONOMIC_FUND,
        ]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only an administrator can change the service provider.');
        $this->assertSame((int) $galaxy->id, (int) $application->fresh()->provider_id);
        $this->assertSame("GAL{$yy}-00001", $application->fresh()->internal_number);
        $this->assertSame(InvestmentType::REAL_ESTATE, $application->fresh()->investment_type);

        // What the form really posts when the firm was not touched: no firm
        // at all. An officer's ordinary correction goes through.
        $untouched = $this->edits($galaxy, ['investmentType' => InvestmentType::NATIONAL_ECONOMIC_FUND]);
        unset($untouched['providerId']);
        $this->edit($this->user(Role::REVIEWING_OFFICER), $application, $untouched)->assertOk();
        $this->assertSame(InvestmentType::NATIONAL_ECONOMIC_FUND, $application->fresh()->investment_type);
        $this->assertSame((int) $galaxy->id, (int) $application->fresh()->provider_id);

        // Sending the firm it already has is not a change and needs no right.
        $this->edit($this->user(Role::REVIEWING_OFFICER), $application, $this->edits($galaxy))
            ->assertOk();
        $this->assertSame("GAL{$yy}-00001", $application->fresh()->internal_number);

        // A firm taken off the register is refused before anything is written.
        $bluemina->forceFill(['active' => false])->save();
        $this->edit($admin, $application, $this->edits($bluemina, ['occupation' => 'Retired Engineer']))
            ->assertStatus(422)
            ->assertJsonPath('message', 'That service provider is not active.');
        $this->assertSame((int) $galaxy->id, (int) $application->fresh()->provider_id);
        $this->assertSame('Engineer', $application->fresh()->people()->first()->occupation);
    }

    /**
     * The firm's own application number is generated, never typed.
     *
     * The edit form shows it as a fact. A number posted anyway, by a stale
     * tab or by hand, is not a field the server reads: the save succeeds
     * and the number stays what the portal minted. The Unit's CIP number
     * is the one a reader corrects, and that has its own tests above.
     */
    public function test_the_application_number_cannot_be_typed_on_the_edit_form(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $admin = $this->user(Role::ADMINISTRATOR);
        $galaxy = $this->provider('GAL');

        $created = $this->file($admin, $this->payload($galaxy))->assertCreated()->json('application');
        $application = CipApplication::where('uuid', $created['id'])->first();
        $yy = now()->format('y');
        $this->assertSame("GAL{$yy}-00001", $created['internalNumber']);

        $body = $this->edit($admin, $application, $this->edits($galaxy, [
            'internalNumber' => "GAL{$yy}-00007",
            'occupation' => 'Retired Engineer',
        ]))->assertOk()->json('application');

        // The rest of the save landed; the number did not move.
        $this->assertSame('Retired Engineer', $body['applicant']['occupation']);
        $this->assertSame("GAL{$yy}-00001", $body['internalNumber']);
        $this->assertSame("GAL{$yy}-00001", $application->fresh()->internal_number);
        $this->assertArrayNotHasKey('canRenumber', $body);
    }

    /**
     * A post-approval filing that the Unit already denied.
     *
     * The form asks on Save whether the file is a post-approval application
     * or a denied one. Denied lands straight on Denied with the decision
     * recorded and sends the denial notice; the ordinary answer still sends
     * the Post-Approval notice, and nothing sends both.
     */
    public function test_a_post_approval_filing_can_be_denied_at_intake(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12661P',
            'outcome' => Intake::OUTCOME_DENIED,
            'decided_at' => '2026-09-18',
            'decision_note' => 'Refused on the source of funds.',
            'decision_letter' => $this->cipDecisionLetterPdf(),
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))
            ->assertCreated()
            ->json('application');

        $this->assertSame(Phase::POST_APPROVAL, $body['phase']);
        $this->assertSame(Status::POST_DENIED, $body['status']);
        $this->assertSame(Status::POST_DENIED, $body['decision']);
        // The day the Unit decided, not the day the file was typed in.
        $this->assertSame('2026-09-18', $body['decidedAt']);
        $this->assertNotNull($body['decisionLetter'], 'The letter is on the file.');
        $this->assertNotNull($body['postApprovalAt']);

        $application = CipApplication::where('uuid', $body['id'])->first();
        $this->assertTrue($application->events()->where('action', CipEvent::ACTION_DECISION_RECORDED)->exists());
        $this->assertTrue($application->events()
            ->where('action', CipEvent::ACTION_STATUS_CHANGED)
            ->where('to_status', Status::POST_DENIED)
            ->exists());

        $this->assertDatabaseHas('email_deliveries', [
            'template' => 'cip-denied',
            'related_id' => $application->id,
        ]);
        $this->assertDatabaseMissing('email_deliveries', [
            'template' => 'cip-status-post-approval',
            'related_id' => $application->id,
        ]);
        $this->assertDatabaseMissing('email_deliveries', [
            'template' => 'cip-granted',
            'related_id' => $application->id,
        ]);

        // One email each, and it is the denial.
        $this->assertSame(
            ['cip-denied'],
            $this->templatesSentTo($application, $staff),
        );
        // It goes out the way a denial recorded from the status menu does:
        // with the Unit's letter attached, and saying so.
        $this->assertNotNull($application->fresh()->decision_letter_file_id);
        \Illuminate\Support\Facades\Mail::assertQueued(
            \App\Mail\Postcard::class,
            fn (\App\Mail\Postcard $mail) => str_contains((string) $mail->subjectLine, ' - DENIED - ')
                && str_contains((string) json_encode($mail->payload), 'has been denied')
                && str_contains((string) json_encode($mail->payload), 'official letter attached')
                && $mail->attachment !== null
                && $mail->attachment->id === $application->fresh()->decision_letter_file_id,
        );
        // The note is on the trail with the decision.
        $recorded = $application->events()->where('action', CipEvent::ACTION_DECISION_RECORDED)->first();
        $this->assertSame('Refused on the source of funds.', $recorded->meta['note'] ?? null);
        $this->assertSame('2026-09-18', $recorded->meta['decidedAt'] ?? null);
    }

    /**
     * A post-approval filing that the Unit approved.
     *
     * Asked in the same breath as Denied, once, as the file is added. The
     * file enters the lane and stands on Approved with the decision
     * recorded. The service provider is asked for the Stage 1 documents and
     * then told the application was approved: two emails, in that order,
     * and never the denial.
     */
    public function test_a_post_approval_filing_can_be_approved_at_intake(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12661P',
            'outcome' => Intake::OUTCOME_APPROVED,
            'decided_at' => '2026-09-18',
            'decision_note' => 'Approved in principle.',
            'decision_letter' => $this->cipDecisionLetterPdf(),
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))
            ->assertCreated()
            ->json('application');

        // The decision is recorded as it is anywhere else: its own day, the
        // Unit's letter on the file, the note on the trail.
        $this->assertSame('2026-09-18', $body['decidedAt']);
        $this->assertNotNull($body['decisionLetter'], 'The letter is on the file.');

        $this->assertSame(Phase::POST_APPROVAL, $body['phase']);
        $this->assertSame(Status::POST_APPROVED, $body['status']);
        $this->assertSame('Approved', $body['statusLabel']);
        $this->assertSame(Status::POST_APPROVED, $body['decision']);
        $this->assertNotNull($body['decidedAt']);
        $this->assertNotNull($body['postApprovalAt']);

        $application = CipApplication::where('uuid', $body['id'])->first();
        $this->assertTrue($application->events()->where('action', CipEvent::ACTION_DECISION_RECORDED)->exists());
        $this->assertTrue($application->events()->where('action', CipEvent::ACTION_POST_APPROVAL_ENTERED)->exists());
        foreach ([Status::POST_APPROVAL, Status::POST_APPROVED] as $to) {
            $this->assertTrue($application->events()
                ->where('action', CipEvent::ACTION_STATUS_CHANGED)
                ->where('to_status', $to)
                ->exists(), 'No status change to '.$to.' on the trail.');
        }

        // Everyone on it reads Approved with the file, and it goes on
        // collecting its COR documents under that label.
        $main = $application->people()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->first();
        $this->assertSame(Status::POST_APPROVED, $main->post_approval_status);
        $this->assertNull($application->fresh()->cor_locked_at);

        // Stage 1 first, then the approval; never the denial.
        $this->assertSame(
            ['cip-status-post-approval', 'cip-granted'],
            $this->templatesSentTo($application, $staff),
        );
        $this->assertDatabaseMissing('email_deliveries', [
            'template' => 'cip-denied',
            'related_id' => $application->id,
        ]);

        \Illuminate\Support\Facades\Mail::assertQueued(
            \App\Mail\Postcard::class,
            fn (\App\Mail\Postcard $mail) => str_contains((string) $mail->subjectLine, ' - POST APPROVAL - '),
        );
        // The approval, in the lane's own letter, with the Unit's letter
        // attached the way a decision recorded from the status menu sends it.
        $letterId = $application->fresh()->decision_letter_file_id;
        $this->assertNotNull($letterId);
        \Illuminate\Support\Facades\Mail::assertQueued(
            \App\Mail\Postcard::class,
            fn (\App\Mail\Postcard $mail) => str_contains((string) $mail->subjectLine, ' - APPROVED - ')
                && str_contains((string) json_encode($mail->payload), 'on the approval of their post-approval application')
                && str_contains((string) json_encode($mail->payload), 'official letter attached')
                && $mail->attachment !== null
                && $mail->attachment->id === $letterId,
        );
        // The Stage 1 request is not the decision and carries no letter.
        \Illuminate\Support\Facades\Mail::assertQueued(
            \App\Mail\Postcard::class,
            fn (\App\Mail\Postcard $mail) => str_contains((string) $mail->subjectLine, ' - POST APPROVAL - ')
                && $mail->attachment === null,
        );
        $recorded = $application->events()->where('action', CipEvent::ACTION_DECISION_RECORDED)->first();
        $this->assertSame('Approved in principle.', $recorded->meta['note'] ?? null);
        $this->assertSame('2026-09-18', $application->fresh()->decided_at->toDateString());

        // The decision is on the file, so the menu does not ask for it again.
        $this->assertNotContains(
            Status::POST_APPROVED,
            \App\Support\Cip\Engine::availableTransitions($application->fresh(), $staff),
        );
    }

    /**
     * A decision said at filing needs what a decision needs anywhere else.
     *
     * The letter is what goes out with the notice and the day is what every
     * report measures from, so a filing answered Approved or Denied without
     * them is refused whole: no application, no email. A filing that records
     * no decision is asked for neither.
     */
    public function test_a_decision_at_filing_needs_its_letter_and_its_day(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        foreach ([Intake::OUTCOME_APPROVED, Intake::OUTCOME_DENIED] as $outcome) {
            $this->file($staff, $this->payload($provider, [
                'phase' => Phase::POST_APPROVAL,
                'cipNumber' => '10T1G12661P',
                'outcome' => $outcome,
                'oathOfAllegiance' => $this->scan('oath.pdf'),
                'proofOfPayment' => $this->scan('payment.pdf'),
            ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['decision_letter', 'decided_at'])
                ->assertJsonPath('errors.decision_letter.0', 'Upload the decision letter as a PDF.')
                ->assertJsonPath('errors.decided_at.0', 'Enter the decision date.');

            // A Word file is not the letter.
            $this->file($staff, $this->payload($provider, [
                'phase' => Phase::POST_APPROVAL,
                'cipNumber' => '10T1G12661P',
                'outcome' => $outcome,
                'decided_at' => '2026-09-18',
                'decision_letter' => UploadedFile::fake()->create('letter.docx', 30),
                'oathOfAllegiance' => $this->scan('oath.pdf'),
                'proofOfPayment' => $this->scan('payment.pdf'),
            ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['decision_letter'])
                ->assertJsonPath('errors.decision_letter.0', 'Upload the decision letter as a PDF.');
        }

        $this->assertSame(0, CipApplication::count());
        \Illuminate\Support\Facades\Mail::assertNothingQueued();

        // No decision, nothing to ask for.
        $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12661P',
            'outcome' => Intake::OUTCOME_POST_APPROVAL,
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))->assertCreated();
    }

    /**
     * The sentence about the attached letter goes with the letter.
     *
     * A decision recorded from the status menu has one and keeps the
     * sentence. Wording an administrator wrote is never trimmed.
     */
    public function test_a_decision_letter_only_promises_an_attachment_it_carries(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');
        $body = $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12661P',
            'outcome' => Intake::OUTCOME_APPROVED,
            'decided_at' => '2026-09-18',
            'decision_letter' => $this->cipDecisionLetterPdf(),
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))->assertCreated()->json('application');
        $application = CipApplication::where('uuid', $body['id'])->first();

        $with = \App\Support\Cip\Letters::copy($application, Status::POST_APPROVED, 'Gil');
        $without = \App\Support\Cip\Letters::copy($application, Status::POST_APPROVED, 'Gil', false);
        $this->assertStringContainsString(\App\Support\Cip\Letters::ATTACHED_LINE, (string) $with['bodyHtml']);
        $this->assertStringNotContainsString(\App\Support\Cip\Letters::ATTACHED_LINE, (string) $without['bodyHtml']);
        $this->assertStringContainsString('Kind regards', (string) $without['bodyHtml']);
        $this->assertSame($with['lead'], $without['lead']);

        // Somebody's own wording about the letter stays as they wrote it.
        $template = \App\Support\Cip\Letters::for($application, Status::POST_APPROVED);
        $template->forceFill(['body' => "Well done {{applicant}}.\n\nThe letter is attached for your records.\n\nKind regards,"])->save();
        $own = \App\Support\Cip\Letters::copy($application, Status::POST_APPROVED, 'Gil', false);
        $this->assertStringContainsString('The letter is attached for your records.', (string) $own['bodyHtml']);

        // A letter saved from the rich editor is stored as HTML, and the
        // shipped sentence is left out of that the same way.
        $template->forceFill([
            'body' => '<p>Well done {{applicant}}.</p><p>'.\App\Support\Cip\Letters::ATTACHED_LINE.'</p><p>Kind regards,</p>',
        ])->save();
        $htmlWith = \App\Support\Cip\Letters::copy($application, Status::POST_APPROVED, 'Gil');
        $htmlWithout = \App\Support\Cip\Letters::copy($application, Status::POST_APPROVED, 'Gil', false);
        $this->assertStringContainsString(\App\Support\Cip\Letters::ATTACHED_LINE, (string) $htmlWith['bodyHtml']);
        $this->assertStringNotContainsString(\App\Support\Cip\Letters::ATTACHED_LINE, (string) $htmlWithout['bodyHtml']);
        $this->assertStringContainsString('Kind regards', (string) $htmlWithout['bodyHtml']);
        $this->assertStringContainsString('Well done', $htmlWithout['lead']);
    }

    /**
     * One time means one time whoever files it.
     *
     * An officer who files an application is given it, and handing a file
     * over part-way through its life tells the section 22 list where it
     * stands. A post-approval filing is already past New when its author is
     * claimed, so that notice went out on top of the filing's own: the
     * denial twice, or the approval twice. The administrator's copy is read
     * here because every recipient is sent the same sequence.
     */
    public function test_an_officer_who_files_a_decided_post_approval_application_sends_each_email_once(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $admin = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $provider = $this->provider('GAL');

        $file = fn (string $number, string $first, string $outcome) => CipApplication::where('uuid', $this->file(
            $officer,
            $this->payload($provider, [
                'phase' => Phase::POST_APPROVAL,
                'cipNumber' => $number,
                'firstName' => $first,
                'passportNumber' => 'P'.substr($number, -7),
                'outcome' => $outcome,
                'oathOfAllegiance' => $this->scan('oath.pdf'),
                'proofOfPayment' => $this->scan('payment.pdf'),
            ] + ($outcome === Intake::OUTCOME_POST_APPROVAL ? [] : [
                'decided_at' => '2026-09-18',
                'decision_letter' => $this->cipDecisionLetterPdf(),
            ])),
        )->assertCreated()->json('application.id'))->firstOrFail();

        $approved = $file('10T1G12671P', 'Amal', Intake::OUTCOME_APPROVED);
        $this->assertSame(Status::POST_APPROVED, $approved->status);
        $this->assertSame($officer->id, $approved->assigned_officer_id, 'The officer who filed it still holds it.');
        $this->assertSame(['cip-status-post-approval', 'cip-granted'], $this->templatesSentTo($approved, $admin));

        $denied = $file('10T1G12672P', 'Basil', Intake::OUTCOME_DENIED);
        $this->assertSame(Status::POST_DENIED, $denied->status);
        $this->assertSame($officer->id, $denied->assigned_officer_id);
        $this->assertSame(['cip-denied'], $this->templatesSentTo($denied, $admin));

        // And the filing with no decision asks for its documents once.
        $plain = $file('10T1G12673P', 'Cyrus', Intake::OUTCOME_POST_APPROVAL);
        $this->assertSame(Status::POST_APPROVAL, $plain->status);
        $this->assertSame(['cip-status-post-approval'], $this->templatesSentTo($plain, $admin));
    }

    public function test_a_post_approval_filing_defaults_to_the_post_approval_notice(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $body = $this->file($staff, $this->payload($provider, [
            'phase' => Phase::POST_APPROVAL,
            'cipNumber' => '10T1G12661P',
            'outcome' => Intake::OUTCOME_POST_APPROVAL,
            'oathOfAllegiance' => $this->scan('oath.pdf'),
            'proofOfPayment' => $this->scan('payment.pdf'),
        ]))->assertCreated()->json('application');

        $this->assertSame(Status::POST_APPROVAL, $body['status']);
        $application = CipApplication::where('uuid', $body['id'])->first();
        $this->assertDatabaseMissing('email_deliveries', [
            'template' => 'cip-denied',
            'related_id' => $application->id,
        ]);
        $this->assertDatabaseHas('email_deliveries', [
            'template' => 'cip-status-post-approval',
            'related_id' => $application->id,
        ]);
        // The answer the form gave before it asked Approved or Denied:
        // still accepted, and still the Stage 1 notice alone.
        $this->assertSame(['cip-status-post-approval'], $this->templatesSentTo($application, $staff));
        $this->assertNull($application->fresh()->decision);
    }

    /** The CIP emails one mailbox was sent about this application, oldest first. */
    private function templatesSentTo(CipApplication $application, User $recipient): array
    {
        return \Illuminate\Support\Facades\DB::table('email_deliveries')
            ->where('related_id', $application->id)
            ->where('recipient', $recipient->email)
            ->where('template', 'like', 'cip-%')
            ->orderBy('id')
            ->pluck('template')
            ->all();
    }

    public function test_turning_the_sponsor_off_and_on_keeps_the_same_person(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $created = $this->file($staff, $this->payload($provider, array_merge(
            ['sponsored' => '1'],
            $this->sponsor(),
        )))->assertCreated()->json('application');

        $sponsorId = CipPerson::firstWhere('role', CipPerson::ROLE_SPONSOR)->id;
        $edit = $this->payload($provider, ['sponsored' => '0']);
        unset($edit['passportPhoto'], $edit['passportBioPage'], $edit['birthCertificate'], $edit['providerId']);

        $off = $this->actingAs($staff)
            ->post('/portal/cip/applications/'.$created['id'], $edit, ['Accept' => 'application/json'])
            ->assertOk()->json('application');
        $this->assertNull($off['sponsor'], 'unticking Sponsored takes the sponsor off');

        // Soft-deleted, not destroyed: their folder holds filed documents.
        $this->assertSoftDeleted('cip_people', ['id' => $sponsorId]);

        $back = $this->actingAs($staff)->post(
            '/portal/cip/applications/'.$created['id'],
            array_merge($edit, ['sponsored' => '1'], $this->sponsor(['passportPhoto' => null])),
            ['Accept' => 'application/json'],
        )->assertOk()->json('application');

        $this->assertSame('MARYAM HADDAD', $back['sponsor']['name']);
        $this->assertSame($sponsorId, CipPerson::firstWhere('role', CipPerson::ROLE_SPONSOR)->id,
            'the same sponsor comes back, not a second one');
    }

    public function test_a_client_profile_can_ask_for_its_application(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider))->assertCreated();
        $client = Client::first();

        $body = $this->actingAs($staff)
            ->getJson('/portal/cip/clients/'.$client->uid.'/application')
            ->assertOk()->json('application');
        $this->assertSame('JOHN SMITH', $body['applicant']['name']);

        // A client without one is answered, not refused: plenty of clients
        // predate the module.
        $other = Client::create(['uid' => 'nobody', 'name' => 'No Application', 'data' => []]);
        $this->actingAs($staff)
            ->getJson('/portal/cip/clients/'.$other->uid.'/application')
            ->assertOk()
            ->assertJson(['application' => null, 'client' => null]);
    }

    /**
     * Opening the profile repairs a hub still named for the file.
     *
     * Filing through a draft that existed before the names were typed left
     * the client as "Application GAL26-00005". The person on the application
     * already has the name; this read is when the profile draws it, so the
     * hub follows rather than waiting for another save.
     */
    public function test_opening_the_profile_renames_a_client_still_called_the_file(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider))->assertCreated();

        $application = CipApplication::first();
        $client = $application->client;
        $fallback = 'Application '.$application->displayNumber();
        $data = $client->data ?? [];
        $data['firstName'] = null;
        $data['lastName'] = null;
        $client->forceFill(['name' => $fallback, 'data' => $data])->save();

        $body = $this->actingAs($staff)
            ->getJson('/portal/cip/clients/'.$client->uid.'/application')
            ->assertOk()
            ->json();

        $this->assertSame('JOHN SMITH', $body['client']['name']);
        $this->assertSame('JOHN SMITH', $body['application']['applicant']['name']);
        $this->assertSame('JOHN SMITH', $client->fresh()->name);
    }

    public function test_opening_the_profile_leaves_a_named_client_alone(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider))->assertCreated();

        $client = CipApplication::first()->client;
        $client->forceFill(['name' => 'John Smith'])->save();

        $this->actingAs($staff)
            ->getJson('/portal/cip/clients/'.$client->uid.'/application')
            ->assertOk();

        $this->assertSame('John Smith', $client->fresh()->name);
    }

    public function test_the_applicants_passport_photo_becomes_the_clients_picture(): void
    {
        Storage::fake(config('filesystems.avatar_disk', 'public'));
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($staff, $this->payload($provider, array_merge(
            ['sponsored' => '1'],
            $this->sponsor(),
        )))->assertCreated();

        // A CIP client IS the applicant, so the portrait they filed with is
        // the picture every list and header draws for them.
        $client = Client::first();
        $main = CipPerson::firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $this->assertNotNull($client->photo_url);
        $this->assertSame($main->photo_url, $client->photo_url);

        // It rides on the lean directory record, so a row shows a face without
        // loading the profile blob the listing deliberately leaves behind.
        $this->assertSame($client->photo_url, $client->toDirectoryRecord()['photo']);
        $this->assertContains('photo_url', ClientDirectory::COLUMNS);

        // The sponsor has a face of their own, but it is not the client's —
        // they are somebody on the application, not who it is filed for.
        $sponsor = CipPerson::firstWhere('role', CipPerson::ROLE_SPONSOR);
        $this->assertNotNull($sponsor->photo_url);
        $this->assertNotSame($sponsor->photo_url, $client->photo_url);
    }

    public function test_the_form_offers_the_five_investment_types_and_every_country(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $this->provider('GAL');

        $form = $this->actingAs($staff)->getJson('/portal/cip/applications/form')->assertOk()->json();

        $this->assertSame([
            'Real Estate Project', 'National Action Bonds', 'National Economic Fund (Donation)',
            'Enterprise Project', 'Other',
        ], collect($form['investmentTypes'])->pluck('label')->all());

        $this->assertSame([
            'Marketing', 'Infrastructure', 'Housing',
        ], collect($form['enterpriseCategories'])->pluck('label')->all());

        $this->assertCount(count(Countries::all()), $form['countries']);
        $this->assertSame(['Male', 'Female'], $form['genders']);
    }

    public function test_a_firm_whose_company_is_binned_is_not_offered_for_filing(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $company = Company::create(['uid' => 'galaxy-firm', 'name' => 'Galaxy Partners']);
        $this->provider('GAL', $company);
        $this->provider('BLU');

        $offered = fn () => collect($this->actingAs($staff)
            ->getJson('/portal/cip/applications/form')->assertOk()->json('providers'))
            ->pluck('code')->all();

        $this->assertContains('GAL', $offered());

        /*
         * The company goes to the bin and the firm goes with it, everywhere.
         *
         * The register kept offering Galaxy Partners in the wizard while the
         * Service providers tab — which lists companies — showed no such firm,
         * and a provider the hub cannot show is not a provider anybody can
         * file under. Deleting is refused for provider-backed companies now,
         * but rows binned before that guard existed must not haunt the form.
         */
        $company->delete();

        $this->assertNotContains('GAL', $offered());
        $this->assertContains('BLU', $offered(), 'the live firm is untouched');
    }

    public function test_a_second_register_row_for_the_same_firm_is_not_offered(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $company = Company::create(['uid' => 'respect', 'name' => 'Respect Services']);
        $primary = $this->provider('RESP', $company);
        $primary->forceFill(['name' => 'Respect Services'])->save();
        CipProvider::create([
            'name' => 'Respect Services',
            'code' => 'RES',
            'active' => true,
            'company_id' => $company->id,
        ]);
        CipProvider::create([
            'name' => 'Respect Services',
            'code' => 'RESX',
            'active' => true,
        ]);

        $codes = collect($this->actingAs($staff)
            ->getJson('/portal/cip/applications/form')->assertOk()->json('providers'))
            ->pluck('code')->all();

        $this->assertSame(['RES'], array_values(array_filter(
            $codes,
            fn ($code) => in_array($code, ['RESP', 'RES', 'RESX'], true),
        )));
    }

    public function test_a_provider_without_a_company_is_offered_for_filing(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $this->provider('BLU');
        $orphan = CipProvider::create([
            'name' => 'Galaxy Partners',
            'code' => 'GAL',
            'active' => true,
        ]);

        $form = $this->actingAs($staff)->getJson('/portal/cip/applications/form')->assertOk()->json();
        $codes = collect($form['providers'])->pluck('code')->all();

        $this->assertContains('GAL', $codes);
        $this->assertContains('BLU', $codes);
        $this->assertFalse($form['providerFixed'], 'two firms is a dropdown, not a fixed name');

        $this->file($staff, $this->payload($orphan))->assertCreated();
    }

    public function test_an_inactive_provider_is_not_offered_for_filing(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        CipProvider::create(['name' => 'Retired Firm', 'code' => 'RET', 'active' => false]);
        $this->provider('BLU');

        $this->assertSame(
            ['BLU'],
            collect($this->actingAs($staff)->getJson('/portal/cip/applications/form')->assertOk()->json('providers'))
                ->pluck('code')->all(),
        );
    }

    /*
     * A gateway timeout shows the reader "Could not file this application"
     * while the insert commits behind it. Their retry repeats the key the
     * wizard minted, and must get back the application the first attempt
     * created — not GLO26-00002.
     */
    public function test_a_retried_submission_returns_the_application_it_already_created(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $first = $this->file($staff, $this->payload($provider, ['submissionId' => 'retry-key-1']))
            ->assertCreated()
            ->json('application');

        $second = $this->file($staff, $this->payload($provider, ['submissionId' => 'retry-key-1']))
            ->assertOk()
            ->json('application');

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, CipApplication::count());
    }

    public function test_filing_the_same_applicant_again_needs_an_administrator(): void
    {
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $provider = $this->provider('GAL');

        $this->file($officer, $this->payload($provider, ['submissionId' => 'officer-1']))
            ->assertCreated();

        // A different submission, the same human: name, birth date and
        // passport all match the application already on file.
        $this->file($officer, $this->payload($provider, ['submissionId' => 'officer-2']))
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'GAL'.now()->format('y').'-00001'));

        $this->assertSame(1, CipApplication::count());
    }

    public function test_an_administrator_must_say_file_anyway_to_a_duplicate(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->file($admin, $this->payload($provider, ['submissionId' => 'admin-1']))
            ->assertCreated();

        // Without the confirmation the answer is the application it repeats,
        // for the dialog to name — and nothing is filed.
        $this->file($admin, $this->payload($provider, ['submissionId' => 'admin-2']))
            ->assertStatus(409)
            ->assertJsonPath('duplicate.internalNumber', 'GAL'.now()->format('y').'-00001')
            ->assertJsonPath('duplicate.name', 'JOHN SMITH');
        $this->assertSame(1, CipApplication::count());

        $this->file($admin, $this->payload($provider, ['submissionId' => 'admin-2', 'allowDuplicate' => '1']))
            ->assertCreated();
        $this->assertSame(2, CipApplication::count());
    }

    /*
     * Matching is of the person, not the string: case and a different
     * passport must not smuggle a duplicate past the gate, and a genuinely
     * different person must never be stopped by it.
     */
    public function test_a_different_person_is_not_mistaken_for_a_duplicate(): void
    {
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $provider = $this->provider('GAL');

        $this->file($officer, $this->payload($provider, ['submissionId' => 'p-1']))
            ->assertCreated();

        // Same name, different date of birth and passport: a namesake, filed.
        $this->file($officer, $this->payload($provider, [
            'submissionId' => 'p-2',
            'dateOfBirth' => '1990-09-30',
            'passportNumber' => 'Z9999999',
        ]))->assertCreated();

        // Shouting the name with the same birth date is still the same person.
        $this->file($officer, $this->payload($provider, [
            'submissionId' => 'p-3',
            'firstName' => 'JOHN',
            'lastName' => 'SMITH',
            'passportNumber' => 'Q1111111',
        ]))->assertStatus(422);

        // So is a fresh identity carrying a passport already on file.
        $this->file($officer, $this->payload($provider, [
            'submissionId' => 'p-4',
            'firstName' => 'Jonathan',
            'lastName' => 'Smythe',
            'dateOfBirth' => '1991-01-01',
            'passportNumber' => 'x1234567',
        ]))->assertStatus(422);

        $this->assertSame(2, CipApplication::count());
    }

    public function test_filing_refuses_when_a_seeded_required_document_is_missing(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');
        $payload = $this->payload($provider);
        unset($payload['policeCertificate']);

        $this->file($staff, $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('policeCertificate');

        $this->assertSame(0, CipApplication::count());
    }

    public function test_filing_demands_a_dependents_required_documents(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');
        $payload = $this->payload($provider, [
            'dependents' => [[
                'firstName' => 'Lina',
                'lastName' => 'Smith',
                'dateOfBirth' => '2016-09-09',
                'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
            ]],
        ]);
        unset($payload['dependents'][0]['passportBioPage']);

        $this->file($staff, $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('dependents.0.passportBioPage');

        $this->assertSame(0, CipApplication::count());
    }

    public function test_filing_demands_every_required_document_from_settings(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');
        $payload = $this->payload($provider);

        $this->actingAs($staff)->postJson('/portal/cip/requirements', [
            'applicantType' => ApplicantType::PRINCIPAL_APPLICANT,
            'label' => 'Proof of funds',
            'required' => true,
        ])->assertCreated();

        $this->file($staff, $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('proofOfFunds');

        $this->assertSame(0, CipApplication::count());

        $payload['proofOfFunds'] = [$this->scan('funds.pdf')];
        $this->file($staff, $payload)->assertCreated();
    }

    public function test_an_optional_document_from_settings_does_not_block_filing(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $this->actingAs($staff)->postJson('/portal/cip/requirements', [
            'applicantType' => ApplicantType::PRINCIPAL_APPLICANT,
            'label' => 'Nice to have letter',
            'required' => false,
        ])->assertCreated();

        $this->file($staff, $this->payload($provider))->assertCreated();
    }

    public function test_editing_saves_details_even_when_a_required_document_is_still_outstanding(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $provider = $this->provider('GAL');

        $created = $this->file($staff, $this->payload($provider))->assertCreated()->json('application');
        $application = CipApplication::where('uuid', $created['id'])->firstOrFail();

        $this->actingAs($staff)->postJson('/portal/cip/requirements', [
            'applicantType' => ApplicantType::PRINCIPAL_APPLICANT,
            'label' => 'Proof of funds',
            'required' => true,
        ])->assertCreated();

        $body = $this->edit($staff, $application, $this->edits($provider, [
            'occupation' => 'Retired Engineer',
        ]))->assertOk()->json('application');

        $this->assertSame('Retired Engineer', $body['applicant']['occupation']);
        $this->assertContains(
            'Proof of funds',
            $body['applicant']['outstanding'],
            'the new required row stays on the checklist rather than blocking Save',
        );

        $filled = $this->edit($staff, $application, $this->payload($provider, [
            'occupation' => 'Retired Engineer',
            'proofOfFunds' => [$this->scan('funds.pdf')],
        ]))->assertOk()->json('application');

        $this->assertNotContains('Proof of funds', $filled['applicant']['outstanding']);
    }

    public function test_the_form_marks_required_documents_at_filing(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);

        $principal = collect($this->actingAs($staff)->getJson('/portal/cip/applications/form')
            ->assertOk()->json('requirements.principal'));

        $required = $principal->where('required', true);
        $this->assertGreaterThan(3, $required->count(), 'settings carry more than the old section-2 three');
        $this->assertTrue($required->every(fn ($row) => $row['atFiling'] === true));

        $optional = $principal->where('required', false);
        $this->assertTrue($optional->isNotEmpty());
        $this->assertTrue($optional->every(fn ($row) => $row['atFiling'] === false));
    }
}
