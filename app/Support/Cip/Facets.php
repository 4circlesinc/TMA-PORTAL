<?php

namespace App\Support\Cip;

use App\Models\CipApplicationAssignment;
use App\Models\CipProvider;
use App\Models\Company;
use App\Models\ClientAssignment;
use App\Models\CompanyMember;
use App\Models\User;
use App\Support\Access\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The values section 8's filter menu offers, and how many rows sit behind each one.
 *
 * Sibling to {@see Buckets}, and built on the same promise: the number beside
 * a value and the table that value opens are measured by one definition, so
 * they cannot disagree. A facet reading "Rita Officer 6" that opens onto nine
 * rows is worse than offering no count at all, it is the portal telling
 * somebody there is work they then cannot find, which is the failure the
 * bucket counts were designed around and this class inherits.
 *
 * That promise is why {@see self::applyAssignees()} and
 * {@see self::applyProviders()} live here beside the counts rather than in the
 * controller. Whoever changes what "unassigned" means has to change it in one
 * place, and both halves move together.
 *
 * COUNTED OVER THE WHOLE SLICE, NOT THE SCREEN
 *
 * Every count is measured over everything the reader may see, what
 * {@see ApplicationScope} allows and nothing narrower. Not the current page,
 * which would make the menu describe fifty rows out of eleven thousand; and
 * not the current search or the other filters, which would make the numbers
 * move under the reader's hand as they built up a filter. The buckets already
 * answer this way and the two menus sit in the same panel, so a facet that
 * counted differently would read as one of them being wrong.
 *
 * LEFTOVER DRAFTS ARE COUNTED HERE, UNLIKE IN THE BUCKETS
 *
 * Deliberately, and the difference is real rather than an oversight. A bucket
 * is a question about work to pick up, and a leftover draft is nobody's work
 * yet. A facet is a question about the table in front of you, and the table
 * still lists those rows, so a provider filtered to their own firm must see
 * the same rows the facet promised, leftovers among them. The rule that
 * matters is the one both classes keep: the count is measured through the same
 * query as the list.
 *
 * NOT CACHED, AND MUST NOT BE
 *
 * Same reason {@see Buckets} gives. An officer who takes a file and watches
 * their own count sit still concludes the portal is broken, and the whole set
 * costs a handful of grouped counts.
 */
class Facets
{
    /** What the browser sends for "nobody has picked this up". */
    public const UNASSIGNED = 'none';

