<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\Client;
use App\Models\ClientAssignment;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use App\Support\Cip\Applications;
use App\Support\Cip\Phase;
use App\Support\Cip\Status;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Section 8 — the main application table.
 *
 * Nine columns, one row per application, and a family size the portal works
 * out rather than one somebody types.
 */
class CipApplicationTableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cip.enabled' => true]);
    }

    private function staff(string $email = 'ada@example.com'): User
    {
        $u = User::create(['name' => 'Ada Admin', 'email' => $email, 'password' => bcrypt('password12345')]);
        $u->forceFill([
            'email_verified_at' => now(), 'profile_completed_at' => now(),
            'onboarding_completed_at' => now(), 'status' => 'approved',
            'account_type' => 'Administrator',
        ])->save();

        return $u;
    }

    private function provider(User $owner): CipProvider
    {
        $company = Company::create(['uid' => 'galaxy', 'name' => 'Galaxy', 'created_by' => $owner->id]);

        return CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL', 'company_id' => $company->id]);
    }

    /** An application with a family of `1 + sponsor + dependents`. */
    private function application(User $staff, CipProvider $provider, int $dependents, bool $sponsor): CipApplication
    {
        $application = Applications::create($provider, $staff, [
            'investment_type' => 'real_estate',
            'sponsored' => $sponsor,
        ]);

        $client = Client::create([
            'uid' => 'chen-wei-'.strtolower($application->internal_number),
            'name' => 'CHEN WEI', 'email' => 'chen@example.com',
            'created_by' => $staff->id, 'data' => [],
        ]);
        $application->forceFill(['client_id' => $client->id])->save();

        $person = fn (string $role, string $first, ?int $ordinal = null) => CipPerson::create([
            'application_id' => $application->id, 'role' => $role,
            'first_name' => $first, 'last_name' => 'Wei',
            'dependent_ordinal' => $ordinal,
        ]);

        $person(CipPerson::ROLE_MAIN_APPLICANT, 'Chen');
        if ($sponsor) {
            $person(CipPerson::ROLE_SPONSOR, 'Li');
        }
        for ($i = 1; $i <= $dependents; $i++) {
            $person(CipPerson::ROLE_DEPENDENT, 'Kid'.$i, $i);
        }

        return $application->refresh();
    }

    public function test_the_table_carries_every_column_section_8_asks_for(): void
    {
        $staff = $this->staff();
        $this->application($staff, $this->provider($staff), 4, true);

        $row = $this->actingAs($staff)
            ->getJson('/portal/cip/applications')
            ->assertOk()
            ->json('applications.0');

        foreach ([
            'number', 'applicantName', 'provider', 'contactPerson', 'contactEmail',
            'investmentType', 'familyLabel', 'statusLabel', 'assignedTo',
        ] as $column) {
            $this->assertArrayHasKey($column, $row, $column.' is one of section 8’s columns.');
        }

        $this->assertSame('CHEN WEI', $row['applicantName']);
        $this->assertSame('Galaxy', $row['provider']);
        $this->assertSame('chen@example.com', $row['contactEmail']);
        $this->assertSame('New Applications', $row['statusLabel']);
        $this->assertSame(
            [[
                'value' => Status::REVIEW_APPLICATION,
                'label' => 'Review Applications',
                'tone' => 'indigo',
            ], [
                'value' => Status::WITHDRAWN,
                'label' => 'Withdrawn',
                'tone' => 'neutral',
            ]],
            $row['availableTransitions'],
            'the row menu’s Change status list is the edges this reader may drive',
        );
    }

    public function test_mixed_case_names_are_listed_in_capitals(): void
    {
        $staff = $this->staff();
        $application = $this->application($staff, $this->provider($staff), 0, false);
        $person = $application->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);

        DB::table('cip_people')->where('id', $person->id)->update([
            'first_name' => 'Cindy',
            'last_name' => 'Applicant',
        ]);

        $row = $this->actingAs($staff)
            ->getJson('/portal/cip/applications')
            ->assertOk()
            ->json('applications.0');

        $this->assertSame('CINDY APPLICANT', $row['applicantName']);
    }

    public function test_a_client_name_used_as_the_applicant_is_listed_in_capitals(): void
    {
        $staff = $this->staff();
        $application = Applications::create($this->provider($staff), $staff, [
            'investment_type' => 'real_estate',
            'sponsored' => false,
        ]);
        $client = Client::create([
            'uid' => 'larry-kidd',
            'name' => 'Larry Kidd',
            'email' => 'larry@example.com',
            'created_by' => $staff->id,
            'data' => [],
        ]);
        $application->forceFill(['client_id' => $client->id])->save();

        $row = $this->actingAs($staff)
            ->getJson('/portal/cip/applications')
            ->assertOk()
            ->json('applications.0');

        $this->assertSame('LARRY KIDD', $row['applicantName']);
        $this->assertSame('LARRY KIDD', $row['contactPerson']);
    }

    public function test_the_assigned_column_names_the_staff_on_the_client(): void
    {
        $staff = $this->staff();
        $application = $this->application($staff, $this->provider($staff), 1, false);

        $officer = User::create(['name' => 'Omar Reviewer', 'email' => 'omar@example.com', 'password' => bcrypt('password12345')]);
        $officer->forceFill(['status' => 'approved', 'account_type' => 'Employee', 'job_title' => 'Attorney'])->save();

        ClientAssignment::create([
            'client_id' => $application->client_id, 'user_id' => $officer->id,
            'assigned_by' => $staff->id, 'role' => 'case_officer',
            'permission_level' => 'editor', 'status' => ClientAssignment::STATUS_ACTIVE,
        ]);

        $row = $this->actingAs($staff)->getJson('/portal/cip/applications')->assertOk()->json('applications.0');

        /*
         * The client's list IS this column.
         *
         * The profile's Assigned tab and this cell are one record, so somebody
         * put on from either place shows in both. They used to be separate
         * tables, which meant staff added in the tab were invisible here and
         * assigning from here was invisible there.
         */
        $this->assertCount(1, $row['assignedTo']);
        $this->assertSame('Omar Reviewer', $row['assignedTo'][0]['name']);
        $this->assertSame(['Attorney'], $row['assignedTo'][0]['roles']);
    }

    public function test_an_assignment_that_has_ended_is_not_shown_as_assigned(): void
    {
        $staff = $this->staff();
        $application = $this->application($staff, $this->provider($staff), 1, false);

        $gone = User::create(['name' => 'Left Already', 'email' => 'gone@example.com', 'password' => bcrypt('password12345')]);
        $gone->forceFill(['status' => 'approved', 'account_type' => 'Employee'])->save();

        ClientAssignment::create([
            'client_id' => $application->client_id, 'user_id' => $gone->id,
            'assigned_by' => $staff->id, 'role' => 'case_officer',
            'permission_level' => 'editor', 'status' => ClientAssignment::STATUS_ACTIVE,
            'ends_at' => now()->subDay(),
        ]);

        $row = $this->actingAs($staff)->getJson('/portal/cip/applications')->assertOk()->json('applications.0');

        $this->assertSame([], $row['assignedTo'], 'Somebody who has stopped is not assigned.');
    }

    public function test_family_size_is_counted_not_typed(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);

        // Section 8's own worked example: 1 main + 1 sponsor + 4 dependents = F6.
        $this->application($staff, $provider, 4, true);

        $row = $this->actingAs($staff)->getJson('/portal/cip/applications')->assertOk()->json('applications.0');

        $this->assertSame(6, $row['familySize']);
        $this->assertSame('F6', $row['familyLabel']);
    }

    public function test_a_lone_applicant_is_f1(): void
    {
        $staff = $this->staff();
        $this->application($staff, $this->provider($staff), 0, false);

        $row = $this->actingAs($staff)->getJson('/portal/cip/applications')->assertOk()->json('applications.0');

        $this->assertSame('F1', $row['familyLabel']);
    }

    public function test_the_table_does_not_ask_a_question_per_row(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        foreach (range(1, 5) as $i) {
            $this->application($staff, $provider, 3, true);
        }

        $this->actingAs($staff);
        $five = $this->countQueries('/portal/cip/applications');

        // Twice the applications, twice the people. A per-row family count or
        // a per-row provider lookup would show up here as a doubling.
        foreach (range(1, 5) as $i) {
            $this->application($staff, $provider, 3, true);
        }

        $ten = $this->countQueries('/portal/cip/applications');

        $this->assertSame(
            $five,
            $ten,
            "The table must not scale its queries with its rows: {$five} queries for five "
            ."applications, {$ten} for ten.",
        );
    }

    /**
     * Queries one request costs, with the cache warm.
     *
     * The first request of a test warms portal settings and permission reads,
     * so a cold count carries a handful of one-off queries that say nothing
     * about the page. Asking twice and measuring the second is what makes two
     * counts comparable.
     */
    private function countQueries(string $url): int
    {
        $this->getJson($url)->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $count;
    }

    public function test_it_lists_applications_not_clients(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $this->application($staff, $provider, 1, false);

        // A client with no application at all: they belong in the hub, not in
        // a table of applications.
        Client::create(['uid' => 'no-application', 'name' => 'Nobody', 'created_by' => $staff->id, 'data' => []]);

        $body = $this->actingAs($staff)->getJson('/portal/cip/applications')->assertOk()->json();

        $this->assertSame(1, $body['total']);
    }

    public function test_it_can_be_searched_by_number_or_applicant(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $wanted = $this->application($staff, $provider, 1, false);

        $find = fn (string $q) => $this->actingAs($staff)
            ->getJson('/portal/cip/applications?q='.urlencode($q))
            ->assertOk()->json('total');

        $this->assertSame(1, $find($wanted->internal_number));
        $this->assertSame(1, $find('Chen'));
        $this->assertSame(1, $find('Wei'));
        $this->assertSame(0, $find('Nobody at all'));

        // The provider is the third handle on a file: its name, matched
        // anywhere, and its code, matched whole.
        $this->assertSame(1, $find('Galaxy'));
        $this->assertSame(1, $find('GAL'));
        $this->assertSame(1, $find('gal'));

        // A code that belongs to nobody finds nothing — the code match is
        // whole-value, so a provider is not reached by half of one. ("GA"
        // would still hit, but through the internal number GAL26-…, which is
        // matched from the start and is a fair answer to typing it.)
        $this->assertSame(0, $find('XYZ'));
    }

    public function test_it_can_be_filtered_by_status(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $this->application($staff, $provider, 1, false);

        $this->assertSame(1, $this->actingAs($staff)
            ->getJson('/portal/cip/applications?status='.Status::NEW)->assertOk()->json('total'));

        $this->assertSame(0, $this->actingAs($staff)
            ->getJson('/portal/cip/applications?status='.Status::GRANTED)->assertOk()->json('total'));
    }

    public function test_it_pages(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        foreach (range(1, 3) as $i) {
            $this->application($staff, $provider, 0, false);
        }

        $body = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?perPage=2')
            ->assertOk()->json();

        $this->assertCount(2, $body['applications']);
        $this->assertSame(3, $body['total']);
        $this->assertSame(2, $body['lastPage']);
    }

    public function test_it_sorts_by_applicant_across_pages(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $this->named($this->application($staff, $provider, 0, false), 'Zed', 'Zane');
        $this->named($this->application($staff, $provider, 0, false), 'Ada', 'Able');

        $asc = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?sort=applicant&dir=asc')
            ->assertOk()
            ->json('applications');

        $this->assertSame(['ADA ABLE', 'ZED ZANE'], array_column($asc, 'applicantName'));

        $desc = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?sort=applicant&dir=desc')
            ->assertOk()
            ->json('applications');

        $this->assertSame(['ZED ZANE', 'ADA ABLE'], array_column($desc, 'applicantName'));

        $page = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?sort=applicant&dir=asc&perPage=1&page=2')
            ->assertOk()
            ->json();

        $this->assertSame('ZED ZANE', $page['applications'][0]['applicantName']);
        $this->assertSame(2, $page['total']);
    }

    public function test_an_unknown_sort_keeps_newest_first(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $this->named($this->application($staff, $provider, 0, false), 'Ada', 'Able');
        $this->named($this->application($staff, $provider, 0, false), 'Zed', 'Zane');

        $names = array_column(
            $this->actingAs($staff)
                ->getJson('/portal/cip/applications?sort=not-a-column&dir=asc')
                ->assertOk()
                ->json('applications'),
            'applicantName',
        );

        $this->assertSame(['ZED ZANE', 'ADA ABLE'], $names);
    }

    public function test_it_sorts_by_family_size(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $this->application($staff, $provider, 4, true);
        $this->application($staff, $provider, 0, false);

        $labels = array_column(
            $this->actingAs($staff)
                ->getJson('/portal/cip/applications?sort=family&dir=asc')
                ->assertOk()
                ->json('applications'),
            'familyLabel',
        );

        $this->assertSame(['F1', 'F6'], $labels);
    }

    public function test_sorting_does_not_ask_a_question_per_row(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        foreach (range(1, 5) as $i) {
            $this->application($staff, $provider, 3, true);
        }

        $this->actingAs($staff);
        $five = $this->countQueries('/portal/cip/applications?sort=applicant&dir=asc');

        foreach (range(1, 5) as $i) {
            $this->application($staff, $provider, 3, true);
        }

        $ten = $this->countQueries('/portal/cip/applications?sort=applicant&dir=asc');

        $this->assertSame(
            $five,
            $ten,
            "A sorted listing must not scale its queries with its rows: {$five} queries for "
            ."five applications, {$ten} for ten.",
        );
    }

    public function test_it_sorts_status_in_lifecycle_order(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $this->application($staff, $provider, 0, false);
        $this->application($staff, $provider, 0, false)
            ->forceFill(['status' => Status::GRANTED])
            ->save();

        $labels = array_column(
            $this->actingAs($staff)
                ->getJson('/portal/cip/applications?sort=status&dir=asc')
                ->assertOk()
                ->json('applications'),
            'statusLabel',
        );

        $this->assertSame(['New Applications', 'Approved'], $labels);
    }

    public function test_it_sorts_assigned_with_unassigned_last(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $held = $this->application($staff, $provider, 0, false);
        $this->application($staff, $provider, 0, false);

        $officer = User::create(['name' => 'Omar Reviewer', 'email' => 'omar-sort@example.com', 'password' => bcrypt('password12345')]);
        $officer->forceFill(['status' => 'approved', 'account_type' => 'Employee'])->save();

        ClientAssignment::create([
            'client_id' => $held->client_id, 'user_id' => $officer->id,
            'assigned_by' => $staff->id, 'role' => 'case_officer',
            'permission_level' => 'editor', 'status' => ClientAssignment::STATUS_ACTIVE,
        ]);

        $names = array_map(
            fn (array $row) => ($row['assignedTo'][0] ?? [])['name'] ?? '',
            $this->actingAs($staff)
                ->getJson('/portal/cip/applications?sort=assigned&dir=asc')
                ->assertOk()
                ->json('applications'),
        );

        $this->assertSame(['Omar Reviewer', ''], $names);
    }

    public function test_a_deleted_portal_login_is_not_shown_as_the_contact_email(): void
    {
        $staff = $this->staff();
        $application = $this->application($staff, $this->provider($staff), 0, false);

        $login = User::create([
            'name' => 'CHEN WEI',
            'email' => 'chen@example.com',
            'password' => bcrypt('password12345'),
        ]);
        $login->forceFill([
            'status' => 'approved',
            'account_type' => 'Client',
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'onboarding_completed_at' => now(),
        ])->save();

        $application->client->forceFill(['user_id' => $login->id])->save();

        $this->actingAs($staff)
            ->getJson('/portal/cip/applications')
            ->assertOk()
            ->assertJsonPath('applications.0.contactEmail', 'chen@example.com');

        $this->actingAs($staff)->deleteJson("/admin/users/{$login->id}")->assertOk();

        $this->actingAs($staff)
            ->getJson('/portal/cip/applications')
            ->assertOk()
            ->assertJsonPath('applications.0.contactEmail', null);
    }

    private function named(CipApplication $application, string $first, string $last): CipApplication
    {
        $application->people()
            ->where('role', CipPerson::ROLE_MAIN_APPLICANT)
            ->first()
            ->forceFill(['first_name' => $first, 'last_name' => $last])
            ->save();

        $application->client->forceFill(['name' => $first.' '.$last])->save();

        return $application->refresh();
    }

    public function test_the_list_returns_all_phases_by_default(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);

        $pre = $this->application($staff, $provider, 0, false);
        $post = $this->application($staff, $provider, 0, false);
        $post->forceFill([
            'phase' => Phase::POST_APPROVAL,
            'post_approval_at' => now(),
        ])->save();

        $body = $this->actingAs($staff)
            ->getJson('/portal/cip/applications')
            ->assertOk()
            ->json();

        $this->assertCount(2, $body['applications']);
        $this->assertSame(2, $body['phaseCounts']['all']);
        $this->assertSame(1, $body['phaseCounts']['pre_approval']);
        $this->assertSame(1, $body['phaseCounts']['post_approval']);
        $this->assertEqualsCanonicalizing(
            [Phase::PRE_APPROVAL, Phase::POST_APPROVAL],
            array_column($body['applications'], 'phase'),
        );
    }

    public function test_a_closed_file_lives_on_the_closed_tab_not_the_lane(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);

        $open = $this->application($staff, $provider, 0, false);
        $open->forceFill(['phase' => Phase::POST_APPROVAL, 'post_approval_at' => now()])->save();
        $closed = $this->application($staff, $provider, 0, false);
        $closed->forceFill([
            'phase' => Phase::POST_APPROVAL,
            'post_approval_at' => now(),
            'status' => Status::CLOSED,
        ])->save();

        // The lane tab lists work in flight.
        $lane = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=post_approval')
            ->assertOk()->json();
        $this->assertCount(1, $lane['applications']);
        $this->assertSame($open->uuid, $lane['applications'][0]['id']);

        // The archive holds the finished, and the badges split the same way.
        $archive = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=closed')
            ->assertOk()->json();
        $this->assertCount(1, $archive['applications']);
        $this->assertSame($closed->uuid, $archive['applications'][0]['id']);
        $this->assertSame(1, $archive['phaseCounts']['post_approval']);
        $this->assertSame(1, $archive['phaseCounts']['closed']);
        $this->assertSame(2, $archive['phaseCounts']['all']);
    }

    public function test_phase_filter_narrows_to_pre_approval(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);

        $this->application($staff, $provider, 0, false);
        $post = $this->application($staff, $provider, 0, false);
        $post->forceFill([
            'phase' => Phase::POST_APPROVAL,
            'post_approval_at' => now(),
        ])->save();

        $body = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=pre_approval')
            ->assertOk()
            ->json();

        $this->assertCount(1, $body['applications']);
        $this->assertSame(Phase::PRE_APPROVAL, $body['applications'][0]['phase']);
        $this->assertSame(2, $body['phaseCounts']['all']);
    }

    public function test_phase_filter_narrows_to_post_approval(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);

        $this->application($staff, $provider, 0, false);
        $post = $this->application($staff, $provider, 0, false);
        $post->forceFill([
            'phase' => Phase::POST_APPROVAL,
            'post_approval_at' => now(),
        ])->save();

        $body = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=post_approval')
            ->assertOk()
            ->json();

        $this->assertCount(1, $body['applications']);
        $this->assertSame(Phase::POST_APPROVAL, $body['applications'][0]['phase']);
    }

    public function test_post_approval_listings_include_family_members_with_progress(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $application = $this->application($staff, $provider, 1, true);
        $application->forceFill([
            'phase' => Phase::POST_APPROVAL,
            'post_approval_at' => now(),
            'status' => Status::GRANTED,
            'decision' => CipApplication::DECISION_GRANTED,
        ])->save();

        $row = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=post_approval')
            ->assertOk()
            ->json('applications.0');

        $this->assertSame(Phase::POST_APPROVAL, $row['phase']);
        $this->assertCount(3, $row['familyMembers']);
        $this->assertSame('applicant', $row['familyMembers'][0]['profileTab']);
        $this->assertSame('CHEN WEI', $row['familyMembers'][0]['name']);
        $this->assertSame('sponsor', $row['familyMembers'][1]['profileTab']);
        $this->assertSame('dependents', $row['familyMembers'][2]['profileTab']);
        $this->assertArrayHasKey('docFiled', $row['familyMembers'][0]);
        $this->assertArrayHasKey('docTotal', $row['familyMembers'][0]);
        $this->assertArrayHasKey('statusLabel', $row['familyMembers'][0]);
        $this->assertArrayHasKey('statusTone', $row['familyMembers'][0]);
        $this->assertArrayHasKey('photo', $row['familyMembers'][0]);
    }

    public function test_phase_counts_respect_application_scope(): void
    {
        $staff = $this->staff();
        $providerA = $this->provider($staff);
        $providerB = CipProvider::create(['name' => 'Orion', 'code' => 'ORI']);

        $this->application($staff, $providerA, 0, false);
        $post = $this->application($staff, $providerA, 0, false);
        $post->forceFill([
            'phase' => Phase::POST_APPROVAL,
            'post_approval_at' => now(),
        ])->save();
        $this->application($staff, $providerB, 0, false);

        $contact = User::create([
            'name' => 'Galaxy Contact',
            'email' => 'galaxy@example.com',
            'password' => bcrypt('password12345'),
        ]);
        $contact->forceFill([
            'status' => 'approved',
            'account_type' => 'Client',
            'email_verified_at' => now(),
            'profile_completed_at' => now(),
            'onboarding_completed_at' => now(),
        ])->save();

        CompanyMember::create([
            'company_id' => $providerA->company_id,
            'user_id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'role' => 'member',
            'status' => CompanyMember::STATUS_ACTIVE,
        ]);

        $body = $this->actingAs($contact)
            ->getJson('/portal/cip/applications')
            ->assertOk()
            ->json();

        $this->assertSame(2, $body['phaseCounts']['all']);
        $this->assertSame(1, $body['phaseCounts']['pre_approval']);
        $this->assertSame(1, $body['phaseCounts']['post_approval']);
    }

    public function test_unread_messages_can_be_listed_first(): void
    {
        $staff = $this->staff();
        $other = $this->staff('bo@example.com');
        $provider = $this->provider($staff);
        $older = $this->application($staff, $provider, 0, false);
        $newer = $this->application($staff, $provider, 0, false);

        $this->actingAs($other)
            ->postJson('/portal/cip/applications/'.$older->uuid.'/messages', [
                'body' => 'Please send the scan.',
                'lane' => 'provider',
            ])->assertCreated();

        $plain = $this->actingAs($staff)->getJson('/portal/cip/applications')->assertOk()->json('applications');
        $this->assertSame([$newer->uuid, $older->uuid], array_column($plain, 'id'));

        $lifted = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?unread=1')
            ->assertOk()
            ->json('applications');
        $this->assertSame([$older->uuid, $newer->uuid], array_column($lifted, 'id'));

        // The author has already read their own line, so nothing moves for them.
        $own = $this->actingAs($other)
            ->getJson('/portal/cip/applications?unread=1')
            ->assertOk()
            ->json('applications');
        $this->assertSame([$newer->uuid, $older->uuid], array_column($own, 'id'));
    }

    public function test_tab_counts_partition_the_book_and_all_is_their_sum(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);

        $this->application($staff, $provider, 0, false);
        $post = $this->application($staff, $provider, 0, false);
        $post->forceFill(['phase' => Phase::POST_APPROVAL, 'post_approval_at' => now()])->save();
        $addon = $this->application($staff, $provider, 0, false);
        $addon->forceFill(['phase' => Phase::ADD_ON])->save();
        $closed = $this->application($staff, $provider, 0, false);
        $closed->forceFill([
            'phase' => Phase::ADD_ON,
            'status' => Status::CLOSED,
        ])->save();
        $appeal = $this->application($staff, $provider, 0, false);
        $appeal->forceFill([
            'phase' => Phase::POST_APPROVAL,
            'post_approval_at' => now(),
            'status' => Status::NEW_APPEAL,
        ])->save();

        $counts = $this->actingAs($staff)
            ->getJson('/portal/cip/applications')
            ->assertOk()
            ->json('phaseCounts');

        $this->assertSame(1, $counts['pre_approval']);
        $this->assertSame(1, $counts['post_approval']);
        $this->assertSame(1, $counts['add_on']);
        $this->assertSame(1, $counts['closed']);
        $this->assertSame(1, $counts['appeal']);
        $this->assertSame(5, $counts['all']);
        $this->assertSame(
            $counts['pre_approval'] + $counts['post_approval'] + $counts['add_on'] + $counts['closed'] + $counts['appeal'],
            $counts['all'],
        );

        $lane = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=post_approval')
            ->assertOk()
            ->json();
        $this->assertSame([$post->uuid], array_column($lane['applications'], 'id'));

        $addOnLane = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?phase=add_on')
            ->assertOk()
            ->json();
        $this->assertSame([$addon->uuid], array_column($addOnLane['applications'], 'id'));
    }

    public function test_application_date_is_when_the_row_entered_the_portal(): void
    {
        $staff = $this->staff();
        $provider = $this->provider($staff);
        $older = $this->application($staff, $provider, 0, false);
        $newer = $this->application($staff, $provider, 0, false);
        $older->forceFill([
            'created_at' => '2026-01-02 09:30:00',
            'submitted_at' => '2026-06-01',
            'status' => Status::PENDING_REVIEW,
        ])->save();
        $newer->forceFill([
            'created_at' => '2026-03-04 15:45:00',
            'status' => Status::NEW,
        ])->save();

        $body = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?sort=filed&dir=asc')
            ->assertOk()
            ->json();

        $this->assertSame([$older->uuid, $newer->uuid], array_column($body['applications'], 'id'));
        $this->assertSame($older->fresh()->created_at->toIso8601String(), $body['applications'][0]['filedAt']);

        $older->forceFill(['status' => Status::GRANTED, 'submitted_at' => '2026-07-01'])->save();

        $again = $this->actingAs($staff)
            ->getJson('/portal/cip/applications?sort=filed&dir=desc')
            ->assertOk()
            ->json('applications.1.filedAt');

        $this->assertSame($older->fresh()->created_at->toIso8601String(), $again);
    }
}
