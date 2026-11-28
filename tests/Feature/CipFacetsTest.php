<?php

namespace Tests\Feature;

use App\Models\CipApplication;
use App\Models\CipProvider;
use App\Models\Client;
use App\Models\ClientAssignment;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Applications;
use App\Support\Cip\Assignments;
use App\Support\Cip\Buckets;
use App\Support\Cip\Facets;
use App\Support\Cip\Status;
use App\Support\Clients\Assignments as ClientAssignments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Section 8's filter menu: the values it offers, and how many rows sit behind each.
 *
 * The promise under test is the one {@see Facets} inherits from
 * {@see Buckets} — the number beside a value and the table
 * that value opens are one definition read twice. Every count here is checked
 * against the list it produces, because a facet reading "Rita Officer 6" that
 * opens onto nine rows is worse than offering no count at all.
 *
 * The rest guards the two ways a facet goes wrong: showing a reader somebody
 * else's work, and costing a query per officer on a table that already has
 * eleven thousand rows in production.
 */
class CipFacetsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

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
     * An application with a client of its own.
     *
     * Every application in production has one — phase 2c creates it at intake
     * — and the Assigned To column reads the client's list, so a fixture
     * without one would be testing the no-client fallback rather than the
     * thing the screen does.
     */
    private function application(CipProvider $provider, User $creator, string $status = Status::NEW): CipApplication
    {
        $application = Applications::create($provider, $creator);
        $client = Client::create([
            'uid' => 'c-'.$application->id,
            'name' => 'Client '.$application->id,
            'data' => [],
            'created_by' => $creator->id,
        ]);
        $application->forceFill(['status' => $status, 'client_id' => $client->id])->save();

        return $application->refresh();
    }

    /** Put somebody on the file, the way both screens do. */
    private function putOn(CipApplication $application, User $staff, User $by): void
    {
        ClientAssignment::create([
            'client_id' => $application->client_id,
            'user_id' => $staff->id,
            'status' => ClientAssignment::STATUS_ACTIVE,
            'assigned_by' => $by->id,
        ]);
    }

    /** The listing, filtered as the menu would filter it. */
    private function listing(User $reader, array $params = []): array
    {
        return $this->actingAs($reader)
            ->getJson('/portal/cip/applications?'.http_build_query($params + ['perPage' => 200]))
            ->assertOk()
            ->json();
    }

    /** One facet list as value => count. */
    private function facet(array $body, string $key): array
    {
        return array_column($body[$key], 'count', 'id');
    }

    public function test_the_officers_holding_work_are_offered_with_their_counts(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        $colin = $this->user(Role::COMPLIANCE_OFFICER, 'colin@example.com');
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL']);

        // Three for Rita, one for Colin, two nobody has picked up.
        foreach (range(1, 3) as $ignored) {
            $this->putOn($this->application($provider, $admin), $rita, $admin);
        }
        $this->putOn($this->application($provider, $admin), $colin, $admin);
        $this->application($provider, $admin);
        $this->application($provider, $admin);

        $counts = $this->facet($this->listing($admin), 'assignees');

        $this->assertSame(3, $counts[(string) $rita->id]);
        $this->assertSame(1, $counts[(string) $colin->id]);
        $this->assertSame(2, $counts[Facets::UNASSIGNED]);
    }

    public function test_every_offered_count_matches_the_rows_it_opens(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [$other] = $this->providerWithContact('PRI');
        $galaxy = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL']);

        foreach (range(1, 4) as $ignored) {
            $this->putOn($this->application($galaxy, $admin), $rita, $admin);
        }
        $this->application($galaxy, $admin);
        $this->application($other, $admin);

        $body = $this->listing($admin);

        /*
         * The whole promise of the menu, checked value by value rather than on
         * one example: for every row the menu offers, ticking it must produce
         * exactly the number of applications the row advertised. A count and a
         * list that disagree is the portal telling somebody there is work they
         * then cannot find.
         */
        foreach ($body['assignees'] as $facet) {
            $rows = $this->listing($admin, ['assignee' => $facet['id']]);
            $this->assertSame(
                $facet['count'],
                $rows['total'],
                "Assigned to {$facet['name']} offered {$facet['count']} and opened {$rows['total']}.",
            );
        }

        foreach ($body['providers'] as $facet) {
            $rows = $this->listing($admin, ['provider' => $facet['id']]);
            $this->assertSame(
                $facet['count'],
                $rows['total'],
                "Provider {$facet['name']} offered {$facet['count']} and opened {$rows['total']}.",
            );
        }
    }

    public function test_unassigned_means_nobody_holds_it_now(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL']);

        $held = $this->application($provider, $admin);
        $this->putOn($held, $rita, $admin);

        $handedBack = $this->application($provider, $admin);
        $this->putOn($handedBack, $rita, $admin);

        // Both are held, so the menu offers no unassigned row at all — it is
        // omitted rather than shown as a zero.
        $this->assertSame(0, $this->facet($this->listing($admin), 'assignees')[Facets::UNASSIGNED] ?? 0);

        /*
         * The assignment ends and the file joins the unassigned.
         *
         * An assignment that has run out is not a lighter shade of assigned —
         * the officer has stopped working on it — so a file whose only
         * assignment ended is exactly what "nobody has picked this up" means,
         * and the row stays in the table as history rather than being deleted.
         */
        ClientAssignments::end(
            $handedBack->client,
            $handedBack->client->assignments()->live()->first(),
            $admin,
        );

        $counts = $this->facet($this->listing($admin), 'assignees');
        $this->assertSame(1, $counts[Facets::UNASSIGNED]);
        $this->assertSame(1, $counts[(string) $rita->id], 'the file Rita still holds is still hers');

        $rows = $this->listing($admin, ['assignee' => Facets::UNASSIGNED]);
        $this->assertSame(1, $rows['total']);
    }

    /**
     * The column names a CIP officer when the client has nobody on it.
     *
     * Intake hands the file to the officer who filed it without also writing
     * a hub assignment, and a file with no client yet has only the CIP row.
     * Unassigned used to ask only the client's list, so those rows appeared
     * under Unassigned while Assigned To named someone.
     */
    public function test_unassigned_does_not_open_a_file_the_column_already_names(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL']);

        $held = $this->application($provider, $admin);
        Assignments::assign($held, $rita, $admin);
        $this->application($provider, $admin);

        $body = $this->listing($admin);
        $named = collect($body['applications'])->first(
            fn (array $row) => ($row['assignedTo'][0]['name'] ?? null) !== null,
        );
        $this->assertSame('Rita', $named['assignedTo'][0]['name'] ?? null);

        $counts = $this->facet($body, 'assignees');
        $this->assertSame(1, $counts[Facets::UNASSIGNED]);
        $this->assertSame(1, $counts[(string) $rita->id]);

        $unassigned = $this->listing($admin, ['assignee' => Facets::UNASSIGNED]);
        $this->assertSame(1, $unassigned['total']);
        $this->assertSame([], $unassigned['applications'][0]['assignedTo']);

        $ritas = $this->listing($admin, ['assignee' => (string) $rita->id]);
        $this->assertSame(1, $ritas['total']);
        $this->assertSame('Rita', $ritas['applications'][0]['assignedTo'][0]['name'] ?? null);
    }

    /**
     * A CIP row does not leak into the menu when the column is already
     * drawing the client's staff: the cell names those people, not the
     * officer on the file.
     */
    public function test_the_clients_staff_win_when_both_lists_are_filled(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        $colin = $this->user(Role::COMPLIANCE_OFFICER, 'colin@example.com');
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL']);

        $application = $this->application($provider, $admin);
        $this->putOn($application, $rita, $admin);
        Assignments::assign($application, $colin, $admin);

        $body = $this->listing($admin);
        $this->assertSame('Rita', $body['applications'][0]['assignedTo'][0]['name'] ?? null);

        $counts = $this->facet($body, 'assignees');
        $this->assertSame(0, $counts[Facets::UNASSIGNED] ?? 0);
        $this->assertSame(1, $counts[(string) $rita->id]);
        $this->assertSame(0, $counts[(string) $colin->id]);

        $this->assertSame(1, $this->listing($admin, ['assignee' => (string) $rita->id])['total']);
        $this->assertSame(0, $this->listing($admin, ['assignee' => (string) $colin->id])['total']);
        $this->assertSame(0, $this->listing($admin, ['assignee' => Facets::UNASSIGNED])['total']);
    }

    public function test_several_ticks_are_an_or_and_two_fields_are_an_and(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        $colin = $this->user(Role::COMPLIANCE_OFFICER, 'colin@example.com');
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL']);

        $this->putOn($this->application($provider, $admin, Status::DELAYED), $rita, $admin);
        $this->putOn($this->application($provider, $admin, Status::GRANTED), $colin, $admin);
        $this->application($provider, $admin, Status::DELAYED);

        // Two officers ticked: either one's work, never the intersection.
        $either = $this->listing($admin, ['assignee' => $rita->id.','.$colin->id]);
        $this->assertSame(2, $either['total']);

        // Two buckets ticked, same rule.
        $bothBuckets = $this->listing($admin, ['bucket' => 'delayed,approved']);
        $this->assertSame(3, $bothBuckets['total']);

        /*
         * A second question narrows the first rather than widening it: Rita's
         * files that are ALSO delayed. If the fields were OR'd together this
         * would answer three, which is the whole table.
         */
        $both = $this->listing($admin, ['assignee' => $rita->id, 'bucket' => 'delayed']);
        $this->assertSame(1, $both['total']);

        // And unassigned combines with a name — "not picked up, or Rita's" is
        // the question somebody arranging cover actually asks.
        $cover = $this->listing($admin, ['assignee' => Facets::UNASSIGNED.','.$colin->id]);
        $this->assertSame(2, $cover['total']);
    }

    public function test_a_provider_contact_sees_only_their_own_firm(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $rita = $this->user(Role::REVIEWING_OFFICER, 'rita@example.com');
        [$mine, $contact] = $this->providerWithContact('GAL');
        [$theirs] = $this->providerWithContact('PRI');

        $this->putOn($this->application($mine, $admin), $rita, $admin);
        $this->application($theirs, $admin);
        $this->application($theirs, $admin);

        $body = $this->listing($contact);

        $this->assertSame(['GAL'], array_column($body['providers'], 'code'));
        $this->assertSame(1, $body['providers'][0]['count'], 'their own book and nobody else’s');

        // Rita holds one of theirs, so she is offered — but with the count from
        // this reader's slice, never the firm-wide one.
        $this->assertSame(1, $this->facet($body, 'assignees')[(string) $rita->id]);
    }

    public function test_filtering_by_something_outside_the_slice_is_the_same_as_by_something_that_does_not_exist(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $stranger = $this->user(Role::REVIEWING_OFFICER, 'stranger@example.com');
        [$mine, $contact] = $this->providerWithContact('GAL');
        [$theirs] = $this->providerWithContact('PRI');

        $this->application($mine, $admin);
        $hidden = $this->application($theirs, $admin);
        $this->putOn($hidden, $stranger, $admin);

        $mineOnly = $this->listing($contact)['total'];
        $this->assertSame(1, $mineOnly);

        /*
         * Existence never leaks. Filtering to an officer who really does hold
         * an application — just not one this reader may see — has to answer
         * exactly what filtering to a made-up id answers, or the difference
         * between the two is a way to enumerate the other firm's staff.
         */
        $realButHidden = $this->listing($contact, ['assignee' => (string) $stranger->id]);
        $invented = $this->listing($contact, ['assignee' => '99999']);
        $this->assertSame($invented['total'], $realButHidden['total']);
        $this->assertSame(0, $realButHidden['total']);

        // The same for a provider that exists and is not theirs.
        $otherFirm = $this->listing($contact, ['provider' => $theirs->uuid]);
        $noSuchFirm = $this->listing($contact, ['provider' => 'not-a-uuid']);
        $this->assertSame($noSuchFirm['total'], $otherFirm['total']);
        $this->assertSame(0, $otherFirm['total']);
    }

    public function test_the_assigned_tab_and_the_table_are_one_list(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $manager = $this->user(Role::ADMINISTRATOR, 'mo@example.com');
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL']);

        $client = Client::create([
            'uid' => 'tm-antoine', 'name' => 'TM Antoine Advisory',
            'data' => [], 'created_by' => $admin->id,
        ]);
        $application = $this->application($provider, $admin);
        $application->forceFill(['client_id' => $client->id])->save();

        ClientAssignment::create([
            'client_id' => $client->id,
            'user_id' => $manager->id,
            'status' => ClientAssignment::STATUS_ACTIVE,
            'assigned_by' => $admin->id,
        ]);

        /*
         * Somebody added on the profile's Assigned tab is in the table's
         * column, in its filter, and in its count — all three read the one
         * record. When they were separate tables the tab and the table each
         * showed a different answer for the same file.
         */
        $body = $this->listing($admin);

        $this->assertSame(
            'Mo',
            $body['applications'][0]['assignedTo'][0]['name'] ?? null,
            'the column names them',
        );
        $this->assertSame(1, $this->facet($body, 'assignees')[(string) $manager->id] ?? 0);
        $this->assertSame(0, $this->facet($body, 'assignees')[Facets::UNASSIGNED] ?? 0);
        $this->assertSame(1, $this->listing($admin, ['assignee' => (string) $manager->id])['total']);
    }

    public function test_a_provider_with_no_company_and_nothing_filed_is_still_offered(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        CipProvider::create(['name' => 'Aurora', 'code' => 'AUR', 'active' => true]);
        [$galaxy] = $this->providerWithContact('GAL');
        $this->application($galaxy, $admin);

        $providers = $this->listing($admin)['providers'];
        $byCode = array_column($providers, 'count', 'code');

        $this->assertArrayHasKey('AUR', $byCode);
        $this->assertSame(0, $byCode['AUR']);
        $this->assertSame(1, $byCode['GAL']);
    }

    public function test_officers_and_firms_are_offered_a_to_z_whatever_they_hold(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $zara = $this->user(Role::REVIEWING_OFFICER, 'zara@example.com');
        $bea = $this->user(Role::REVIEWING_OFFICER, 'bea@example.com');
        $mo = $this->user(Role::COMPLIANCE_OFFICER, 'mo@example.com');
        $zeta = CipProvider::create(['name' => 'Zeta Partners', 'code' => 'ZET']);
        $alpha = CipProvider::create(['name' => 'alpha group', 'code' => 'ALP']);
        $mid = CipProvider::create(['name' => 'Meridian', 'code' => 'MER']);

        // The busiest officer and firm are last alphabetically, so a list
        // still ordered by workload would put them first.
        foreach (range(1, 3) as $ignored) {
            $this->putOn($this->application($zeta, $admin), $zara, $admin);
        }
        $this->putOn($this->application($mid, $admin), $mo, $admin);
        $this->application($alpha, $admin);

        $body = $this->listing($admin);
        $names = array_column($body['assignees'], 'name');

        $this->assertSame('Unassigned', $names[0], 'nobody still leads');
        $people = array_slice($names, 1);
        $sorted = $people;
        natcasesort($sorted);
        $this->assertSame(array_values($sorted), $people);
        $this->assertLessThan(array_search('Zara', $people, true), array_search('Bea', $people, true));
        $this->assertLessThan(array_search('Zara', $people, true), array_search('Mo', $people, true));

        $this->assertSame(['alpha group', 'Meridian', 'Zeta Partners'], array_column($body['providers'], 'name'));
    }

    public function test_the_facets_do_not_cost_a_query_per_officer(): void
    {
        $admin = $this->user(Role::ADMINISTRATOR, 'ada@example.com');
        $provider = CipProvider::create(['name' => 'Galaxy', 'code' => 'GAL']);

        $one = $this->user(Role::REVIEWING_OFFICER, 'one@example.com');
        $this->putOn($this->application($provider, $admin), $one, $admin);

        DB::enableQueryLog();
        $this->listing($admin);
        $cheap = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Nine more officers, each holding two files.
        foreach (range(2, 10) as $n) {
            $officer = $this->user(Role::REVIEWING_OFFICER, "officer{$n}@example.com");
            $this->putOn($this->application($provider, $admin), $officer, $admin);
            $this->putOn($this->application($provider, $admin), $officer, $admin);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        $body = $this->listing($admin);
        $dear = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Ten officers and the unassigned row, which is always offered.
        $this->assertCount(11, $body['assignees'], 'ten officers really are offered');

        /*
         * Not equality. The first listing of the run also warms a cached
         * portal setting, which is two lookups the second one does not repeat
         * — so the cheap run is legitimately the dearer of the two, and
         * pinning them equal would be pinning a cache miss.
         *
         * The budget is 23 rather than a tighter number because the listing
         * request also reads sign-in and security policies for MFA and CSP,
         * and one query fetches every provider's logo for the filter menu.
         */
        $this->assertLessThanOrEqual($cheap, $dear, "One officer cost {$cheap} queries and ten cost {$dear}: "
            .'the facets are being counted an officer at a time.');
        $this->assertLessThanOrEqual(23, $dear, 'the listing has grown a query nobody accounted for');
    }
}