    /**
     * Who could be holding applications in this reader's slice, and how many
     * each actually is.
     *
     * EVERY OFFICER, NOT ONLY THE BUSY ONES
     *
     * A filter menu is a list of the questions that can be asked, so it names
     * every officer the firm has even when their count is zero, "who has
     * nothing on" is a real question, and an officer who drops off the menu
     * the moment their desk clears is a menu that changes shape under the
     * reader. Zero is shown for the same reason the status list shows a
     * bucket with none in it.
     *
     * The full staff list is for readers who can see the whole book. A
     * provider contact is shown only the officers actually working their
     * firm's files: the roster is not theirs, and a menu naming every officer
     * would tell them how the firm is staffed.
     *
     * WHO COUNTS AS HOLDING IT
     *
     * The same people section 8's Assigned To column names: whoever is live
     * on the client, or — when that list is empty — whoever holds the
     * application's own assignment. The cell falls back that way so an
     * officer who was handed the file (intake, or a filing with no hub
     * record yet) is not drawn as Unassigned; the menu has to ask the same
     * question or ticking Unassigned would open onto rows that name someone.
     *
     * The unassigned row leads, because "what has nobody picked up" is the
     * question an administrator opens this menu to ask, and it is the one
     * answer that is not a person.
     *
     * @return list<array{id:string, name:string, avatar:string|null, count:int}>
     */
    public static function assignees(User $reader): array
    {
        /*
         * One grouped count over the live assignments, not one per officer.
         *
         * A firm with thirty officers would otherwise put thirty queries
         * behind every load of a table that already has eleven thousand rows
         * in production, the shape this module was redesigned to avoid.
         */
        $held = self::countsHeld($reader);

        /*
         * The names, in one more query rather than joined into the count and
         * grouped by three columns.
         *
         * For staff this is the officer roster, so somebody with nothing on
         * is still offered. For everybody else it is exactly the people who
         * appeared in the tally above, no roster, and trashed included,
         * because an account in the Recycle Bin still holds its files until
         * somebody ends the assignment and dropping the name would leave its
         * count in the menu with nothing to call it.
         */
        $people = Role::isStaff($reader)
            ? User::query()
                ->whereIn('account_type', Role::OFFICERS)
                ->where('status', 'approved')
                ->get(['id', 'name', 'email', 'avatar_url', 'account_type'])
                    ->keyBy('id')
            : collect();

        $missing = $held->keys()->diff($people->keys());

        if ($missing->isNotEmpty()) {
            $people = $people->union(
                User::withTrashed()
                    ->whereIn('id', $missing)
                    ->get(['id', 'name', 'email', 'avatar_url', 'account_type'])
                    ->keyBy('id')
            );
        }

        /*
         * A provider's own people, including those with nothing on yet.
         *
         * Filtering for John Doe is how the firm sees which files he is
         * responsible for. Staff already meet whoever holds a file through
         * the tally above; the firm's menu also names every contact, so a
         * colleague with a clear desk is still a question they can ask.
         */
        if (! Role::isStaff($reader)) {
            $companyIds = CompanyMember::query()
                ->active()
                ->where('user_id', $reader->id)
                ->pluck('company_id');

            if ($companyIds->isNotEmpty()) {
                $colleagueIds = CompanyMember::query()
                    ->active()
                    ->whereIn('company_id', $companyIds)
                    ->pluck('user_id');

                $people = $people->union(
                    User::query()
                        ->whereIn('id', $colleagueIds)
                        ->whereIn('account_type', Role::EXTERNAL)
                        ->where('status', User::STATUS_APPROVED)
                        ->get(['id', 'name', 'email', 'avatar_url', 'account_type'])
                        ->keyBy('id')
                );
            }
        }

        $officers = [];

        foreach ($people as $userId => $person) {
            $total = (int) ($held[$userId] ?? 0);

            $officers[] = [
                // A string, like the unassigned sentinel beside it, so the
                // browser holds one kind of value and the two cannot be told
                // apart by type on the way to the query string.
                'id' => (string) $userId,
                'name' => $person->name,
                'avatar' => $person->photoUrl(),
                'count' => $total,
                'group' => in_array($person->account_type, Role::EXTERNAL, true) ? 'provider' : 'staff',
            ];
        }

        // A to Z. The reader opens this menu looking for a name, and a list
        // ordered by workload moves every name each time a file changes hands.
        usort($officers, fn (array $a, array $b) => self::byName($a['name'], $b['name']));

        // Always offered, zero included: "nobody has picked anything up" is
        // as much an answer as a number, and a row that vanishes on the good
        // days is one the reader stops looking for on the bad ones.
        return array_merge([[
            'id' => self::UNASSIGNED,
            'name' => 'Unassigned',
            'avatar' => null,
            'count' => self::countUnassigned($reader),
        ]], $officers);
    }

