<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipApplicationAssignment;
use App\Models\CipProvider;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\ApplicationScope;
use App\Support\Cip\Assignments;
use App\Support\Cip\Buckets;
use App\Support\Cip\CipAccess;
use App\Support\Cip\Phase;
use App\Support\Cip\Status;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Section 9 — the action-driven dashboards.
 *
 * Three things are being held to account here. Each role is offered exactly
 * the buckets the brief promises it and nobody else's; every count is measured
 * through the reader's own slice, so a chip can never report work they are not
 * allowed to see; and the filter a bucket hands back finds exactly the rows it
 * counted, because a number that opens onto a different set of rows is the
 * dashboard misleading the person acting on it.
 */
class CipBucketTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The module ships dark behind FEATURE_CIP, and nothing below exists
        // for anybody while it is off.
        config(['services.cip.enabled' => true]);
    }

    private function user(string $type, string $email): User
    {
        $user = User::create([
            'name' => ucfirst(strtok($email, '@')),
            'email' => $email,
            'password' => bcrypt('password12345'),
        ]);
        $user->forceFill([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'onboarding_completed_at' => now(), 'status' => 'approved',
            'account_type' => $type,
        ])->save();

        return $user;
    }

    /** A provider firm with one active contact who can sign in. */
    private function providerWithContact(string $code): array
    {
        $company = Company::create(['uid' => strtolower($code).'-firm', 'name' => $code.' Firm']);
        $contact = $this->user(Role::CLIENT, strtolower($code).'-contact@example.com');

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

    /**
     * An application seeded straight at a status, and optionally in an
     * officer's hands.
     *
     * The statuses are written rather than walked to. This phase is a counting
     * exercise: the edges that reach Background check belong to the phases that
     * build them and are tested there, and driving each fixture through eight
     * transitions would make this file fail whenever the lifecycle changed
     * shape rather than when a bucket did. One test below does use the product
     * path, because assignment is what fills an officer's queue.
     */
    private function application(
        CipProvider $provider,
        User $creator,
        string $status,
        ?User $officer = null,
        ?string $phase = null,
    ): CipApplication {
        $application = Applications::create($provider, $creator, $phase === Phase::ADD_ON
            ? ['phase' => Phase::ADD_ON]
            : []);

        $application->forceFill([
            'status' => $status,
            'phase' => $phase ?? (Status::laneOf($status) === Phase::POST_APPROVAL
                ? Phase::POST_APPROVAL
                : Phase::PRE_APPROVAL),
            'assigned_officer_id' => $officer?->id,
        ])->save();

        /*
         * The cache column alone is not an assignment any more: an officer's
         * queue counts only the files they hold, and holding is a live row.
         * A fixture that wrote only the cache would be seeding files its
         * officer's dashboard cannot count.
         */
        if ($officer !== null) {
            CipApplicationAssignment::create([
                'application_id' => $application->id,
                'user_id' => $officer->id,
                'role' => 'reviewing_officer',
                'status' => CipApplicationAssignment::STATUS_ACTIVE,
                'assigned_by' => $creator->id,
                'starts_at' => now(),
            ]);
        }

        return $application;
    }

    /** This reader's dashboard as bucket key => count. */
    private function counts(User $user): array
    {
        $buckets = $this->actingAs($user)
            ->getJson('/portal/cip/dashboard')
            ->assertOk()
            ->json('buckets');

        return array_column($buckets, 'count', 'key');
    }

    /** The same dashboard as bucket key => tone. */
    private function tones(User $user): array
    {
        $buckets = $this->actingAs($user)
            ->getJson('/portal/cip/dashboard')
            ->assertOk()
            ->json('buckets');

        return array_column($buckets, 'tone', 'key');
    }

    /** What this reader's dashboard says about which side of the firm they sit on. */
    private function staffFlag(User $user): mixed
    {
        return $this->actingAs($user)
            ->getJson('/portal/cip/dashboard')
            ->assertOk()
            ->json('staff');
    }

    /** Somebody the firm holds a client record for, and no more than that. */
    private function privateClient(string $email): User
    {
        $account = $this->user(Role::CLIENT, $email);

        Client::create([
            'uid' => strtok($email, '@'),
            'name' => $account->name,
            'user_id' => $account->id,
            'data' => [],
        ]);

        return $account;
    }

    public function test_the_administrator_dashboard_opens_on_pre_approval_buckets(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');

        $body = $this->actingAs($admin)->getJson('/portal/cip/dashboard')->assertOk()->json();

        $this->assertTrue($body['cip']);
        $this->assertSame(Buckets::ADMINISTRATOR, $body['dashboard']);
        $this->assertSame(Phase::PRE_APPROVAL, $body['phase']);
        $this->assertSame([
            'New Applications', 'Review Applications', 'Assessment Feedback', 'Updates Required',
            'Ready to Submit', 'Pending Review', 'Query Received', 'QR Submitted', 'Background Check', 'DD Query', 'Delayed',
            'Approved', 'Denied',
        ], array_column($body['buckets'], 'label'), 'Pre-approval is section 9 without the collapsed post-approval chip.');
        $this->assertSame('Pre-Approval Applications', $body['phases'][Phase::PRE_APPROVAL]['label']);
        $this->assertSame('Post-Approval Applications', $body['phases'][Phase::POST_APPROVAL]['label']);
        $this->assertSame([
            'Post-Approval', 'Apply for COR', 'Pending COR', 'COR Received', 'Apply for NIC',
            'Pending NIC', 'NIC Received', 'Apply for Passport', 'Pending Passport',
            'Passport Received', 'Passport Delivered', 'Updates Required', 'Approved', 'Denied',
        ], array_column($body['phases'][Phase::POST_APPROVAL]['buckets'], 'label'));
        $this->assertSame([
            'New Add-On Applications', 'Review Applications', 'Assessment Feedback',
            'Updates Required', 'Ready to Submit', 'Pending Review', 'Query Received', 'QR Submitted',
            'Background Check', 'Approved', 'Denied',
        ], array_column($body['phases'][Phase::ADD_ON]['buckets'], 'label'));
    }

    public function test_the_reviewing_officer_dashboard_is_four_personal_queues(): void
    {
        $officer = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');

        $body = $this->actingAs($officer)->getJson('/portal/cip/dashboard')->assertOk()->json();

        $this->assertSame(Buckets::REVIEWING_OFFICER, $body['dashboard']);
        $this->assertSame([
            'Assigned Reviews', 'Reviews Pending', 'Assessment Feedback Tasks',
            'Additional Information Requests',
        ], array_column($body['buckets'], 'label'));

        // Every one of them is the officer's own work. A CRO bucket counted
        // over the whole firm would be a report wearing a work queue's name.
        $this->assertSame(
            array_fill(0, 4, Buckets::SCOPE_MINE),
            array_column($body['buckets'], 'scope'),
        );
        $this->assertSame([
            'Assigned Reviews', 'Pending Reviews', 'Assessment Feedback Tasks',
            'Additional Information Requests',
        ], array_column($body['phases'][Phase::ADD_ON]['buckets'], 'label'));
    }

    public function test_a_compliance_officer_reads_the_same_four_queues(): void
    {
        $officer = $this->user(Role::COMPLIANCE_OFFICER, 'colin@example.com');

        $body = $this->actingAs($officer)->getJson('/portal/cip/dashboard')->assertOk()->json();

        $this->assertSame(Buckets::REVIEWING_OFFICER, $body['dashboard']);
        $this->assertSame([
            'Assigned Reviews', 'Reviews Pending', 'Assessment Feedback Tasks',
            'Additional Information Requests',
        ], array_column($body['buckets'], 'label'));
        $this->assertSame(
            array_fill(0, 4, Buckets::SCOPE_MINE),
            array_column($body['buckets'], 'scope'),
        );
    }

    public function test_the_service_provider_dashboard_is_the_applicant_facing_eight(): void
    {
        [, $contact] = $this->providerWithContact('GAL');

        $body = $this->actingAs($contact)->getJson('/portal/cip/dashboard')->assertOk()->json();

        $this->assertSame(Buckets::SERVICE_PROVIDER, $body['dashboard']);
        $this->assertSame([
            'Updates Required', 'Ready to Submit', 'Pending Review', 'Query Received', 'QR Submitted', 'DD Query', 'Delayed',
            'Approved', 'Denied',
        ], array_column($body['buckets'], 'label'));

        // A provider firm has no queue of its own — what it sees is its whole
        // book, which ApplicationScope has already narrowed to its own files.
        $this->assertSame(
            array_fill(0, 9, Buckets::SCOPE_ALL),
            array_column($body['buckets'], 'scope'),
        );
        $this->assertSame([
            'Post-Approval', 'Apply for COR', 'Pending COR', 'COR Received', 'Apply for NIC',
            'Pending NIC', 'NIC Received', 'Apply for Passport', 'Pending Passport',
            'Passport Received', 'Passport Delivered', 'Updates Required', 'Approved', 'Denied',
        ], array_column($body['phases']['post_approval']['buckets'], 'label'));
        $this->assertSame([
            'Draft Add-Ons', 'New Add-On Applications', 'Review Applications',
            'Assessment Feedback', 'Updates Required', 'Ready to Submit',
            'Pending Review', 'Query Received', 'QR Submitted', 'Background Check', 'Approved', 'Denied',
        ], array_column($body['phases'][Phase::ADD_ON]['buckets'], 'label'));
    }

    /**
     * The figure the home card leads on: how many applications the buckets
     * cover between them, counted over the statuses rather than by adding the
     * rows up.
     *
     * The administrator's twelve are twelve separate statuses, so on that set the
     * two answers agree and the test proves little on its own — it is here as
     * the control for the one below, where they must not agree.
     */
    /**
     * Which buckets are parts of a whole, and which one is the whole.
     *
     * Anything drawing the set as a chart needs this and cannot safely work it
     * out from the counts: on a quiet day Assigned Reviews and Reviews Pending
     * hold the same number, and a renderer guessing from that would pick a
     * different bucket to drop each morning.
     */
    public function test_only_the_officers_roll_up_bucket_is_marked_as_one(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [, $contact] = $this->providerWithContact('GAL');

        $rolled = function (User $reader): array {
            $buckets = $this->actingAs($reader)->getJson('/portal/cip/dashboard')->assertOk()->json('buckets');

            return array_keys(array_filter(array_column($buckets, 'aggregate', 'key')));
        };

        // Assigned Reviews contains the three queues under it; nothing else in
        // any set contains anything else.
        $this->assertSame(['assigned_reviews'], $rolled($rita));
        $this->assertSame([], $rolled($admin));
        $this->assertSame([], $rolled($contact));
    }

    /**
     * The parts add up to the whole, which is what lets a chart drawn from the
     * parts state the total underneath it without measuring anything twice.
     */
    public function test_the_buckets_that_are_not_roll_ups_add_up_to_the_total(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [$galaxy] = $this->providerWithContact('GAL');

        $this->application($galaxy, $admin, Status::REVIEW_APPLICATION, $rita);
        $this->application($galaxy, $admin, Status::UPDATE_REQUIRED, $rita);
        $this->application($galaxy, $admin, Status::NEW);

        foreach ([$admin, $rita] as $reader) {
            $body = $this->actingAs($reader)->getJson('/portal/cip/dashboard')->assertOk()->json();
            $parts = array_filter($body['buckets'], fn (array $b) => ! $b['aggregate']);

            $this->assertSame(
                $body['total'],
                array_sum(array_column($parts, 'count')),
                $reader->email.'’s parts add up to their total',
            );
        }
    }

    /** Every bucket carries a short name, and it is short. */
    public function test_every_bucket_carries_a_short_name(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [, $contact] = $this->providerWithContact('GAL');

        foreach ([$admin, $rita, $contact] as $reader) {
            foreach ([Phase::PRE_APPROVAL, Phase::POST_APPROVAL, Phase::ADD_ON] as $phase) {
                $buckets = $this->actingAs($reader)
                    ->getJson('/portal/cip/dashboard')
                    ->assertOk()
                    ->json('phases.'.$phase.'.buckets');

                foreach ($buckets as $bucket) {
                    $this->assertNotSame('', trim($bucket['short'] ?? ''), $bucket['key'].' is named short');
                    $this->assertLessThanOrEqual(
                        12,
                        mb_strlen($bucket['short']),
                        $bucket['key'].' fits a legend column',
                    );
                }

                $shorts = array_column($buckets, 'short');
                $this->assertSame($shorts, array_unique($shorts), $reader->email.' '.$phase.' shorts must tell the queues apart');
            }
        }
    }

    public function test_the_total_counts_the_applications_the_dashboard_covers(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        [$galaxy] = $this->providerWithContact('GAL');

        $this->application($galaxy, $admin, Status::NEW);
        $this->application($galaxy, $admin, Status::NEW);
        $this->application($galaxy, $admin, Status::READY_TO_SUBMIT);
        $this->application($galaxy, $admin, Status::GRANTED);

        $body = $this->actingAs($admin)->getJson('/portal/cip/dashboard')->assertOk()->json();

        $this->assertSame(4, $body['total']);
        $this->assertSame(4, array_sum(array_column($body['buckets'], 'count')));
    }

    /**
     * The trap the total exists to avoid.
     *
     * Assigned Reviews is deliberately the sum of the three queues under it —
     * a total beside its parts is what tells an officer whether the day is
     * heavy before they read which kind of heavy it is — so adding the rows up
     * reports every file on that desk twice, and nothing on the card would
     * show that it had. Two files, four rows summing to four, one honest total.
     */
    public function test_an_officers_total_does_not_count_their_desk_twice(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [$galaxy] = $this->providerWithContact('GAL');

        $this->application($galaxy, $admin, Status::REVIEW_APPLICATION, $rita);
        $this->application($galaxy, $admin, Status::UPDATE_REQUIRED, $rita);

        $body = $this->actingAs($rita)->getJson('/portal/cip/dashboard')->assertOk()->json();

        $this->assertSame(2, $body['total'], 'two files on the desk, counted once each');
        $this->assertSame(
            4,
            array_sum(array_column($body['buckets'], 'count')),
            'and the rows still add up to four, which is why the total is not their sum',
        );
    }

    /** Nothing filed anywhere is a zero, not a missing key. */
    public function test_an_empty_dashboard_totals_zero(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');

        $this->assertSame(
            0,
            $this->actingAs($admin)->getJson('/portal/cip/dashboard')->assertOk()->json('total'),
        );
    }

    public function test_a_compliance_officer_queue_counts_the_files_they_hold(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $colin = $this->user(Role::COMPLIANCE_OFFICER, 'colin@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [$galaxy] = $this->providerWithContact('GAL');

        $theirs = $this->application($galaxy, $admin, Status::REVIEW_APPLICATION);
        Assignments::assign($theirs, $colin, $admin, CipAccess::COMPLIANCE_OFFICER);
        $this->application($galaxy, $admin, Status::REVIEW_APPLICATION, $rita);

        $hers = $this->counts($colin);

        $this->assertSame(1, $hers['assigned_reviews']);
        $this->assertSame(1, $hers['reviews_pending']);
        $this->assertSame(0, $hers['assessment_feedback_tasks']);
    }

    public function test_the_three_working_roles_are_staff(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $colin = $this->user(Role::COMPLIANCE_OFFICER, 'colin@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');

        // The home screen's CIP card is offered on this flag alone, so all
        // three have to answer it — the two officer types are the ones a
        // capability check would be tempted to sort into "not administrator"
        // and drop, and they are exactly who opens that card each morning.
        foreach ([$admin, $colin, $rita] as $reader) {
            $body = $this->actingAs($reader)->getJson('/portal/cip/dashboard')->assertOk()->json();
            $this->assertTrue($body['staff'], $reader->email.' works here.');
            $this->assertTrue($body['card'], $reader->email.' is offered the CIP card.');
        }
    }

    public function test_neither_external_reader_is_staff(): void
    {
        [, $contact] = $this->providerWithContact('GAL');
        $applicant = $this->privateClient('asem@example.com');

        /*
         * The bug this flag exists for.
         *
         * Both of these reach the module — they are promised their own
         * applications — and Buckets::setFor hands both of them the same
         * SERVICE_PROVIDER eight, so the dashboard name says nothing about which
         * side of the firm a reader is on. A home screen that inferred it from
         * the set would have drawn the firm's CIP card for every external
         * account in the portal.
         */
        foreach ([$contact, $applicant] as $reader) {
            $body = $this->actingAs($reader)->getJson('/portal/cip/dashboard')->assertOk()->json();

            $this->assertTrue($body['cip'], $reader->email.' still reaches the module.');
            $this->assertSame(Buckets::SERVICE_PROVIDER, $body['dashboard']);
            $this->assertFalse($body['staff'], $reader->email.' does not work here.');
        }

        $this->assertTrue(
            $this->actingAs($contact)->getJson('/portal/cip/dashboard')->json('card'),
            'the Service Provider contact opens their day on the CIP card',
        );
        $this->assertFalse(
            $this->actingAs($applicant)->getJson('/portal/cip/dashboard')->json('card'),
            'a private client is not offered a summary of a book',
        );
    }

    public function test_every_bucket_carries_a_tone_the_design_system_can_draw(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [, $contact] = $this->providerWithContact('GAL');

        /*
         * Every word Status::tone() may answer, including the CIP-only colours
         * that let eleven queues sit next to each other without sharing a dot.
         *
         * They are rendered as `.tma-portal-status--<tone>`, so a bucket that
         * answered with a word outside this list would not be drawn in some
         * other colour — it would be drawn in none, and the dot beside a count
         * would silently disappear on whichever dashboard grew the new word.
         */
        $vocabulary = [
            'success', 'danger', 'pending', 'action', 'neutral',
            'sky', 'indigo', 'violet', 'amber', 'teal', 'orange', 'rose', 'cyan', 'azure', 'copper', 'emerald',
            'slate', 'lime', 'navy', 'gold', 'plum', 'mint', 'forest', 'iris', 'ink', 'stone',
            // The appeal lane.
            'clay', 'sand', 'moss',
            // QR Submitted, between the query and the next review.
            'berry',
            // The post-approval lane's own outcomes.
            'laurel', 'garnet',
        ];

        foreach ([$admin, $rita, $contact] as $reader) {
            $body = $this->actingAs($reader)->getJson('/portal/cip/dashboard')->assertOk()->json();

            foreach ([Phase::PRE_APPROVAL, Phase::POST_APPROVAL, Phase::ADD_ON] as $phase) {
                foreach (array_column($body['phases'][$phase]['buckets'], 'tone', 'key') as $key => $tone) {
                    $this->assertContains($tone, $vocabulary, $key.' ('.$phase.') must wear a tone the portal styles.');
                }
            }
        }

        $listed = array_map(fn (string $status) => Status::tone($status), Status::listed());
        $this->assertCount(
            count($listed),
            array_unique($listed),
            'each listed status must have its own colour',
        );
    }

    public function test_a_bucket_wears_the_tone_of_the_status_it_is_named_for(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');

        $tones = $this->tones($admin);

        // Pinned to the colour, not to the call that produced it: asking
        // Status::tone() what Status::tone() answered would pass however the
        // mapping was rewritten, and these are the four the whole vocabulary
        // hangs off — work to pick up, a wait, and the two decisions.
        $this->assertSame('sky', $tones['new']);
        $this->assertSame('orange', $tones['pending_review']);
        $this->assertSame('rose', $tones['non_compliant']);
        $this->assertSame('success', $tones['approved']);
        $this->assertSame('danger', $tones['denied']);

        // And it is the status's own tone, not a second table kept beside it.
        // Approved counts GRANTED under section 9's word for it, so the bucket and
        // every chip inside it are coloured by the one mapping.
        $this->assertSame(Status::tone(Status::GRANTED), $tones['approved']);
        $this->assertSame(Status::tone(Status::NON_COMPLIANT), $tones['non_compliant']);

        // The one bucket covering several statuses takes the first, which is
        // the state its name describes and the one work arrives in.
        $this->assertSame(
            Status::tone(Status::REVIEW_APPLICATION),
            $this->tones($rita)['assigned_reviews'],
        );
    }

    public function test_a_reader_the_module_is_not_for_gets_an_empty_payload_not_a_refusal(): void
    {
        /*
         * A Client with no application: someone the portal lets in and the
         * module has nothing for.
         *
         * Not an Employee, which is what this reached for first — that type is
         * held at /auth/role-pending by EnsureAccountApproved and cannot reach
         * any portal route at all, so it proves the redirect rather than this
         * endpoint's manners.
         */
        $outsider = $this->user(Role::CLIENT, 'eve@example.com');

        /*
         * Exact, and that is load-bearing now the served payload also carries
         * `staff`. A reader with no dashboard is answered the one question
         * they asked; going on to describe who they are would be the module
         * telling the browser about somebody it just said it has nothing for.
         */
        $this->actingAs($outsider)
            ->getJson('/portal/cip/dashboard')
            ->assertOk()
            ->assertExactJson(['cip' => false, 'buckets' => []]);
    }

    public function test_the_dark_module_offers_nobody_a_dashboard(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');

        config(['services.cip.enabled' => false]);

        $this->actingAs($admin)
            ->getJson('/portal/cip/dashboard')
            ->assertOk()
            ->assertExactJson(['cip' => false, 'buckets' => []]);
    }

    public function test_counts_are_measured_through_the_readers_own_slice(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        [$galaxy, $galaxyContact] = $this->providerWithContact('GAL');
        [$bluemina] = $this->providerWithContact('BLU');

        $this->application($galaxy, $admin, Status::PENDING_REVIEW);
        // The other firm's file. Counting it would tell the Galaxy contact how
        // much work exists at a competitor, which is a leak even with no name
        // attached to the number.
        $this->application($bluemina, $admin, Status::PENDING_REVIEW);

        $this->assertSame(1, $this->counts($galaxyContact)['pending_review']);
        $this->assertSame(2, $this->counts($admin)['pending_review']);
    }

    public function test_an_officers_queue_counts_only_the_files_they_hold(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        $omar = $this->user(Role::REVIEWING_OFFICER, 'omar@example.com');
        [$galaxy] = $this->providerWithContact('GAL');

        $this->application($galaxy, $admin, Status::REVIEW_APPLICATION, $rita);
        $this->application($galaxy, $admin, Status::ASSESSMENT_FEEDBACK, $rita);
        $this->application($galaxy, $admin, Status::REVIEW_APPLICATION, $omar);
        // Held by nobody, and therefore in nobody's queue.
        $this->application($galaxy, $admin, Status::REVIEW_APPLICATION);

        $hers = $this->counts($rita);

        $this->assertSame(2, $hers['assigned_reviews']);
        $this->assertSame(1, $hers['reviews_pending']);
        $this->assertSame(1, $hers['assessment_feedback_tasks']);
        $this->assertSame(0, $hers['information_requests']);

        $this->assertSame(1, $this->counts($omar)['assigned_reviews']);

        // The same four applications, counted as a report rather than a queue.
        $this->assertSame(3, $this->counts($admin)['review_application']);
    }

    public function test_assigning_a_file_puts_it_in_that_officers_queue(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [$galaxy] = $this->providerWithContact('GAL');

        $application = Applications::create($galaxy, $admin);

        $this->assertSame(0, $this->counts($rita)['assigned_reviews']);

        Assignments::assign($application, $rita, $admin);

        // Section 10: the assignment both hands the file over and starts the review,
        // so one product action fills two of her buckets at once.
        $hers = $this->counts($rita);
        $this->assertSame(1, $hers['assigned_reviews']);
        $this->assertSame(1, $hers['reviews_pending']);
    }

    public function test_every_bucket_filter_finds_exactly_the_rows_its_count_promised(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [$galaxy, $contact] = $this->providerWithContact('GAL');
        [$bluemina] = $this->providerWithContact('BLU');

        $mine = $this->application($galaxy, $admin, Status::REVIEW_APPLICATION, $rita);
        $this->application($galaxy, $admin, Status::UPDATE_REQUIRED, $rita);
        $this->application($galaxy, $admin, Status::PENDING_REVIEW);
        $this->application($galaxy, $admin, Status::GRANTED);
        $this->application($bluemina, $admin, Status::DELAYED);
        $this->application($bluemina, $admin, Status::DENIED);

        foreach ([$admin, $rita, $contact] as $reader) {
            $dashboard = $this->actingAs($reader)->getJson('/portal/cip/dashboard')->assertOk();

            foreach ([Phase::PRE_APPROVAL, Phase::POST_APPROVAL] as $phase) {
                foreach ($dashboard->json('phases.'.$phase.'.buckets') as $bucket) {
                    $definition = Buckets::find(
                        $reader,
                        $bucket['filter']['bucket'],
                        $bucket['filter']['phase'] ?? null,
                    );

                    $this->assertSame(
                        $bucket['count'],
                        Buckets::apply(ApplicationScope::query($reader), $definition, $reader)->count(),
                        $bucket['label'].' ('.$phase.') must find the rows it counted.',
                    );
                }
            }
        }

        // Not merely the same number: the same application. A personal queue
        // that counted one file and opened another would be the worst version
        // of this bug, because both halves would look right.
        $this->assertSame(
            [$mine->id],
            Buckets::apply(
                ApplicationScope::query($rita),
                Buckets::find($rita, 'reviews_pending'),
                $rita,
            )->pluck('id')->all(),
        );
    }

    public function test_a_bucket_from_somebody_elses_dashboard_is_not_theirs_to_filter_by(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $employee = $this->user(Role::EMPLOYEE, 'eve@example.com');
        [, $contact] = $this->providerWithContact('GAL');

        $this->assertNotNull(Buckets::find($admin, 'background_check'));
        $this->assertNotNull(Buckets::find($admin, 'non_compliant'));
        $this->assertNotNull(Buckets::find($admin, 'dd_query'));
        $this->assertNotNull(Buckets::find($contact, 'non_compliant'));
        $this->assertNotNull(Buckets::find($contact, 'dd_query'));
        // An administrator holds no queue of their own, nor does a provider
        // firm, and a plain employee has no dashboard at all.
        $this->assertNull(Buckets::find($admin, 'assigned_reviews'));
        $this->assertNull(Buckets::find($contact, 'reviews_pending'));
        $this->assertNull(Buckets::find($employee, 'new'));

        // Every status is on the listing's Status menu for everybody, so a
        // status off this reader's dashboard is still theirs to filter by.
        $this->assertNotNull(Buckets::find($contact, 'background_check'));
        $this->assertNotNull(Buckets::find($contact, 'new'));

        $colin = $this->user(Role::COMPLIANCE_OFFICER, 'colin@example.com');
        $this->assertNotNull(Buckets::find($colin, 'assigned_reviews'));
        $this->assertNotNull(Buckets::find($colin, 'background_check'));
        $this->assertNotNull(Buckets::find($admin, 'apply_for_cor'));
        $this->assertNotNull(Buckets::find($contact, 'apply_for_cor'));
        $this->assertNotNull(Buckets::find($colin, 'apply_for_cor'));
        $this->assertNull(Buckets::find($colin, 'no_such_bucket'));
    }

    public function test_the_status_menu_offers_every_status_to_everybody_in_one_order(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        $colin = $this->user(Role::COMPLIANCE_OFFICER, 'colin@example.com');
        [$galaxy, $contact] = $this->providerWithContact('GAL');
        [$other] = $this->providerWithContact('OTH');

        $this->application($galaxy, $admin, Status::BACKGROUND_CHECK);
        $this->application($other, $admin, Status::BACKGROUND_CHECK);

        $menus = [];
        foreach (['admin' => $admin, 'rita' => $rita, 'colin' => $colin, 'contact' => $contact] as $who => $reader) {
            $menus[$who] = $this->actingAs($reader)->getJson('/portal/cip/dashboard')->assertOk()->json('filters');
        }

        $keys = fn (array $menu, string $phase) => array_column($menu[$phase], 'key');

        foreach ([Phase::PRE_APPROVAL, Phase::POST_APPROVAL, Phase::ADD_ON] as $phase) {
            foreach (['rita', 'colin', 'contact'] as $who) {
                $this->assertSame($keys($menus['admin'], $phase), $keys($menus[$who], $phase), "{$who}'s {$phase} menu");
            }
        }

        // The administrator's own order, Draft Add-Ons first on that lane.
        $this->assertSame(
            ['new', 'review_application', 'assessment_feedback', 'update_required',
                'ready_to_submit', 'pending_review', 'non_compliant', 'qr_submitted', 'background_check',
                'dd_query', 'delayed', 'approved', 'denied'],
            $keys($menus['admin'], Phase::PRE_APPROVAL),
        );
        $this->assertSame('draft', $keys($menus['admin'], Phase::ADD_ON)[0]);

        // The same list, counted over each reader's own slice.
        $count = fn (array $menu) => collect($menu[Phase::PRE_APPROVAL])->firstWhere('key', 'background_check')['count'];
        $this->assertSame(2, $count($menus['admin']));
        $this->assertSame(2, $count($menus['rita']));
        $this->assertSame(1, $count($menus['contact']));

        // And each count opens onto the rows it counted.
        $this->assertSame(1, $this->actingAs($contact)
            ->getJson('/portal/cip/applications?phase='.Phase::PRE_APPROVAL.'&bucket=background_check')
            ->assertOk()->json('total'));
        $this->assertSame(2, $this->actingAs($rita)
            ->getJson('/portal/cip/applications?phase='.Phase::PRE_APPROVAL.'&bucket=background_check')
            ->assertOk()->json('total'));

        // The dashboards themselves are untouched: an officer's card is still
        // their four queues.
        $this->assertSame(
            ['assigned_reviews', 'reviews_pending', 'assessment_feedback_tasks', 'information_requests'],
            array_column($this->actingAs($rita)->getJson('/portal/cip/dashboard')->json('buckets'), 'key'),
        );
    }

    public function test_approved_is_the_granted_bucket(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        [$galaxy] = $this->providerWithContact('GAL');

        $this->application($galaxy, $admin, Status::GRANTED);

        $buckets = $this->actingAs($admin)->getJson('/portal/cip/dashboard')->assertOk()->json('buckets');
        $approved = collect($buckets)->firstWhere('key', 'approved');

        // Client question 1: the dashboard's word and the engine's word for
        // one set of applications. The label is the brief's, the query is the
        // lifecycle's, and confirming the wording changes only the label.
        $this->assertSame('Approved', $approved['label']);
        $this->assertSame([Status::GRANTED], $approved['statuses']);
        $this->assertSame(1, $approved['count']);
    }

    public function test_non_compliant_is_counted_on_the_admin_and_provider_dashboards(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        [$galaxy, $contact] = $this->providerWithContact('GAL');

        $this->application($galaxy, $admin, Status::NON_COMPLIANT);

        $adminBody = $this->actingAs($admin)->getJson('/portal/cip/dashboard')->assertOk()->json();
        $bucket = collect($adminBody['buckets'])->firstWhere('key', 'non_compliant');

        $this->assertSame('Query Received', $bucket['label']);
        $this->assertSame('Query', $bucket['short']);
        $this->assertSame([Status::NON_COMPLIANT], $bucket['statuses']);
        $this->assertSame(1, $bucket['count']);
        $this->assertSame(1, $adminBody['total'], 'a non-compliant file is work, not a leftover the total drops');

        $this->assertSame(1, $this->counts($contact)['non_compliant']);
    }

    public function test_dd_query_is_counted_on_the_admin_and_provider_dashboards(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        [$galaxy, $contact] = $this->providerWithContact('GAL');

        $this->application($galaxy, $admin, Status::DD_QUERY);

        $adminBody = $this->actingAs($admin)->getJson('/portal/cip/dashboard')->assertOk()->json();
        $bucket = collect($adminBody['buckets'])->firstWhere('key', 'dd_query');

        $this->assertSame('DD Query', $bucket['label']);
        $this->assertSame('DD Query', $bucket['short']);
        $this->assertSame([Status::DD_QUERY], $bucket['statuses']);
        $this->assertSame(1, $bucket['count']);
        $this->assertSame(1, $adminBody['total'], 'a DD Query file is work, not a leftover the total drops');

        $this->assertSame(1, $this->counts($contact)['dd_query']);
    }

    public function test_a_draft_is_in_nobody_s_bucket(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        [$galaxy, $contact] = $this->providerWithContact('GAL');

        // Applications are born at DRAFT, so this is what an unfinished form
        // looks like — visible to the side writing it, work for nobody.
        $this->application($galaxy, $admin, Status::DRAFT);

        $this->assertSame(0, array_sum($this->counts($admin)));
        $this->assertSame(0, array_sum($this->counts($contact)));
    }

    public function test_the_add_on_card_names_the_queues_that_lane_uses(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [$galaxy, $contact] = $this->providerWithContact('GAL');

        $this->application($galaxy, $admin, Status::NEW, phase: Phase::ADD_ON);
        $this->application($galaxy, $admin, Status::DRAFT, phase: Phase::ADD_ON);
        $this->application($galaxy, $admin, Status::REVIEW_APPLICATION, $rita, Phase::ADD_ON);
        $this->application($galaxy, $admin, Status::NEW);

        $adminAddOn = $this->actingAs($admin)->getJson('/portal/cip/dashboard')->assertOk()->json('phases.'.Phase::ADD_ON);
        $this->assertSame(1, collect($adminAddOn['buckets'])->firstWhere('key', 'new')['count']);
        $this->assertSame('New Add-On Applications', collect($adminAddOn['buckets'])->firstWhere('key', 'new')['label']);
        $this->assertNull(collect($adminAddOn['buckets'])->firstWhere('key', 'draft'));
        $this->assertSame(2, $adminAddOn['total'], 'New and Review; a draft Add-On is not on the administrator card');
        $this->assertSame(1, $this->counts($admin)['new'], 'a pre-approval New file stays on the pre-approval card');

        $officerAddOn = $this->actingAs($rita)->getJson('/portal/cip/dashboard')->assertOk()->json('phases.'.Phase::ADD_ON);
        $this->assertSame('Pending Reviews', collect($officerAddOn['buckets'])->firstWhere('key', 'reviews_pending')['label']);
        $this->assertSame(1, collect($officerAddOn['buckets'])->firstWhere('key', 'assigned_reviews')['count']);
        $this->assertSame(0, $this->counts($rita)['assigned_reviews'] ?? 0);

        $providerAddOn = $this->actingAs($contact)->getJson('/portal/cip/dashboard')->assertOk()->json('phases.'.Phase::ADD_ON);
        $this->assertSame(1, collect($providerAddOn['buckets'])->firstWhere('key', 'draft')['count']);
        $this->assertSame('Draft Add-Ons', collect($providerAddOn['buckets'])->firstWhere('key', 'draft')['label']);
        $this->assertSame(1, collect($providerAddOn['buckets'])->firstWhere('key', 'new')['count']);
        $this->assertSame(1, collect($providerAddOn['buckets'])->firstWhere('key', 'review_application')['count']);
        $this->assertSame(3, $providerAddOn['total'], 'Draft, New and Review all land on the provider Add-On card');
        // Not on the administrator's card, but on everybody's Status menu.
        $this->assertNotNull(Buckets::find($admin, 'draft', Phase::ADD_ON));
        $this->assertNotNull(Buckets::find($contact, 'draft', Phase::ADD_ON));
        $this->assertNotNull(Buckets::find($contact, 'new', Phase::ADD_ON));

        $listed = $this->actingAs($contact)
            ->getJson('/portal/cip/applications?phase='.Phase::ADD_ON.'&bucket=draft')
            ->assertOk()
            ->json();
        $this->assertSame(1, $listed['total']);
    }

    public function test_the_whole_set_is_one_count_not_one_per_bucket(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        [$galaxy] = $this->providerWithContact('GAL');

        foreach ([Status::NEW, Status::PENDING_REVIEW, Status::GRANTED] as $status) {
            $this->application($galaxy, $admin, $status);
        }

        DB::enableQueryLog();
        $buckets = Buckets::for($admin);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(13, $buckets);
        $this->assertCount(1, $queries, 'Both lanes are one grouped count, not one question per bucket.');
    }

    public function test_pre_and_post_approval_counts_are_separate_lanes(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        [$galaxy] = $this->providerWithContact('GAL');

        $this->application($galaxy, $admin, Status::NEW);
        $this->application($galaxy, $admin, Status::UPDATE_REQUIRED);
        $this->application($galaxy, $admin, Status::GRANTED);

        $post = $this->application($galaxy, $admin, Status::APPLY_FOR_COR);
        $post->forceFill([
            'status' => Status::APPLY_FOR_COR,
            'phase' => Phase::POST_APPROVAL,
        ])->save();

        $shared = $this->application($galaxy, $admin, Status::UPDATE_REQUIRED);
        $shared->forceFill([
            'status' => Status::UPDATE_REQUIRED,
            'phase' => Phase::POST_APPROVAL,
        ])->save();

        $body = $this->actingAs($admin)->getJson('/portal/cip/dashboard')->assertOk()->json();
        $pre = array_column($body['phases'][Phase::PRE_APPROVAL]['buckets'], 'count', 'key');
        $postCounts = array_column($body['phases'][Phase::POST_APPROVAL]['buckets'], 'count', 'key');

        $this->assertSame(1, $pre['new']);
        $this->assertSame(1, $pre['update_required']);
        $this->assertSame(1, $pre['approved']);
        $this->assertSame(3, $body['phases'][Phase::PRE_APPROVAL]['total']);

        $this->assertSame(1, $postCounts['apply_for_cor']);
        $this->assertSame(1, $postCounts['update_required']);
        $this->assertSame(0, $postCounts['post_approval']);
        $this->assertSame(2, $body['phases'][Phase::POST_APPROVAL]['total']);
        $this->assertArrayNotHasKey('new', $postCounts);
        $this->assertArrayNotHasKey('apply_for_cor', $pre);
    }
}
