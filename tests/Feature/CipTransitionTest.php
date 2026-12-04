<?php

namespace Tests\Feature;

use App\Mail\Postcard;
use App\Models\ActivityLog;
use App\Models\CipApplication;
use App\Models\CipDocument;
use App\Models\CipEvent;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\FileItem;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\Assignments;
use App\Support\Cip\CipAccess;
use App\Support\Cip\Engine;
use App\Support\Cip\Phase;
use App\Support\Cip\Stages;
use App\Support\Cip\Status;
use App\Support\Cip\Tree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Section 6 — the lifecycle over HTTP.
 *
 * The engine's own rules are proved in {@see CipEngineTest}; what is proved
 * here is that the endpoint is a door to them and not a second set of them: a
 * legal edge goes through, an illegal one comes back as the caller's mistake
 * rather than a server fault, and an actor without the capability is refused
 * with nothing written behind them.
 */
class CipTransitionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every edge in the lifecycle, written out rather than read from the
     * engine.
     *
     * A test that asked the map what the map allows would pass whatever the
     * map said, including a transition somebody added by accident. This is the
     * lifecycle the brief describes, stated independently.
     */
    /**
     * Targets the generic endpoint refuses because a dedicated verb owns them:
     * filing a draft checks the checklist, recording a submission carries the
     * CIP number, recording a query stores the date the Unit asked, recording
     * acceptance stores the date the Unit took the file, recording a decision
     * stores the outcome and its date.
     */
    private const OWNED_ELSEWHERE = [
        'new', 'pending_review', 'non_compliant', 'dd_query', 'background_check', 'delayed', 'granted', 'denied',
        'pending_cor', 'cor_received', 'pending_nic', 'nic_received',
        'pending_passport', 'passport_received', 'passport_delivered', 'closed',
    ];

    private const EDGES = [
        [Status::DRAFT, Status::NEW],
        [Status::NEW, Status::REVIEW_APPLICATION],
        [Status::REVIEW_APPLICATION, Status::ASSESSMENT_FEEDBACK],
        [Status::REVIEW_APPLICATION, Status::READY_TO_SUBMIT],
        [Status::ASSESSMENT_FEEDBACK, Status::UPDATE_REQUIRED],
        [Status::ASSESSMENT_FEEDBACK, Status::READY_TO_SUBMIT],
        [Status::UPDATE_REQUIRED, Status::ASSESSMENT_FEEDBACK],
        [Status::READY_TO_SUBMIT, Status::PENDING_REVIEW],
        [Status::READY_TO_SUBMIT, Status::UPDATE_REQUIRED],
        [Status::PENDING_REVIEW, Status::NON_COMPLIANT],
        [Status::PENDING_REVIEW, Status::BACKGROUND_CHECK],
        [Status::NON_COMPLIANT, Status::PENDING_REVIEW],
        [Status::NON_COMPLIANT, Status::BACKGROUND_CHECK],
        [Status::BACKGROUND_CHECK, Status::DD_QUERY],
        [Status::BACKGROUND_CHECK, Status::DELAYED],
        [Status::BACKGROUND_CHECK, Status::GRANTED],
        [Status::BACKGROUND_CHECK, Status::DENIED],
        [Status::DD_QUERY, Status::BACKGROUND_CHECK],
        [Status::DD_QUERY, Status::GRANTED],
        [Status::DD_QUERY, Status::DENIED],
        [Status::DELAYED, Status::DD_QUERY],
        [Status::DELAYED, Status::GRANTED],
        [Status::DELAYED, Status::DENIED],
        [Status::GRANTED, Status::POST_APPROVAL],
        [Status::APPLY_FOR_COR, Status::PENDING_COR],
        [Status::PENDING_COR, Status::COR_RECEIVED],
        [Status::COR_RECEIVED, Status::APPLY_FOR_NIC],
        [Status::APPLY_FOR_NIC, Status::PENDING_NIC],
        [Status::PENDING_NIC, Status::NIC_RECEIVED],
        [Status::NIC_RECEIVED, Status::APPLY_FOR_PASSPORT],
        [Status::APPLY_FOR_PASSPORT, Status::PENDING_PASSPORT],
        [Status::PENDING_PASSPORT, Status::PASSPORT_RECEIVED],
        [Status::PASSPORT_RECEIVED, Status::PASSPORT_DELIVERED],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // The module ships dark behind FEATURE_CIP, and every cip.* capability
        // is denied — administrators included — while it is off.
        config(['services.cip.enabled' => true]);
    }

    private function user(string $accountType): User
    {
        $user = User::factory()->create([
            'status' => 'approved',
            'account_type' => $accountType,
        ]);

        // The portal's middleware group asks for all of these before a request
        // reaches a controller at all.
        $user->forceFill([
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'onboarding_completed_at' => now(),
        ])->save();

        return $user;
    }

    private function provider(): CipProvider
    {
        return CipProvider::firstOrCreate(['code' => 'GAL'], ['name' => 'Galaxy']);
    }

    /** A provider firm with one active contact who can sign in. */
    private function providerWithContact(string $code = 'GAL'): array
    {
        $company = Company::create(['uid' => strtolower($code).'-firm', 'name' => $code.' Firm']);
        $contact = $this->user(Role::CLIENT);
        CompanyMember::create([
            'company_id' => $company->id,
            'user_id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'role' => 'member',
            'status' => CompanyMember::STATUS_ACTIVE,
        ]);
        $provider = CipProvider::create([
            'name' => $code.' Provider', 'code' => $code, 'company_id' => $company->id,
        ]);

        return [$provider, $contact];
    }

    /** An application, and the main applicant every application is filed for. */
    private function application(User $creator, array $attributes = []): CipApplication
    {
        $application = Applications::create($this->provider(), $creator, $attributes);

        CipPerson::create([
            'application_id' => $application->id,
            'role' => CipPerson::ROLE_MAIN_APPLICANT,
            'first_name' => 'Chen',
            'last_name' => 'Wei',
        ]);

        return $application;
    }

    /** Put an application at a point in the lifecycle without walking it there. */
    private function at(CipApplication $application, string $status): CipApplication
    {
        $application->forceFill(['status' => $status])->save();

        return $application;
    }

    private function slot(CipApplication $application, string $type, string $label, bool $required = true): CipDocument
    {
        return CipDocument::create([
            'application_id' => $application->id,
            'person_id' => $application->people()->first()->id,
            'type' => $type,
            'label' => $label,
            'required' => $required,
        ]);
    }

    private function statusUrl(CipApplication $application): string
    {
        return '/portal/cip/applications/'.$application->uuid.'/status';
    }

    private function submitUrl(CipApplication $application): string
    {
        return '/portal/cip/applications/'.$application->uuid.'/submit';
    }

    public function test_every_legal_edge_drives_through_the_endpoint(): void
    {
        // An administrator holds every cip.* capability, so the walk proves the
        // edges rather than the permissions — those have a test of their own.
        $admin = $this->user(Role::ADMINISTRATOR);

        foreach (self::EDGES as [$from, $to]) {
            // Targets that carry work the state alone does not — see
            // refuseIfItHasItsOwnVerb. They are walked by the tests that own
            // them, and refused here on purpose.
            if (in_array($to, self::OWNED_ELSEWHERE, true)) {
                continue;
            }

            $application = $this->at($this->application($admin), $from);

            if (Status::inLane($from) || Status::inLane($to)) {
                $application->forceFill(['phase' => Phase::POST_APPROVAL])->save();
            }

            $this->actingAs($admin)
                ->postJson($this->statusUrl($application), ['status' => $to])
                ->assertOk()
                ->assertJsonPath('application.status', $to)
                ->assertJsonPath('application.statusLabel', Status::label($to));

            $this->assertSame($to, $application->fresh()->status, $from.' → '.$to.' did not move the row');

            $this->assertDatabaseHas('cip_events', [
                'application_id' => $application->id,
                'action' => 'status_changed',
                'from_status' => $from,
                'to_status' => $to,
                'actor_id' => $admin->id,
            ]);
        }
    }

    public function test_an_edge_outside_the_lifecycle_is_refused_and_writes_nothing(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($admin);
        $events = CipEvent::count();
        // An officer: the firm's administrators may set any status.
        $officer = $this->user(Role::REVIEWING_OFFICER);

        // Nothing is granted straight out of a draft.
        $this->actingAs($officer)
            ->postJson($this->statusUrl($application), ['status' => Status::GRANTED])
            ->assertStatus(422);

        // And a status the vocabulary has never heard of is the same refusal,
        // not the 500 an uncaught argument exception would have been.
        $this->actingAs($officer)
            ->postJson($this->statusUrl($application), ['status' => 'approved_ish'])
            ->assertStatus(422);

        $this->assertSame(Status::NEW, $application->fresh()->status);
        $this->assertSame($events, CipEvent::count(), 'a refused transition left a trail');
    }

    public function test_an_actor_without_the_capability_is_refused(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $client = $this->user(Role::CLIENT);

        $application = $this->at($this->application($admin), Status::BACKGROUND_CHECK);
        $events = CipEvent::count();

        // External accounts without a slice of this file are told it does not
        // exist — never that a capability they do not hold was refused.
        $this->actingAs($client)
            ->postJson($this->statusUrl($application), ['status' => Status::DELAYED])
            ->assertNotFound();

        $this->assertSame(Status::BACKGROUND_CHECK, $application->fresh()->status);
        $this->assertSame($events, CipEvent::count());
    }

    public function test_a_draft_missing_the_applicants_required_documents_cannot_be_submitted(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($admin);

        $this->slot($application, 'valid_passport', 'Valid passport');
        $this->slot($application, 'birth_certificate', 'Birth certificate');
        $this->slot($application, 'marriage_certificate', 'Marriage certificate', required: false);

        $events = CipEvent::count();

        $response = $this->actingAs($admin)
            ->postJson($this->submitUrl($application))
            ->assertStatus(422);

        // Named, not counted: whoever pressed submit is usually the person who
        // has to go and find them.
        $message = $response->json('message');
        $this->assertStringContainsString('Valid passport', $message);
        $this->assertStringContainsString('Birth certificate', $message);

        // An optional requirement is not a reason to hold the application.
        $this->assertStringNotContainsString('Marriage certificate', $message);
        $this->assertEqualsCanonicalizing(
            ['Valid passport', 'Birth certificate'],
            $response->json('outstanding'),
        );

        $this->assertSame(Status::NEW, $application->fresh()->status);
        $this->assertSame($events, CipEvent::count(), 'a refused submission half-happened');
    }

    public function test_external_accounts_cannot_change_application_status(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);

        // A private client filing for themselves.
        $account = $this->user(Role::CLIENT);
        $client = Client::create([
            'uid' => 'chen-wei',
            'name' => 'Chen Wei',
            'user_id' => $account->id,
            'created_by' => $staff->id,
            'data' => [],
        ]);

        $application = $this->application($account, ['client_id' => $client->id]);
        $application->forceFill(['status' => Status::DRAFT])->save();
        $this->slot($application, 'marriage_certificate', 'Marriage certificate', required: false);

        $this->assertFalse(CipAccess::canChangeApplicationStatus($account));

        $this->actingAs($account)
            ->postJson($this->submitUrl($application))
            ->assertForbidden();

        $this->assertSame(Status::DRAFT, $application->fresh()->status);
        $this->assertDatabaseMissing('cip_events', [
            'application_id' => $application->id,
            'action' => 'status_changed',
        ]);
    }

    public function test_a_service_provider_contact_cannot_change_application_status(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        [$provider, $contact] = $this->providerWithContact();

        $application = $this->application($contact, ['provider_id' => $provider->id]);
        $application->forceFill(['status' => Status::NEW])->save();

        $this->assertTrue(CipAccess::isProviderContact($contact));
        $this->assertFalse(CipAccess::canChangeApplicationStatus($contact));

        $this->actingAs($contact)
            ->postJson($this->statusUrl($application), ['status' => Status::REVIEW_APPLICATION])
            ->assertForbidden();

        $this->assertSame(Status::NEW, $application->fresh()->status);
    }

    public function test_reviewing_officers_and_administrators_may_change_application_status(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $application = $this->application($admin);
        Assignments::assign($application->fresh(), $officer, $admin);

        $this->assertTrue(CipAccess::canChangeApplicationStatus($admin));
        $this->assertTrue(CipAccess::canChangeApplicationStatus($officer));

        $this->actingAs($officer)
            ->postJson($this->statusUrl($application), ['status' => Status::REVIEW_APPLICATION])
            ->assertOk()
            ->assertJsonPath('application.status', Status::REVIEW_APPLICATION);
    }

    public function test_a_status_change_still_lands_when_the_activity_log_cannot_be_written(): void
    {
        Mail::fake();

        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($admin);
        $done = false;

        ActivityLog::creating(function () use (&$done) {
            if ($done) {
                return;
            }
            $done = true;

            throw new \RuntimeException('activity log unavailable');
        });

        $this->actingAs($admin)
            ->postJson($this->statusUrl($application), ['status' => Status::REVIEW_APPLICATION])
            ->assertOk()
            ->assertJsonPath('application.status', Status::REVIEW_APPLICATION);

        $this->assertSame(Status::REVIEW_APPLICATION, $application->fresh()->status);
    }

    public function test_a_status_change_copies_the_notice_to_the_addresses_named_on_it(): void
    {
        Mail::fake();

        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($admin);

        $this->actingAs($admin)
            ->postJson($this->statusUrl($application), [
                'status' => Status::REVIEW_APPLICATION,
                'cc' => 'copy@outside.example; '.$admin->email,
            ])
            ->assertOk();

        $this->assertSame(Status::REVIEW_APPLICATION, $application->fresh()->status);

        $outside = collect(Mail::queued(Postcard::class))->filter(
            fn (Postcard $mail) => $mail->hasTo('copy@outside.example'),
        );
        $this->assertCount(1, $outside);

        $adminMail = collect(Mail::queued(Postcard::class))->filter(
            fn (Postcard $mail) => $mail->hasTo($admin->email),
        );
        $this->assertLessThanOrEqual(1, $adminMail->count());
    }

    public function test_a_status_change_refuses_an_address_that_is_not_an_email(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($admin);

        $this->actingAs($admin)
            ->postJson($this->statusUrl($application), [
                'status' => Status::REVIEW_APPLICATION,
                'cc' => 'not-an-email',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cc');

        $this->assertNotSame(Status::REVIEW_APPLICATION, $application->fresh()->status);
    }

    public function test_the_available_transitions_are_the_readers_own(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $employee = $this->user(Role::EMPLOYEE);

        $reviewing = $this->at($this->application($admin), Status::REVIEW_APPLICATION);
        $this->assertSame(
            [Status::ASSESSMENT_FEEDBACK, Status::READY_TO_SUBMIT, Status::WITHDRAWN],
            Engine::availableTransitions($reviewing, $officer),
        );
        $this->assertSame([], Engine::availableTransitions($reviewing, $employee));

        $application = $this->at($this->application($admin), Status::ASSESSMENT_FEEDBACK);

        // Officers hold both review and compliance verbs; parked employees hold
        // neither.
        $this->assertSame(
            [Status::UPDATE_REQUIRED, Status::READY_TO_SUBMIT, Status::WITHDRAWN],
            Engine::availableTransitions($application, $officer),
        );
        $this->assertSame([], Engine::availableTransitions($application, $employee));

        $ready = $this->at($this->application($admin), Status::READY_TO_SUBMIT);
        $this->assertEqualsCanonicalizing(
            [Status::PENDING_REVIEW, Status::UPDATE_REQUIRED, Status::WITHDRAWN],
            Engine::availableTransitions($ready, $officer),
        );
        $this->assertSame([], Engine::availableTransitions($ready, $employee));

        // A grant can still move into post-approval; that is the next lane,
        // not an undo of the decision. Officers and administrators both drive
        // it. New appeal sits beside it: an approval can be disputed too, on
        // its terms or over somebody left off the file.
        $granted = $this->at($this->application($admin), Status::GRANTED);
        $this->assertSame(
            [Status::POST_APPROVAL, Status::NEW_APPEAL, Status::WITHDRAWN],
            Engine::availableTransitions($granted, $admin),
        );
        $this->assertSame(
            [Status::POST_APPROVAL, Status::NEW_APPEAL, Status::WITHDRAWN],
            Engine::availableTransitions($granted, $officer),
        );
        $this->assertContains(Status::ASSESSMENT_FEEDBACK, Engine::availableOverrides($granted, $admin));
        // Overrides are the administrators' alone; the officer does not see them at all.
        $this->assertSame([], Engine::availableOverrides($granted, $officer));
        $this->assertSame([], Engine::lockedStatuses($granted, $officer));

        $post = $this->at($this->application($admin), Status::POST_APPROVAL);
        $post->forceFill(['phase' => Phase::POST_APPROVAL])->save();
        // The decision gates the lane: a file that has just crossed over is
        // approved or denied before it collects any COR paper.
        $this->assertSame(
            [Status::UPDATE_REQUIRED, Status::POST_APPROVED, Status::POST_DENIED, Status::WITHDRAWN],
            Engine::availableTransitions($post, $officer),
        );
        $this->assertNotContains(Status::ASSESSMENT_FEEDBACK, Engine::availableTransitions($post, $officer));
        // An administrator, who skips the lifecycle's requirements, is
        // offered every status by hand, the other lane's included.
        $this->assertContains(Status::READY_TO_SUBMIT, Engine::availableOverrides($post, $admin));

        $apply = $this->at($this->application($admin), Status::APPLY_FOR_COR);
        $apply->forceFill(['phase' => Phase::POST_APPROVAL])->save();
        $this->assertSame(
            [Status::UPDATE_REQUIRED, Status::POST_APPROVED, Status::WITHDRAWN],
            Engine::availableTransitions($apply, $officer),
        );
        $this->assertNotContains(Status::PENDING_COR, Engine::availableTransitions($apply, $admin));
        $this->assertContains(Status::PENDING_COR, Engine::availableOverrides($apply, $admin));
        $this->assertContains(Status::PASSPORT_DELIVERED, Engine::availableOverrides($apply, $admin));
    }

    /**
     * A denied file is offered no stage buttons.
     *
     * Every stage records something that happened to a file working its way
     * through — a COR sent, a passport received. A refused one skipped all of
     * them, so "Record passport delivered" on a DENIED file was offering to
     * record the delivery of a passport nobody was issued. It still closes,
     * from the picker.
     */
    public function test_a_denied_file_has_no_stage_button_but_can_still_close(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);

        $denied = $this->at($this->application($admin), Status::POST_DENIED);
        $denied->forceFill(['phase' => Phase::POST_APPROVAL])->save();

        $this->assertNull(
            Stages::payload($denied->fresh(), $admin),
            'A denied file has no stage left to record.',
        );
        $this->assertContains(
            Status::CLOSED,
            Engine::availableTransitions($denied->fresh(), $admin),
            'It still has to be closable.',
        );

        // A file actually working the lane keeps its stage button, and Closed
        // stays the verb's rather than the picker's.
        $working = $this->at($this->application($admin), Status::PASSPORT_RECEIVED);
        $working->forceFill(['phase' => Phase::POST_APPROVAL])->save();

        $this->assertSame(
            'Record passport delivered',
            Stages::payload($working->fresh(), $admin)['label'] ?? null,
        );
        // An administrator may still set it by hand; no officer is offered it.
        $this->assertContains(
            Status::PASSPORT_DELIVERED,
            Engine::availableOverrides($working->fresh(), $admin),
        );
        $this->assertSame([], Engine::availableOverrides($working->fresh(), $this->user(Role::REVIEWING_OFFICER)));
    }

    /**
     * Only an administrator sets a status off the lifecycle map, in either
     * lane. An officer drives the mapped next steps and sees the rest of the
     * lifecycle locked.
     */
    /**
     * After the passport is delivered the one status left is Closed: offered
     * as the ordinary next step (not a greyed-out override), and nothing
     * else at all — no override list for an administrator, no greyed rows
     * for anyone.
     */
    public function test_a_delivered_passport_has_closed_as_its_only_next_status(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER);

        $delivered = $this->at($this->application($admin), Status::PASSPORT_DELIVERED);
        $delivered->forceFill(['phase' => Phase::POST_APPROVAL])->save();
        $delivered = $delivered->fresh();

        foreach ([$admin, $officer] as $reader) {
            $this->assertSame([Status::CLOSED], Engine::availableTransitions($delivered, $reader));
            // An administrator may still set any status by hand.
            if ($reader === $officer) {
                $this->assertSame([], Engine::availableOverrides($delivered, $reader));
            }
            $this->assertSame([], Engine::lockedStatuses($delivered, $reader));
            $this->assertSame([], Engine::stageStatuses($delivered, $reader));
        }

        // Closed is a normal move: no override, no reason asked for.
        $this->actingAs($admin)
            ->postJson('/portal/cip/applications/'.$delivered->uuid.'/status', ['status' => Status::CLOSED])
            ->assertOk();
        $this->assertSame(Status::CLOSED, $delivered->fresh()->status);
    }

    public function test_only_an_administrator_may_set_statuses_off_the_map(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $officer = $this->user(Role::REVIEWING_OFFICER);
        $employee = $this->user(Role::EMPLOYEE);

        $this->assertTrue(CipAccess::canOverrideStatus($admin));
        $this->assertFalse(CipAccess::canOverrideStatus($officer));
        $this->assertFalse(CipAccess::canOverrideStatus($employee));

        $granted = $this->at($this->application($admin), Status::GRANTED);
        $this->assertContains(Status::ASSESSMENT_FEEDBACK, Engine::availableOverrides($granted, $admin));
        $this->assertSame([], Engine::availableOverrides($granted, $officer));
        $this->assertSame([], Engine::lockedStatuses($granted, $officer));
        $this->assertSame([], Engine::lockedStatuses($granted, $admin));

        // A new file's next step is still the officer's to drive.
        $fresh = $this->application($admin);
        $this->assertSame([Status::REVIEW_APPLICATION, Status::WITHDRAWN], Engine::availableTransitions($fresh, $officer));

        // Post-approval reads the same way.
        $post = $this->at($this->application($admin), Status::POST_APPROVAL);
        $post->forceFill(['phase' => Phase::POST_APPROVAL])->save();
        $this->assertContains(Status::ASSESSMENT_FEEDBACK, Engine::availableOverrides($post, $admin));
        $this->assertSame([], Engine::availableOverrides($post, $officer));
        $this->assertSame([], Engine::lockedStatuses($post, $officer));

        $working = $this->at($this->application($admin), Status::APPLY_FOR_COR);
        $working->forceFill(['phase' => Phase::POST_APPROVAL])->save();
        foreach ([Status::ASSESSMENT_FEEDBACK, Status::PENDING_REVIEW, Status::BACKGROUND_CHECK, Status::DD_QUERY] as $preApproval) {
            $this->assertContains($preApproval, Engine::availableOverrides($working, $admin));
            $this->assertNotContains($preApproval, Engine::availableTransitions($working, $admin));
        }
        // Every status, the dated steps included: administrators skip the
        // lifecycle's requirements.
        $this->assertContains(Status::PENDING_COR, Engine::availableOverrides($working, $admin));

        // Refused at the write as well as hidden in the picker.
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        Engine::set($granted, Status::ASSESSMENT_FEEDBACK, $officer, ['note' => 'Pulling it back.']);
    }

    public function test_the_payload_says_what_this_reader_may_do_next(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $reviewer = $this->user(Role::REVIEWING_OFFICER);

        $application = $this->at($this->application($admin), Status::REVIEW_APPLICATION);
        // Their file — an officer reads only what they hold.
        Assignments::assign($application->fresh(), $reviewer, $admin);
        $application = $application->fresh();

        $next = $this->actingAs($reviewer)
            ->postJson($this->statusUrl($application), ['status' => Status::ASSESSMENT_FEEDBACK])
            ->assertOk()
            ->json('application.availableTransitions');

        $this->assertSame(
            [Status::UPDATE_REQUIRED, Status::READY_TO_SUBMIT, Status::WITHDRAWN],
            array_column($next, 'value'),
        );
        $this->assertSame('Updates Required', $next[0]['label']);
    }

    public function test_a_note_travels_into_the_audit_row(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        // An edge this endpoint actually owns: a decision has its own verb.
        $application = $this->at($this->application($admin), Status::REVIEW_APPLICATION);

        $this->actingAs($admin)
            ->postJson($this->statusUrl($application), [
                'status' => Status::ASSESSMENT_FEEDBACK,
                'note' => 'The Unit wrote on 14 August.',
            ])->assertOk();

        $event = CipEvent::query()->latest('id')->first();

        $this->assertSame(Status::ASSESSMENT_FEEDBACK, $event->to_status);
        $this->assertSame('The Unit wrote on 14 August.', $event->meta['note']);
    }

    public function test_an_application_the_reader_cannot_see_is_a_404(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->application($admin);
        $stranger = $this->user(Role::CLIENT);

        // 404, not 403: being refused is being told it is there.
        $this->actingAs($stranger)
            ->postJson($this->statusUrl($application), ['status' => Status::NEW])
            ->assertNotFound();

        $this->actingAs($stranger)
            ->postJson($this->submitUrl($application))
            ->assertNotFound();

        $this->assertSame(Status::NEW, $application->fresh()->status);
    }

    /**
     * A file going back to the Unit with its query answered keeps its number
     * and the day it first went.
     *
     * The companion to the refusal below: Non-compliant → Pending review is
     * the one edge into Pending review that is not a first submission, and
     * asking for a CIP number the application already carries would either
     * duplicate it or overwrite it with a retype.
     */
    public function test_a_file_already_submitted_may_go_back_to_the_unit_bare(): void
    {
        $staff = $this->user(Role::ADMINISTRATOR);
        $application = $this->at($this->application($staff), Status::NON_COMPLIANT);
        $application->forceFill([
            'cip_number' => '10T1G12661P',
            'submitted_at' => '2026-01-31',
        ])->save();

        $this->actingAs($staff)
            ->postJson($this->statusUrl($application), ['status' => 'pending_review'])
            ->assertOk()
            ->assertJsonPath('application.status', Status::PENDING_REVIEW);

        $this->assertSame('2026-01-31', $application->refresh()->submitted_at->toDateString());
    }

    /**
     * The generic endpoint must not be a way round the verbs that guard.
     *
     * Every status below has a door of its own that does more than move the
     * row — checks the applicant's documents, records the CIP number, stores
     * the decision. Reachable here, those checks were decorative.
     */
    public function test_the_status_endpoint_refuses_the_edges_that_have_their_own_verb(): void
    {
        // Refused to an officer. The firm's administrators may set any of
        // these by hand; see CipAdminSkipsRequirementsTest.
        $admin = $this->user(Role::ADMINISTRATOR);
        $staff = $this->user(Role::REVIEWING_OFFICER);
        $application = $this->application($admin);

        // Leftover Draft → New belongs to submit(), which checks the checklist.
        $draft = $this->at($this->application($admin), Status::DRAFT);
        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$draft->uuid.'/status', ['status' => 'new'])
            ->assertStatus(422);

        $this->assertSame(Status::DRAFT, $draft->refresh()->status, 'and it moved nothing');

        // Ready to submit → Pending review belongs to the submission verb.
        $ready = $this->at($this->application($admin), Status::READY_TO_SUBMIT);
        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$ready->uuid.'/status', ['status' => 'pending_review'])
            ->assertStatus(422);

        $this->assertSame(Status::READY_TO_SUBMIT, $ready->refresh()->status);

        /*
         * And from anywhere else it has never been submitted from.
         *
         * The guard used to name Ready to submit, but the status picker offers
         * every status from every status — so the same hole stood open one
         * step to the side, and a reader who reached Pending review from
         * anywhere but the expected step wrote no CIP number and no date. What
         * decides is whether the file has ever gone to the Unit, not where it
         * stands.
         */
        $unsent = $this->at($this->application($admin), Status::REVIEW_APPLICATION);
        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$unsent->uuid.'/status', ['status' => 'pending_review'])
            ->assertStatus(422);

        $this->assertSame(Status::REVIEW_APPLICATION, $unsent->refresh()->status);
        $this->assertNull($unsent->refresh()->submitted_at);

        $pending = $this->at($this->application($admin), Status::PENDING_REVIEW);
        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$pending->uuid.'/status', ['status' => 'non_compliant'])
            ->assertStatus(422);
        $this->assertSame(Status::PENDING_REVIEW, $pending->refresh()->status);
        $this->assertNull($pending->refresh()->query_received_at);

        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$pending->uuid.'/status', ['status' => 'background_check'])
            ->assertStatus(422);
        $this->assertSame(Status::PENDING_REVIEW, $pending->refresh()->status);
        $this->assertNull($pending->refresh()->accepted_at);

        $check = $this->at($this->application($admin), Status::BACKGROUND_CHECK);
        $this->actingAs($staff)
            ->postJson('/portal/cip/applications/'.$check->uuid.'/status', ['status' => 'delayed'])
            ->assertStatus(422);
        $this->assertSame(Status::BACKGROUND_CHECK, $check->refresh()->status);

        foreach (['granted', 'denied'] as $owned) {
            $this->actingAs($staff)
                ->postJson('/portal/cip/applications/'.$application->uuid.'/status', ['status' => $owned])
                ->assertStatus(422);
        }

        $this->assertSame(Status::NEW, $application->refresh()->status);
        $this->assertSame(0, CipEvent::where('action', CipEvent::ACTION_STATUS_CHANGED)->count());
    }

    public function test_recording_a_decision_writes_the_outcome_and_moves_the_status(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->at($this->application($admin), Status::BACKGROUND_CHECK);

        $this->postCipDecision($admin, $application->uuid, [
            'decision' => Status::GRANTED,
            'decidedAt' => '2026-08-10',
        ])
            ->assertOk()
            ->assertJsonPath('application.status', Status::GRANTED)
            ->assertJsonPath('application.statusLabel', 'Approved')
            ->assertJsonPath('application.decidedAt', '2026-08-10')
            ->assertJsonPath('application.decision', Status::GRANTED);

        $fresh = $application->fresh();
        $this->assertSame(Status::GRANTED, $fresh->status);
        $this->assertSame(CipApplication::DECISION_GRANTED, $fresh->decision);
        $this->assertSame('2026-08-10', $fresh->decided_at->toDateString());

        $this->assertDatabaseHas('cip_events', [
            'application_id' => $application->id,
            'action' => CipEvent::ACTION_DECISION_RECORDED,
            'actor_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('cip_events', [
            'application_id' => $application->id,
            'action' => CipEvent::ACTION_STATUS_CHANGED,
            'from_status' => Status::BACKGROUND_CHECK,
            'to_status' => Status::GRANTED,
        ]);
    }

    public function test_an_officer_may_record_a_decision(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $reviewer = $this->user(Role::REVIEWING_OFFICER);
        $application = $this->at($this->application($admin), Status::BACKGROUND_CHECK);
        Assignments::assign($application->fresh(), $reviewer, $admin);
        $application = $application->fresh();

        $this->postCipDecision($reviewer, $application->uuid, [
            'decision' => Status::DENIED,
            'decidedAt' => '2026-08-10',
        ])
            ->assertOk()
            ->assertJsonPath('application.status', Status::DENIED);
    }

    public function test_an_application_status_change_can_file_a_document_in_the_main_applicant_folder(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->at($this->application($admin), Status::NEW);

        $this->actingAs($admin)->post($this->statusUrl($application), [
            'status' => Status::REVIEW_APPLICATION,
            'attachment' => UploadedFile::fake()->createWithContent('cover.pdf', '%PDF-1.4 cover'),
        ], [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk()
            ->assertJsonPath('application.status', Status::REVIEW_APPLICATION);

        $application = $application->fresh(['people']);
        $main = $application->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $folder = Tree::personFolder($main, Tree::provision($application, $admin), $admin);
        $file = FileItem::query()->where('name', 'cover.pdf')->first();

        $this->assertNotNull($file);
        $this->assertSame($folder->id, $file->folder_id);
        $this->assertSame('Main Applicant', $file->folder->name);
        $this->assertDatabaseHas('cip_events', [
            'application_id' => $application->id,
            'action' => CipEvent::ACTION_STATUS_ATTACHMENT,
        ]);
    }

    public function test_a_pre_approval_status_change_includes_the_attached_file_in_the_email(): void
    {
        Mail::fake();

        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->at($this->application($admin), Status::NEW);

        $this->actingAs($admin)->post($this->statusUrl($application), [
            'status' => Status::REVIEW_APPLICATION,
            'cc' => 'copy@outside.example',
            'attachment' => UploadedFile::fake()->createWithContent('cover.pdf', '%PDF-1.4 cover'),
        ], [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk();

        $this->assertSame(1, FileItem::query()->where('name', 'cover.pdf')->count());

        Mail::assertQueued(Postcard::class, function (Postcard $mail) {
            $listed = collect($mail->payload['files'] ?? [])->contains(
                fn ($row) => ($row[0] ?? null) === 'cover.pdf',
            );

            return $mail->hasTo('copy@outside.example')
                && $mail->attachment !== null
                && $mail->attachment->name === 'cover.pdf'
                && $listed;
        });
    }

    public function test_a_refused_pre_approval_status_change_does_not_keep_or_email_the_file(): void
    {
        Mail::fake();

        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->at($this->application($admin), Status::NEW);

        // Refused to an officer; the firm's administrators may set Delayed.
        $this->actingAs($this->user(Role::REVIEWING_OFFICER))->post($this->statusUrl($application), [
            'status' => Status::DELAYED,
            'attachment' => UploadedFile::fake()->createWithContent('cover.pdf', '%PDF-1.4 cover'),
        ], [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertStatus(422);

        $this->assertSame(Status::NEW, $application->fresh()->status);
        $this->assertNull(FileItem::query()->where('name', 'cover.pdf')->first());
        Mail::assertNothingQueued();
    }

    public function test_a_post_approval_status_change_includes_the_attached_file_in_the_email(): void
    {
        Mail::fake();

        $admin = $this->user(Role::ADMINISTRATOR);
        $application = $this->at($this->application($admin), Status::POST_APPROVAL);
        $application->forceFill(['phase' => Phase::POST_APPROVAL])->save();

        $this->actingAs($admin)->post($this->statusUrl($application), [
            'status' => Status::UPDATE_REQUIRED,
            'cc' => 'copy@outside.example',
            'attachment' => UploadedFile::fake()->createWithContent('scan.pdf', '%PDF-1.4 scan'),
        ], [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk()
            ->assertJsonPath('application.status', Status::UPDATE_REQUIRED);

        $this->assertSame(1, FileItem::query()->where('name', 'scan.pdf')->count());

        Mail::assertQueued(Postcard::class, function (Postcard $mail) {
            $names = collect([$mail->attachment, ...$mail->extraAttachments])->filter()->pluck('name');
            $listed = collect($mail->payload['files'] ?? [])->contains(
                fn ($row) => ($row[0] ?? null) === 'scan.pdf',
            );

            return $mail->hasTo('copy@outside.example')
                && $names->contains('scan.pdf')
                && $listed;
        });
    }
}