    /**
     * The provider firms this reader can filter by.
     *
     * Every firm they may see, whether or not it has filed anything yet, a
     * firm with nothing on the table is the answer to "has Aurora sent us
     * anything", and a list that only names the busy ones cannot answer it.
     * A provider contact still sees one row, their own, because that is the
     * whole of what they may see.
     *
     * @return list<array{id:string, name:string, code:string|null, companyId:string|null, count:int}>
     */
    public static function providers(User $reader): array
    {
        // One grouped count of what has been filed, keyed by firm...
        $filed = ApplicationScope::query($reader)
            ->join('cip_providers', 'cip_providers.id', '=', 'cip_applications.provider_id')
            ->selectRaw('cip_providers.uuid, COUNT(*) as total')
            ->groupBy('cip_providers.uuid')
            ->pluck('total', 'uuid');

        /*
         * ...and the firms themselves, which is a different question.
         *
         * Staff filter across the register: every active firm, including
         * folder-born ones that have no company yet, and including a firm
         * with nothing filed so the menu can answer "has Aurora sent us
         * anything". A company that is in the bin and still linked stays
         * off the list unless it already has rows — those rows exist, so
         * they must be filterable. Anybody else can only ever be asking
         * about the firms already in their own slice.
         */
        $firms = Role::isStaff($reader)
            ? CipProvider::query()
                ->where(fn ($q) => $q
                    ->whereNull('company_id')
                    ->orWhereHas('company')
                    ->orWhereIn('uuid', $filed->keys()))
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'uuid', 'name', 'code', 'company_id'])
            : CipProvider::query()->whereIn('uuid', $filed->keys())->orderBy('name')->get(['id', 'uuid', 'name', 'code', 'company_id']);

        /*
         * The same firm the create form offers. A second register row for
         * Respect Services stays only when applications were already filed
         * under it, so those rows can still be filtered.
         */
        $canonical = Intake::oneFirmEach($firms);
        $kept = $canonical->pluck('uuid')->all();
        $firms = $canonical->concat($firms->filter(
            fn ($firm) => $filed->has($firm->uuid) && ! in_array($firm->uuid, $kept, true)
        ));

        // A to Z, for the same reason as the officers.
        $rows = $firms->sort(fn ($a, $b) => self::byName((string) $a->name, (string) $b->name))->values();

        // Each firm's logo, in one query, for the filter menu's faces.
        $logos = Company::query()
            ->whereIn('id', $rows->pluck('company_id')->filter()->unique()->values())
            ->whereNotNull('logo_url')
            ->pluck('logo_url', 'id');

        return $rows->map(fn ($row) => [
            'id' => (string) $row->uuid,
            'name' => (string) $row->name,
            'code' => $row->code,
            'logoUrl' => $row->company_id ? ($logos[$row->company_id] ?? null) : null,
            /*
             * The client hub's company behind this firm, where there is one.
             *
             * Carried so the company profile's "See all" can resolve itself to
             * a provider: that button knows a company id and this filter keys
             * on a provider, and without the pairing it could only guess. Null
             * for a provider registered with no company row, which is why the
             * button checks before it offers itself.
             */
            'companyId' => $row->company_id === null ? null : (string) $row->company_id,
            'count' => (int) ($filed[$row->uuid] ?? 0),
        ])->all();
    }

    /**
     * Narrow a listing to the chosen officers.
     *
     * Several at once is an OR, which is what a checkbox list means: a reader
     * ticking two officers is asking for either one's work, not for the files
     * they somehow both hold. Across fields it stays an AND. Rita's files
     * that are also Delayed, because that is what a second question added to
     * the first one means.
     *
     * The unassigned sentinel is not a user id and cannot be resolved to one,
     * so it is answered as its own clause and may be combined with names: "not
     * picked up, or picked up by Rita" is a real question when you are looking
     * for cover.
     *
     * @param  list<string>  $chosen  user ids, and/or {@see self::UNASSIGNED}
     */
    public static function applyAssignees(Builder $query, array $chosen): Builder
    {
        $wantsUnassigned = in_array(self::UNASSIGNED, $chosen, true);
        $ids = array_values(array_filter(array_map('intval', array_diff($chosen, [self::UNASSIGNED]))));

        if (! $wantsUnassigned && $ids === []) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($wantsUnassigned, $ids) {
            if ($ids !== []) {
                $q->orWhere(fn (Builder $held) => self::whereHeldBy($held, $ids));
            }

            if ($wantsUnassigned) {
                /*
                 * Nobody holds it *now*. An assignment that
                 * has ended is not a lighter shade of assigned, the officer
                 * has stopped working on it, so a file whose only assignment
                 * ran out belongs in this answer, and the live() window is
                 * what puts it there.
                 */
                $q->orWhere(fn (Builder $nobody) => self::whereNobodyHolds($nobody));
            }
        });
    }

    /**
     * The files this person is assigned to: on the application itself, or on
     * its client. Either counts, unlike {@see whereHeldBy}, where a client's
     * assignments outrank the file's — a provider contact named on the file is
     * still "mine" when staff hold the client.
     */
    public static function applyMine(Builder $query, int $userId): Builder
    {
        return $query->where(function (Builder $q) use ($userId) {
            $q->whereHas('assignments', fn ($a) => $a->live()->where('user_id', $userId))
                ->orWhereHas('client.assignments', fn ($a) => $a->live()->where('user_id', $userId));
        });
    }

    /**
     * Narrow a listing to the chosen provider firms, by uuid.
     *
     * @param  list<string>  $chosen
     */
    public static function applyProviders(Builder $query, array $chosen): Builder
    {
        if ($chosen === []) {
            return $query;
        }

        return $query->whereHas('provider', fn ($p) => $p->whereIn('uuid', $chosen));
    }

    /* ── internals ─────────────────────────────────── */

    /**
     * Alphabetical as a reader means it: case does not matter, and "Agent 2"
     * comes before "Agent 10".
     */
    private static function byName(string $a, string $b): int
    {
        return strnatcasecmp(trim($a), trim($b)) ?: strcmp($a, $b);
    }

    /**
     * How many applications each officer's name would appear on in the column.
     *
     * One round trip, not one per officer, and not one join of both tables:
     * the column prefers the client's list, and a file that has both would
     * otherwise count the CIP officer for a cell that does not name them.
     * UNION ALL of the two grouped counts, then summed, so an officer with
     * some files on the client and others only on the CIP row still adds up.
     *
     * @return Collection<int, int>
     */
    private static function countsHeld(User $reader): Collection
    {
        $fromClient = self::liveClientAssignments(ApplicationScope::query($reader))
            ->selectRaw('client_assignments.user_id as holder_id, COUNT(DISTINCT cip_applications.id) as total')
            ->groupBy('client_assignments.user_id');

        $fromCip = self::liveCipFallbackAssignments(ApplicationScope::query($reader))
            ->selectRaw('cip_application_assignments.user_id as holder_id, COUNT(DISTINCT cip_applications.id) as total')
            ->groupBy('cip_application_assignments.user_id');

        return DB::query()
            ->fromSub($fromClient->toBase()->unionAll($fromCip->toBase()), 'held')
            ->selectRaw('holder_id, SUM(total) as total')
            ->groupBy('holder_id')
            ->pluck('total', 'holder_id')
            ->mapWithKeys(fn ($total, $id) => [(int) $id => (int) $total]);
    }

    /**
     * The scoped listing joined to the live assignments on each client.
     *
     * A join rather than whereHas because this counts rather than filters, and
     * the count is per person: the grouped total needs a row per (application,
     * person) pair to group by, which a subquery does not produce. DISTINCT on
     * the application id is what keeps a file two people are on from counting
     * twice for either of them.
     */
    private static function liveClientAssignments(Builder $query): Builder
    {
        return $query
            ->join('clients', 'clients.id', '=', 'cip_applications.client_id')
            ->join('client_assignments', function ($join) {
                $join->on('client_assignments.client_id', '=', 'clients.id')
                    ->where('client_assignments.status', ClientAssignment::STATUS_ACTIVE)
                    ->where(fn ($q) => $q->whereNull('client_assignments.starts_at')
                        ->orWhere('client_assignments.starts_at', '<=', now()))
                    ->where(fn ($q) => $q->whereNull('client_assignments.ends_at')
                        ->orWhere('client_assignments.ends_at', '>', now()));
            });
    }

    /**
     * Files whose Assigned To cell falls through to the application's own
     * officers: no live client assignment, so the CIP row is what the column
     * actually draws.
     */
    private static function liveCipFallbackAssignments(Builder $query): Builder
    {
        return $query
            ->whereDoesntHave('client.assignments', fn ($a) => $a->live())
            ->join('cip_application_assignments', function ($join) {
                $join->on('cip_application_assignments.application_id', '=', 'cip_applications.id')
                    ->where('cip_application_assignments.status', CipApplicationAssignment::STATUS_ACTIVE)
                    ->whereNull('cip_application_assignments.ended_at');
            });
    }

    /**
     * How many of this reader's applications nobody currently holds.
     *
     * No live officer on the application, the same test the column makes, so
     * a row counted here is a row whose Assigned To cell really does say
     * "Unassigned".
     */
    private static function countUnassigned(User $reader): int
    {
        return self::whereNobodyHolds(ApplicationScope::query($reader))->count();
    }

    /**
     * Files whose Assigned To cell would name one of these people.
     *
     * Client staff first, matching the column: a file that already names
     * people from the hub does not also pick up a CIP officer the cell is
     * not showing. The CIP clause is only the fallback, the same empty-client
     * list the column uses.
     *
     * @param  list<int>  $ids
     */
    private static function whereHeldBy(Builder $query, array $ids): Builder
    {
        return $query->where(function (Builder $q) use ($ids) {
            $q->whereHas('client.assignments', fn ($a) => $a->live()->whereIn('user_id', $ids))
                ->orWhere(function (Builder $fallback) use ($ids) {
                    $fallback->whereDoesntHave('client.assignments', fn ($a) => $a->live())
                        ->whereHas('assignments', fn ($a) => $a->live()->whereIn('user_id', $ids));
                });
        });
    }

    /** The applications nobody is on — not on the client, and not on the file. */
    private static function whereNobodyHolds(Builder $query): Builder
    {
        return $query
            ->whereDoesntHave('client.assignments', fn ($a) => $a->live())
            ->whereDoesntHave('assignments', fn ($a) => $a->live());
    }
}
