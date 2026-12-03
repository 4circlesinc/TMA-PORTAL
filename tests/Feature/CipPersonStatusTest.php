<?php

namespace Tests\Feature;

use App\Mail\Postcard;
use App\Models\CipApplication;
use App\Models\CipDocument;
use App\Models\CipDocumentRequirement;
use App\Models\CipEvent;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\FileItem;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\Confirmation;
use App\Support\Cip\Decision;
use App\Support\Cip\DocumentSlots;
use App\Support\Cip\DocumentStatus;
use App\Support\Cip\DocumentTypes;
use App\Support\Cip\Engine;
use App\Support\Cip\NicRequirements;
use App\Support\Cip\Pack;
use App\Support\Cip\Package;
use App\Support\Cip\PassportRequirements;
use App\Support\Cip\PersonStatus;
use App\Support\Cip\Phase;
use App\Support\Cip\PostApproval;
use App\Support\Cip\Requirements;
use App\Support\Cip\Review;
use App\Support\Cip\Stages;
use App\Support\Cip\Status;
use App\Support\Cip\Timeline;
use Database\Seeders\CipDocumentRequirementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The individual rules beside the main ones.
 *
 * The application walks the post-approval lane on its checklist and its
 * recorded dates. Each person on it wears the same lane's statuses, and
 * these are the rules that say which: the file's step, read through the
 * person's own documents, plus any NIC or passport step recorded for them
 * alone. Every step forward, for a person as for the file, needs the
 * documents it hands over to be Ready for submission.
 */
class CipPersonStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
        Storage::fake(config('filesystems.files_disk', 'local'));
        CipDocumentRequirement::query()->forceDelete();
        Requirements::flush();
        (new CipDocumentRequirementSeeder)->syncPostApproval();
    }

    private function staff(string $type = Role::ADMINISTRATOR): User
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

    private function provider(): CipProvider
    {
        $company = Company::query()->firstOrCreate(['uid' => 'gal-firm'], ['name' => 'GAL Provider']);

        return CipProvider::query()->firstOrCreate(
            ['code' => 'GAL'],
            ['name' => 'GAL Provider', 'company_id' => $company->id],
        );
    }

    /**
     * A granted family of three, just entered into post-approval.
     *
     * @return array{0: CipApplication, 1: CipPerson, 2: CipPerson, 3: CipPerson}  file, main, spouse, child
     */
    private function family(User $staff): array
    {
        $application = Applications::create($this->provider(), $staff);

        CipPerson::create([
            'application_id' => $application->id,
            'role' => CipPerson::ROLE_MAIN_APPLICANT,
            'first_name' => 'Asem',
            'last_name' => 'Haddad',
            'date_of_birth' => now()->subYears(40),
        ]);
        CipPerson::create([
            'application_id' => $application->id,
            'role' => CipPerson::ROLE_DEPENDENT,
            'relationship' => CipPerson::RELATIONSHIP_SPOUSE,
            'first_name' => 'Amira',
            'last_name' => 'Haddad',
            'date_of_birth' => now()->subYears(38),
        ]);
        CipPerson::create([
            'application_id' => $application->id,
            'role' => CipPerson::ROLE_DEPENDENT,
            'relationship' => CipPerson::RELATIONSHIP_QUALIFIED,
            'first_name' => 'Noor',
            'last_name' => 'Haddad',
            'date_of_birth' => now()->subYears(10),
        ]);

        $application->forceFill([
            'status' => Status::GRANTED,
            'decision' => CipApplication::DECISION_GRANTED,
            'decided_at' => now(),
        ])->save();

        PostApproval::enter($application->fresh(['people']), $staff);

        return $this->reread($application);
    }

    /** @return array{0: CipApplication, 1: CipPerson, 2: CipPerson, 3: CipPerson} */
    private function reread(CipApplication $application): array
    {
        $application = $application->fresh(['people']);
        $main = $application->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $spouse = $application->people->firstWhere('first_name', 'AMIRA');
        $child = $application->people->firstWhere('first_name', 'NOOR');

        return [$application, $main, $spouse, $child];
    }

    /** The lane's decision, recorded the way the portal records it. */
    private function approve(CipApplication $application, User $staff): CipApplication
    {
        return Decision::record(
            $application->fresh(),
            $staff,
            Status::POST_APPROVED,
            null,
            '',
            $this->cipDecisionLetterPdf(),
        );
    }

    /** @return \Illuminate\Support\Collection<int, CipDocument> */
    private function slots(CipApplication $application, CipPerson $person, string $pack, bool $requiredOnly = true)
    {
        return Review::constrainToPack(
            CipDocument::query()
                ->where('application_id', $application->id)
                ->where('person_id', $person->id)
                ->when($requiredOnly, fn ($q) => $q->where('required', true)),
            $pack,
            $application->fresh(),
        )->orderBy('id')->get();
    }

    private function file(CipPerson $person, CipDocument $slot, User $staff): void
    {
        $upload = $slot->type === DocumentTypes::PASSPORT_PHOTO
            ? UploadedFile::fake()->image('photo.jpg', 400, 400)
            : UploadedFile::fake()->create($slot->type.'.pdf', 40, 'application/pdf');

        DocumentSlots::fill($person->fresh(['application', 'documents']), $slot->type, $upload, $staff);
    }

    /** File and accept everything this person is required to hand over for one pack. */
    private function ready(CipApplication $application, CipPerson $person, User $staff, string $pack = Pack::COR): void
    {
        foreach ($this->slots($application, $person, $pack) as $slot) {
            if (! $slot->file_id) {
                $this->file($person, $slot, $staff);
            }

            if ($slot->fresh()->status !== DocumentStatus::READY_FOR_SUBMISSION) {
                $this->actingAs($staff)
                    ->postJson('/portal/cip/documents/'.$slot->uuid.'/approve')
                    ->assertOk();
            }
        }
    }

    private function contactOn(CipApplication $application, User $staff): User
    {
        $contact = $this->staff(Role::CLIENT);
        CompanyMember::create([
            'company_id' => $application->provider->company_id,
            'user_id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'role' => 'member',
            'status' => CompanyMember::STATUS_ACTIVE,
            'invited_by' => $staff->id,
        ]);

        return $contact;
    }

    /**
     * The whole family at Apply for NIC: COR collected, confirmed, sent and
     * received.
     *
     * @return array{0: CipApplication, 1: CipPerson, 2: CipPerson, 3: CipPerson}
     */
    private function atApplyForNic(User $staff): array
    {
        [$application, $main, $spouse, $child] = $this->family($staff);

        foreach ([$main, $spouse, $child] as $person) {
            $this->ready($application, $person, $staff);
        }

        Confirmation::confirm($application->fresh(), $this->contactOn($application, $staff));
        Stages::record($application->fresh(), $staff, Stages::COR_SUBMITTED, Carbon::parse('2026-08-20'));
        Stages::record($application->fresh(), $staff, Stages::COR_RECEIVED, Carbon::parse('2026-08-21'));
        Engine::apply($application->fresh(), Status::APPLY_FOR_NIC, $staff);

        // Dependants walk on their own: each records their COR and starts their NIC.
        foreach ([$spouse, $child] as $person) {
            $this->walkTo($person->fresh(), PersonStatus::APPLY_FOR_NIC, $staff);
        }

        return $this->reread($application);
    }

    /**
     * Take a dependant along their own lane, step by step, to this status,
     * the way their own buttons would (COR submitted 20 Aug, received 21 Aug).
     * Stops early where the lane is not theirs (a child under 16 owes no NIC).
     */
    private function walkTo(CipPerson $person, string $to, User $staff): void
    {
        $days = [
            PersonStatus::PENDING_COR => '2026-08-20',
            PersonStatus::COR_RECEIVED => '2026-08-21',
        ];

        foreach ([PersonStatus::PENDING_COR, PersonStatus::COR_RECEIVED, PersonStatus::APPLY_FOR_NIC] as $step) {
            $person = $person->fresh(['application']);
            if (PersonStatus::current($person) === $to) {
                return;
            }
            try {
                PersonStatus::move($person, $step, $staff, isset($days[$step]) ? Carbon::parse($days[$step]) : null);
            } catch (\InvalidArgumentException) {
                return;
            }
            if ($step === $to) {
                return;
            }
        }
    }

    private function move(User $actor, CipPerson $person, string $status, array $extra = [])
    {
        return $this->actingAs($actor)
            ->postJson('/portal/cip/people/'.$person->uuid.'/status', ['status' => $status] + $extra);
    }

    /* ── the same lane, the same words ─────────────────────────────── */

    public function test_people_enter_post_approval_on_the_applications_own_step(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse, $child] = $this->family($staff);

        $this->assertSame(Status::POST_APPROVAL, $application->status);

        foreach ([$main, $spouse, $child] as $person) {
            $this->assertSame(PersonStatus::POST_APPROVAL, $person->post_approval_status);
        }

        $body = $this->actingAs($staff)
            ->getJson('/portal/cip/applications/'.$application->uuid)
            ->assertOk()
            ->json('application');

        // One vocabulary: the person's chip is the application's chip.
        $this->assertSame($body['status'], $body['applicant']['status']);
        $this->assertSame($body['statusLabel'], $body['applicant']['statusLabel']);
        $this->assertSame($body['statusTone'], $body['applicant']['statusTone']);
        $this->assertSame('Post-Approval', $body['dependents'][0]['statusLabel']);
    }

    /**
     * The report this fixes: a file at Approved whose main applicant still
     * read Not started.
     */
    public function test_people_are_approved_when_the_application_is(): void
    {
        Mail::fake();
        $staff = $this->staff();
        [$application] = $this->family($staff);

        $this->approve($application, $staff);
        [$application, $main, $spouse, $child] = $this->reread($application);

        $this->assertSame(Status::POST_APPROVED, $application->status);

        foreach ([$main, $spouse, $child] as $person) {
            $this->assertSame(PersonStatus::POST_APPROVED, $person->post_approval_status);
        }

        $body = $this->actingAs($staff)
            ->getJson('/portal/cip/applications/'.$application->uuid)
            ->assertOk()
            ->json('application');

        $this->assertSame('Approved', $body['statusLabel']);
        $this->assertSame('Approved', $body['applicant']['statusLabel']);
        $this->assertSame(['Approved', 'Approved'], array_column($body['dependents'], 'statusLabel'));
    }

    public function test_a_row_that_was_never_settled_reads_as_the_applications_step(): void
    {
        $staff = $this->staff();
        [$application, $main] = $this->family($staff);

        // What the retired vocabulary left behind, and a row with nothing.
        $main->forceFill(['post_approval_status' => 'processing'])->saveQuietly();
        $main->setRelation('application', $application);

        $this->assertSame(PersonStatus::POST_APPROVAL, PersonStatus::current($main));

        // Opening the file settles it for good.
        $this->actingAs($staff)
            ->getJson('/portal/cip/applications/'.$application->uuid)
            ->assertOk()
            ->assertJsonPath('application.applicant.status', PersonStatus::POST_APPROVAL);

        $this->assertSame(PersonStatus::POST_APPROVAL, $main->fresh()->post_approval_status);
        // An old audit row still says what it said on the day.
        $this->assertSame('Processing', PersonStatus::label('processing'));
    }

    public function test_family_members_in_listing_carry_person_status(): void
    {
        $staff = $this->staff();
        [$application] = $this->family($staff);

        $row = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=post_approval')
            ->assertOk()
            ->json('applications.0');

        $this->assertCount(3, $row['familyMembers']);
        $this->assertSame(PersonStatus::POST_APPROVAL, $row['familyMembers'][0]['status']);
        $this->assertSame('Post-Approval', $row['familyMembers'][0]['statusLabel']);

        $offered = array_column(
            $this->actingAs($staff)->getJson('/portal/cip/applications?phase=post_approval')->json('personStatuses'),
            'value',
        );
        $this->assertSame(PersonStatus::ALL, $offered);
        $this->assertNotContains('not_started', $offered);
    }


    /* ── documents: the individual rule beside the main one ─────────── */



    /* ── the application's dated steps carry everyone ───────────────── */


    /* ── a step recorded for one person ─────────────────────────────── */




    public function test_the_cor_steps_are_the_applications_alone(): void
    {
        Mail::fake();
        $staff = $this->staff();
        [$application, $main, $spouse, $child] = $this->family($staff);

        foreach ([$main, $spouse, $child] as $person) {
            $this->ready($application, $person, $staff);
        }

        $this->assertSame(PersonStatus::APPLY_FOR_COR, $main->fresh()->post_approval_status);

        foreach ([PersonStatus::PENDING_COR, PersonStatus::APPLY_FOR_NIC] as $to) {
            $message = $this->move($staff, $main, $to, ['date' => '2026-08-20'])
                ->assertStatus(422)
                ->json('message');

            $this->assertStringContainsString('recorded on the application', $message);
        }

        // Nor can documents be skipped by typing the status they lead to.
        $this->move($staff, $spouse, PersonStatus::UPDATE_REQUIRED)->assertStatus(422);

        $this->assertSame(PersonStatus::APPLY_FOR_COR, $main->fresh()->post_approval_status);
        $this->assertSame(Status::APPLY_FOR_COR, $application->fresh()->status);
    }

    public function test_apply_for_cor_cannot_be_typed_for_a_person_whose_documents_are_not_ready(): void
    {
        $staff = $this->staff();
        [, $main] = $this->family($staff);

        $message = $this->move($staff, $main, PersonStatus::APPLY_FOR_COR)
            ->assertStatus(422)
            ->json('message');

        $this->assertStringContainsString('Ready for submission', $message);
        $this->assertSame(PersonStatus::POST_APPROVAL, $main->fresh()->post_approval_status);
    }

    /* ── an outcome of their own ────────────────────────────────────── */

    /**
     * One member of the family refused while the rest go through.
     *
     * Not the application's decision: no decision columns are written, and
     * the only mail is their own status email. And from then on that person's unfiled papers stop
     * holding everybody else's package.
     */
    public function test_a_person_denied_on_their_own_stops_holding_the_family(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse, $child] = $this->family($staff);

        // Faked after the setup: entering post-approval sends the COR
        // notice, which is the application's business.
        Mail::fake();

        $body = $this->move($staff, $spouse, PersonStatus::POST_DENIED)
            ->assertOk()
            ->json('application');

        $denied = collect($body['dependents'])->firstWhere('id', $spouse->uuid);
        $this->assertSame(PersonStatus::POST_DENIED, $denied['status']);
        $this->assertSame('Denied', $denied['statusLabel']);
        $this->assertTrue($denied['statusApart']);

        $fresh = $application->fresh();
        $this->assertSame(Status::POST_APPROVAL, $fresh->status);
        $this->assertSame(CipApplication::DECISION_GRANTED, $fresh->decision);
        $this->assertNull($fresh->decision_letter_file_id);
        // Their own step, told the way every dependant's step is: one status
        // email, naming them, and no decision of the application's.
        $this->assertCount(1, Mail::queued(Postcard::class, fn (Postcard $mail) => str_contains((string) $mail->subjectLine, 'AMIRA HADDAD')));
        $this->assertCount(0, Mail::queued(Postcard::class, fn (Postcard $mail) => ! str_contains((string) $mail->subjectLine, 'AMIRA HADDAD')));

        // The rest of the family, ready: the file goes to Apply for COR
        // without the paper the denied spouse never filed.
        $this->ready($application, $main, $staff);
        $this->ready($application, $child, $staff);

        [$application, $main, $spouse, $child] = $this->reread($application);
        $this->assertSame(Status::APPLY_FOR_COR, $application->status);
        $this->assertSame(PersonStatus::APPLY_FOR_COR, $main->post_approval_status);
        // And they do not follow it.
        $this->assertSame(PersonStatus::POST_DENIED, $spouse->post_approval_status);

        // Their part of the file can be closed off.
        $this->move($staff, $spouse, PersonStatus::CLOSED)
            ->assertOk();
        $this->assertSame(PersonStatus::CLOSED, $spouse->fresh()->post_approval_status);
        $this->assertSame(PersonStatus::APART_CLOSED, $spouse->fresh()->post_approval_apart);
    }



    /**
     * Taken back, a person stands where their own documents put them, not
     * where somebody owing nothing would.
     */
    public function test_a_denied_person_comes_back_to_the_step_their_documents_support(): void
    {
        Mail::fake();
        $staff = $this->staff();
        [$application, $main, $spouse] = $this->family($staff);
        $this->approve($application, $staff);

        // Somebody else on the file has papers in, the spouse has none.
        $this->ready($application, $main, $staff);
        $this->move($staff, $spouse, PersonStatus::POST_DENIED)->assertOk();

        $body = $this->actingAs($staff)->getJson('/portal/cip/applications/'.$application->uuid)->json('application');
        $offered = collect($body['dependents'])->firstWhere('id', $spouse->uuid)['availableStatusOverrides'];
        $this->assertSame([PersonStatus::POST_APPROVED], array_column($offered, 'value'));

        // The same answer on a table row, which has not loaded the checklist.
        $row = $this->actingAs($staff)->getJson('/portal/cip/applications?phase=post_approval')->json('applications.0');
        $member = collect($row['familyMembers'])->firstWhere('id', $spouse->uuid);
        $this->assertSame([PersonStatus::POST_APPROVED], array_column($member['availableStatusOverrides'], 'value'));

        $this->move($staff, $spouse, PersonStatus::POST_APPROVED)
            ->assertOk();

        $this->assertSame(PersonStatus::POST_APPROVED, $spouse->fresh()->post_approval_status);
        $this->assertNull($spouse->fresh()->post_approval_apart);
    }



    /** Somebody's part of the file finished or withdrawn, with no refusal. */
    public function test_a_person_can_be_closed_on_their_own_without_being_denied(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse] = $this->family($staff);

        $this->move($staff, $spouse, PersonStatus::CLOSED)
            ->assertOk();

        $spouse = $spouse->fresh();
        $this->assertSame(PersonStatus::CLOSED, $spouse->post_approval_status);
        $this->assertSame(PersonStatus::APART_CLOSED, $spouse->post_approval_apart);
        // The file is not closed by it, and nobody else is.
        $this->assertSame(Status::POST_APPROVAL, $application->fresh()->status);
        $this->assertSame(PersonStatus::POST_APPROVAL, $main->fresh()->post_approval_status);
    }











    /* ── the lane's decision and the label a file collects under ─────── */



    /* ── the day the rules arrive ───────────────────────────────────── */

    /**
     * A decided file the old rules left wearing Post-Approval.
     *
     * They knew one collecting label, so an approved file that had a paper
     * sent back and replaced came back looking undecided. The pass puts it
     * on Approved again, quietly. One a person pulled back by hand was the
     * decision being undone, and there it is the decision that goes.
     */
    public function test_the_settle_pass_relabels_a_decided_file_left_looking_undecided(): void
    {
        Mail::fake();
        $staff = $this->staff();

        [$returned] = $this->family($staff);
        $this->approve($returned, $staff);
        $returned->fresh()->forceFill(['status' => Status::POST_APPROVAL])->saveQuietly();
        Engine::record($returned, CipEvent::ACTION_STATUS_CHANGED, null, ['reason' => 'checklist', 'override' => true], Status::UPDATE_REQUIRED, Status::POST_APPROVAL);

        [$undone] = $this->family($staff);
        $this->approve($undone, $staff);
        $undone->fresh()->forceFill(['status' => Status::POST_APPROVAL])->saveQuietly();
        Engine::record($undone, CipEvent::ACTION_STATUS_CHANGED, $staff, ['override' => true, 'note' => 'Wrong file.'], Status::POST_APPROVED, Status::POST_APPROVAL);

        // And one an officer walked back from Updates Required with the
        // step the old picker offered for it. By hand, but nobody undid
        // anything: Post-Approval was simply the only collecting label.
        [$stepped] = $this->family($staff);
        $this->approve($stepped, $staff);
        $stepped->fresh()->forceFill(['status' => Status::POST_APPROVAL])->saveQuietly();
        Engine::record($stepped, CipEvent::ACTION_STATUS_CHANGED, $staff, [], Status::UPDATE_REQUIRED, Status::POST_APPROVAL);

        Mail::fake();
        $this->artisan('cip:settle-people')->assertSuccessful();

        $this->assertSame(Status::POST_APPROVED, $stepped->fresh()->status);
        $this->assertSame(Status::POST_APPROVED, $stepped->fresh()->decision);

        $this->assertSame(Status::POST_APPROVED, $returned->fresh()->status);
        $this->assertSame(Status::POST_APPROVED, $returned->fresh()->decision);
        $this->assertSame(
            [PersonStatus::POST_APPROVED],
            CipPerson::query()->where('application_id', $returned->id)->pluck('post_approval_status')->unique()->values()->all(),
        );

        $this->assertSame(Status::POST_APPROVAL, $undone->fresh()->status);
        $this->assertNotSame(Status::POST_APPROVED, $undone->fresh()->decision);
        $this->assertSame(
            [PersonStatus::POST_APPROVAL],
            CipPerson::query()->where('application_id', $undone->id)->pluck('post_approval_status')->unique()->values()->all(),
        );

        // Nothing was decided today, so nobody is told anything.
        Mail::assertNothingQueued();
    }



    /**
     * The schema migration's own three updates, and its way back.
     *
     * Run against rows as the release before left them: an outcome somebody
     * chose by hand is kept as that person standing apart, everything else
     * is cleared for the settle pass. Rolled back, the two outcomes are
     * handed back in the words the old release reads.
     */
    public function test_the_migration_keeps_hand_set_outcomes_and_hands_them_back_on_rollback(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse, $child] = $this->family($staff);

        $migration = require database_path('migrations/2026_10_10_230000_put_cip_people_on_the_post_approval_lane.php');
        $migration->down();

        \Illuminate\Support\Facades\DB::table('cip_people')->where('id', $main->id)->update(['post_approval_status' => 'processing']);
        \Illuminate\Support\Facades\DB::table('cip_people')->where('id', $spouse->id)->update(['post_approval_status' => 'denied']);
        \Illuminate\Support\Facades\DB::table('cip_people')->where('id', $child->id)->update(['post_approval_status' => 'closed']);

        $migration->up();

        $row = fn (CipPerson $person) => (array) \Illuminate\Support\Facades\DB::table('cip_people')
            ->where('id', $person->id)
            ->first(['post_approval_status', 'post_approval_apart']);

        $this->assertSame(['post_approval_status' => null, 'post_approval_apart' => null], $row($main));
        $this->assertSame(['post_approval_status' => 'post_denied', 'post_approval_apart' => 'denied'], $row($spouse));
        $this->assertSame(['post_approval_status' => 'closed', 'post_approval_apart' => 'closed'], $row($child));

        // The settle pass then gives the cleared row its step.
        $this->artisan('cip:settle-people')->assertSuccessful();
        $this->assertSame(PersonStatus::POST_APPROVAL, $main->fresh()->post_approval_status);
        $this->assertSame(PersonStatus::POST_DENIED, $spouse->fresh()->post_approval_status);

        $migration->down();

        $old = \Illuminate\Support\Facades\DB::table('cip_people')
            ->whereIn('id', [$main->id, $spouse->id, $child->id])
            ->orderBy('id')
            ->pluck('post_approval_status', 'id')
            ->all();
        $this->assertSame([$main->id => null, $spouse->id => 'denied', $child->id => 'closed'], $old);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('cip_people', 'post_approval_apart'));

        // Leave the schema as every other test expects to find it.
        $migration->up();
    }

    /**
     * An audit row from before the lane still reads as what happened.
     *
     * The old vocabulary marked every move off its map an override, a jump
     * forward included. Only a move this code marked is a pull-back.
     */
    public function test_an_old_audit_row_is_not_reworded_as_a_pull_back(): void
    {
        $staff = $this->staff();
        [$application, $main] = $this->family($staff);

        Engine::record($application, PersonStatus::ACTION_CHANGED, $staff, [
            'person_id' => $main->uuid,
            'person_name' => $main->fullName(),
            'override' => true,
        ], 'not_started', 'processing');

        $lines = array_column(Timeline::for($application->fresh(), $staff), 'what');

        $this->assertContains($staff->name.' moved ASEM HADDAD to Processing', $lines);
    }

    /* ── who may, and when ──────────────────────────────────────────── */

    public function test_person_status_cannot_be_changed_before_post_approval(): void
    {
        $staff = $this->staff();
        $application = Applications::create($this->provider(), $staff);
        $person = CipPerson::create([
            'application_id' => $application->id,
            'role' => CipPerson::ROLE_MAIN_APPLICANT,
            'first_name' => 'Chen',
            'last_name' => 'Wei',
        ]);

        $this->move($staff, $person, PersonStatus::POST_DENIED)->assertStatus(422);
    }

    public function test_the_provider_side_reads_a_persons_status_and_cannot_move_it(): void
    {
        $staff = $this->staff();
        [$application, $main] = $this->family($staff);
        $contact = $this->contactOn($application, $staff);

        $body = $this->actingAs($contact)
            ->getJson('/portal/cip/applications/'.$application->uuid)
            ->assertOk()
            ->json('application');

        $this->assertSame('Post-Approval', $body['applicant']['statusLabel']);
        $this->assertSame([], $body['applicant']['availableStatuses']);
        $this->assertSame([], $body['applicant']['availableStatusOverrides']);
        $this->assertSame([], $body['applicant']['lockedStatuses']);

        $this->move($contact, $main, PersonStatus::POST_DENIED)->assertForbidden();
        $this->assertSame(PersonStatus::POST_APPROVAL, $main->fresh()->post_approval_status);
    }

    /**
     * Statuses are an administrator's or a CRO / Reviewing officer's to
     * change. Nobody on the provider side moves a person, whatever they may
     * do at their own firm, and neither does a login with no part in the file.
     */
    public function test_nobody_outside_the_firm_can_move_a_person(): void
    {
        $staff = $this->staff();
        [$application, $main] = $this->family($staff);

        $providerAdmin = $this->staff(Role::SERVICE_PROVIDER_ADMIN);
        CompanyMember::create([
            'company_id' => $application->provider->company_id,
            'user_id' => $providerAdmin->id,
            'name' => $providerAdmin->name,
            'email' => $providerAdmin->email,
            'role' => 'admin',
            'status' => CompanyMember::STATUS_ACTIVE,
            'invited_by' => $staff->id,
        ]);

        $this->move($providerAdmin, $main, PersonStatus::POST_DENIED)->assertForbidden();
        $this->move($this->staff(Role::CLIENT), $main, PersonStatus::CLOSED)->assertForbidden();

        $this->assertSame(PersonStatus::POST_APPROVAL, $main->fresh()->post_approval_status);
        $this->assertNull($main->fresh()->post_approval_apart);
    }


    /* ── the optional file that rides with a move ───────────────────── */

    public function test_a_person_status_change_can_file_an_optional_document_in_that_persons_folder(): void
    {
        $staff = $this->staff();
        [, $main, $spouse] = $this->family($staff);

        $this->actingAs($staff)->post('/portal/cip/people/'.$spouse->uuid.'/status', [
            'status' => PersonStatus::POST_DENIED,
            'attachment' => UploadedFile::fake()->createWithContent('refusal.pdf', '%PDF-1.4 refusal'),
        ], [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk();

        $spouse = $spouse->fresh();
        $file = FileItem::query()->where('name', 'refusal.pdf')->first();

        $this->assertNotNull($file);
        $this->assertSame($spouse->post_approval_folder_id, $file->folder_id);
        $this->assertNotSame($main->fresh()->post_approval_folder_id, $file->folder_id);
        $this->assertSame(PersonStatus::POST_DENIED, $spouse->post_approval_status);
    }

    public function test_a_person_status_change_includes_the_attached_file_in_the_email(): void
    {
        Mail::fake();

        $staff = $this->staff();
        [, , $spouse] = $this->family($staff);

        $this->actingAs($staff)->post('/portal/cip/people/'.$spouse->uuid.'/status', [
            'status' => PersonStatus::POST_DENIED,
            'cc' => 'copy@outside.example',
            'attachment' => UploadedFile::fake()->createWithContent('refusal.pdf', '%PDF-1.4 refusal'),
        ], [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk();

        $this->assertSame(1, FileItem::query()->where('name', 'refusal.pdf')->count());
        $this->assertSame($spouse->fresh()->post_approval_folder_id, FileItem::query()->where('name', 'refusal.pdf')->first()->folder_id);

        Mail::assertQueued(Postcard::class, function (Postcard $mail) {
            $names = collect([$mail->attachment, ...$mail->extraAttachments])->filter()->pluck('name');
            $listed = collect($mail->payload['files'] ?? [])->contains(
                fn ($row) => ($row[0] ?? null) === 'refusal.pdf',
            );

            return $mail->hasTo('copy@outside.example')
                && $names->contains('refusal.pdf')
                && $listed;
        });

        $subjects = Mail::queued(Postcard::class)->filter(function (Postcard $mail) {
            return collect([$mail->attachment, ...$mail->extraAttachments])
                ->filter()
                ->pluck('name')
                ->contains('refusal.pdf');
        })->map(fn (Postcard $mail) => $mail->subjectLine)->unique();

        $this->assertCount(1, $subjects);
    }

    public function test_a_bad_copy_address_does_not_move_the_person_or_keep_the_file(): void
    {
        $staff = $this->staff();
        [, $main] = $this->family($staff);
        Mail::fake();

        $this->actingAs($staff)->post('/portal/cip/people/'.$main->uuid.'/status', [
            'status' => PersonStatus::POST_DENIED,
            'cc' => 'not-an-email',
            'attachment' => UploadedFile::fake()->createWithContent('refusal.pdf', '%PDF-1.4 refusal'),
        ], [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertStatus(422);

        $this->assertSame(PersonStatus::POST_APPROVAL, $main->fresh()->post_approval_status);
        $this->assertNull($main->fresh()->post_approval_apart);
        $this->assertNull(FileItem::query()->where('name', 'refusal.pdf')->first());
        Mail::assertNothingQueued();
    }

    public function test_a_bad_status_file_does_not_move_the_person(): void
    {
        $staff = $this->staff();
        [, $main] = $this->family($staff);

        $this->actingAs($staff)->post('/portal/cip/people/'.$main->uuid.'/status', [
            'status' => PersonStatus::POST_DENIED,
            'attachment' => UploadedFile::fake()->create('notes.docx', 20, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
        ], [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertStatus(422);

        $this->assertSame(PersonStatus::POST_APPROVAL, $main->fresh()->post_approval_status);
        $this->assertNull($main->fresh()->post_approval_apart);
        $this->assertSame(0, FileItem::query()->where('name', 'notes.docx')->count());
    }

    /* ── dependants walk on their own (2026-12-02) ─────────────────── */

    public function test_the_application_reaches_apply_for_cor_on_the_main_applicants_documents_alone(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse, $child] = $this->family($staff);
        $this->approve($application, $staff);

        $this->ready($application, $main, $staff);

        [$application, $main, $spouse, $child] = $this->reread($application);
        $this->assertSame(Status::APPLY_FOR_COR, $application->status, 'the dependants do not hold the file');
        $this->assertSame(PersonStatus::POST_APPROVED, $spouse->post_approval_status);
        $this->assertSame(PersonStatus::POST_APPROVED, $child->post_approval_status);
    }

    public function test_moving_the_application_does_not_move_a_dependant(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse] = $this->family($staff);
        $this->approve($application, $staff);
        $this->ready($application, $main, $staff);

        Confirmation::confirm($application->fresh(), $this->contactOn($application, $staff));
        Stages::record($application->fresh(), $staff, Stages::COR_SUBMITTED, Carbon::parse('2026-08-20'));
        Stages::record($application->fresh(), $staff, Stages::COR_RECEIVED, Carbon::parse('2026-08-21'));

        [$application, $main, $spouse] = $this->reread($application);
        $this->assertSame(Status::COR_RECEIVED, $application->status);
        $this->assertSame(PersonStatus::COR_RECEIVED, $main->post_approval_status, 'the main applicant is the file');
        $this->assertSame(PersonStatus::POST_APPROVED, $spouse->post_approval_status, 'a dependant stays on their own step');
    }

    public function test_a_dependants_paper_sent_back_puts_only_them_on_updates_required(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse, $child] = $this->family($staff);
        $this->approve($application, $staff);

        $slot = $this->slots($application, $spouse, Pack::COR)->first();
        $this->file($spouse, $slot, $staff);
        $this->actingAs($staff)
            ->postJson('/portal/cip/documents/'.$slot->uuid.'/request-changes', ['comment' => 'The notary stamp is not legible.'])
            ->assertOk();

        [$application, $main, $spouse, $child] = $this->reread($application);
        $this->assertSame(Status::POST_APPROVED, $application->status, 'the file is not held by a dependant\'s paper');
        $this->assertSame(PersonStatus::UPDATE_REQUIRED, $spouse->post_approval_status);
        $this->assertSame(PersonStatus::POST_APPROVED, $child->post_approval_status);
    }

    public function test_a_dependant_records_their_own_cor_steps_with_their_own_dates(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse] = $this->family($staff);
        $this->approve($application, $staff);
        $this->ready($application, $spouse, $staff);

        $this->assertSame(PersonStatus::APPLY_FOR_COR, $this->reread($application)[2]->post_approval_status);

        $this->move($staff, $spouse, PersonStatus::PENDING_COR, ['date' => '2026-09-01'])->assertOk();
        $this->move($staff, $spouse, PersonStatus::COR_RECEIVED, ['date' => '2026-09-15'])->assertOk();

        [$application, $main, $spouse] = $this->reread($application);
        $this->assertSame(PersonStatus::COR_RECEIVED, $spouse->post_approval_status);
        $this->assertSame(Status::POST_APPROVED, $application->status, 'the file did not follow');
        $this->assertSame(PersonStatus::POST_APPROVED, $main->post_approval_status);

        $dates = PersonStatus::datesPayload($spouse);
        $this->assertSame('2026-09-01', $dates['corSubmittedAt']);
        $this->assertSame('2026-09-15', $dates['corReceivedAt']);

        // Shown on the record, with the person's own buttons.
        $record = $this->actingAs($staff)->getJson('/portal/cip/applications/'.$application->uuid)->assertOk()->json('application');
        $shown = collect($record['dependents'])->firstWhere('id', $spouse->uuid);
        $this->assertSame('2026-09-15', $shown['statusDates']['corReceivedAt']);
        $this->assertTrue($shown['statusIndependent']);
        $this->assertContains(PersonStatus::APPLY_FOR_NIC, array_column($shown['availableStatuses'], 'value'));
    }

    public function test_a_dependants_cor_submission_waits_for_their_own_documents(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse] = $this->family($staff);
        $this->approve($application, $staff);

        $this->move($staff, $spouse, PersonStatus::PENDING_COR, ['date' => '2026-09-01'])->assertStatus(422);
        $this->assertSame(PersonStatus::POST_APPROVED, $this->reread($application)[2]->post_approval_status);
    }

    public function test_a_dependants_nic_papers_open_on_their_own_cor_and_their_cor_papers_lock_on_their_own_submission(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse] = $this->family($staff);
        $this->approve($application, $staff);
        $this->ready($application, $spouse, $staff);

        $corSlot = $this->slots($application, $spouse, Pack::COR)->first();
        $mainSlot = $this->slots($application, $main, Pack::COR)->first();
        $this->assertFalse(Package::locksDocument($corSlot->fresh()));

        $this->walkTo($spouse->fresh(), PersonStatus::APPLY_FOR_NIC, $staff);

        $this->assertTrue(Package::locksDocument($corSlot->fresh()), 'their COR papers froze with their own submission');
        $this->assertFalse(Package::locksDocument($mainSlot->fresh()), 'the main applicant\'s did not');
        $this->assertNotEmpty($this->slots($application, $spouse->fresh(), Pack::NIC), 'their NIC papers are open');
        $this->assertEmpty($this->slots($application, $main->fresh(), Pack::NIC), 'the main applicant\'s are not');
        $this->assertSame(PersonStatus::APPLY_FOR_NIC, $this->reread($application)[2]->post_approval_status);
    }

    public function test_the_main_applicant_has_no_buttons_of_their_own_and_a_dependant_has_theirs(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse] = $this->family($staff);
        $this->approve($application, $staff);
        $this->ready($application, $spouse, $staff);
        [$application, $main, $spouse] = $this->reread($application);

        $this->assertSame([], PersonStatus::availableTransitions($main->setRelation('application', $application), $staff));
        $this->assertContains(
            PersonStatus::PENDING_COR,
            array_column(PersonStatus::availableTransitions($spouse->setRelation('application', $application), $staff), 'value'),
        );
    }

    public function test_a_child_owed_no_nic_goes_from_their_cor_to_their_passport(): void
    {
        $staff = $this->staff();
        [$application, , , $child] = $this->family($staff);
        $this->approve($application, $staff);
        $this->ready($application, $child, $staff);

        $this->walkTo($child->fresh(), PersonStatus::APPLY_FOR_NIC, $staff);
        $child = $this->reread($application)[3];
        $this->assertSame(PersonStatus::COR_RECEIVED, $child->post_approval_status);

        $this->move($staff, $child, PersonStatus::APPLY_FOR_PASSPORT)->assertOk();
        $this->assertSame(PersonStatus::APPLY_FOR_PASSPORT, $this->reread($application)[3]->post_approval_status);
        $this->assertNotEmpty($this->slots($application, $child->fresh(), Pack::PASSPORT));
    }

    public function test_dependants_on_a_live_file_keep_their_place_at_the_switch(): void
    {
        $staff = $this->staff();
        [$application, $main, $spouse, $child] = $this->family($staff);
        $this->approve($application, $staff);
        foreach ([$main, $spouse, $child] as $person) {
            $this->ready($application, $person, $staff);
        }
        Confirmation::confirm($application->fresh(), $this->contactOn($application, $staff));
        Stages::record($application->fresh(), $staff, Stages::COR_SUBMITTED, Carbon::parse('2026-08-20'));
        Stages::record($application->fresh(), $staff, Stages::COR_RECEIVED, Carbon::parse('2026-08-21'));
        Engine::apply($application->fresh(), Status::APPLY_FOR_NIC, $staff);

        // As the old rule left them: on the file's step, no days of their own.
        $spouse->fresh()->forceFill(['post_approval_status' => PersonStatus::APPLY_FOR_NIC, 'post_approval_dates' => null])->save();
        $child->fresh()->forceFill(['post_approval_status' => PersonStatus::APPLY_FOR_NIC, 'post_approval_dates' => null])->save();

        $application = $application->fresh(['people']);
        foreach ($application->people as $person) {
            PersonStatus::seedIndependent($person->setRelation('application', $application), $application);
        }
        PersonStatus::settle($application->fresh());

        [, , $spouse, $child] = $this->reread($application);
        $this->assertSame(PersonStatus::APPLY_FOR_NIC, $spouse->post_approval_status, 'nobody moves at the switch');
        $this->assertSame('2026-08-20', PersonStatus::datesPayload($spouse)['corSubmittedAt']);
        $this->assertSame('2026-08-21', PersonStatus::datesPayload($spouse)['corReceivedAt']);
        // The child owes no NIC: their COR is in, their passport is theirs to start.
        $this->assertSame(PersonStatus::COR_RECEIVED, $child->post_approval_status);
    }

    /* ── the file closes after everyone (2026-12-03) ─────────────── */

    public function test_the_file_cannot_close_while_a_dependant_is_still_open(): void
    {
        $staff = $this->staff();
        [$application, , $spouse] = $this->family($staff);
        $this->approve($application, $staff);
        $application->fresh()->forceFill(['status' => Status::PASSPORT_DELIVERED])->save();

        $this->move($staff, $spouse, PersonStatus::CLOSED)->assertOk();

        try {
            Engine::apply($application->fresh(), Status::CLOSED, $staff);
            $this->fail('The file closed with a dependant still open.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('NOOR HADDAD', $e->getMessage());
            $this->assertStringNotContainsString('AMIRA', $e->getMessage());
        }
        $this->assertSame(Status::PASSPORT_DELIVERED, $application->fresh()->status);
    }

    public function test_closing_the_last_dependant_closes_a_file_whose_passport_is_delivered(): void
    {
        $staff = $this->staff();
        [$application, , $spouse, $child] = $this->family($staff);
        $this->approve($application, $staff);
        $application->fresh()->forceFill(['status' => Status::PASSPORT_DELIVERED])->save();

        $this->move($staff, $spouse, PersonStatus::CLOSED)->assertOk();
        $this->assertSame(Status::PASSPORT_DELIVERED, $application->fresh()->status, 'one is still open');

        $this->move($staff, $child, PersonStatus::CLOSED)->assertOk();
        $this->assertSame(Status::CLOSED, $application->fresh()->status, 'everyone closed: the file closes');
    }

    public function test_delivering_the_main_passport_closes_a_file_whose_dependants_are_closed(): void
    {
        $staff = $this->staff();
        [$application, , $spouse, $child] = $this->family($staff);
        $this->approve($application, $staff);
        $this->move($staff, $spouse, PersonStatus::CLOSED)->assertOk();
        $this->move($staff, $child, PersonStatus::CLOSED)->assertOk();
        $this->assertSame(Status::POST_APPROVED, $application->fresh()->status, 'the main applicant is not done yet');

        $application->fresh()->forceFill(['status' => Status::PASSPORT_RECEIVED, 'passport_received_at' => now()])->save();
        Stages::record($application->fresh(), $staff, Stages::PASSPORT_DELIVERED, Carbon::parse('2026-12-03'));

        $this->assertSame(Status::CLOSED, $application->fresh()->status);
    }

    public function test_a_denied_dependant_counts_as_finished(): void
    {
        $staff = $this->staff();
        [$application, , $spouse, $child] = $this->family($staff);
        $this->approve($application, $staff);
        $application->fresh()->forceFill(['status' => Status::PASSPORT_DELIVERED])->save();

        $this->move($staff, $spouse, PersonStatus::CLOSED)->assertOk();
        $this->assertSame(Status::PASSPORT_DELIVERED, $application->fresh()->status, 'the child is still open');

        $this->move($staff, $child, PersonStatus::POST_DENIED)->assertOk();
        $this->assertSame(Status::CLOSED, $application->fresh()->status, 'closed or denied, everyone is finished');
    }

    /* ── a dependant's own steps are emailed (2026-12-03) ─────────── */

    public function test_a_dependants_own_step_is_emailed_with_them_named(): void
    {
        Mail::fake();
        $staff = $this->staff();
        [$application, , $spouse] = $this->family($staff);
        $this->approve($application, $staff);
        $contact = $this->contactOn($application, $staff);
        $this->ready($application, $spouse, $staff);

        $this->move($staff, $spouse, PersonStatus::PENDING_COR, ['date' => '2026-12-01'])->assertOk();

        $mails = Mail::queued(Postcard::class, fn (Postcard $mail) => $mail->hasTo($contact->email)
            && str_contains((string) $mail->subjectLine, 'AMIRA HADDAD'));
        $this->assertCount(1, $mails, 'the provider hears of the dependant\'s step');
        $this->assertStringContainsString('PENDING COR', strtoupper((string) $mails->first()->subjectLine));
        $this->assertStringContainsString($application->displayNumber(), (string) $mails->first()->subjectLine);
    }
}
