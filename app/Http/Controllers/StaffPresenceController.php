<?php

namespace App\Http\Controllers;

use App\Models\CompanyMember;
use App\Models\User;
use App\Models\WorkDay;
use App\Support\Access\Role;
use App\Support\Presence\AvailabilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Presence board for the portal home: every approved account (staff, clients
 * and service-provider contacts) with online presence, plus today's work-plan
 * status for staff (office, remote, sick leave, …).
 *
 * The firm's staff see everyone. Every other account sees the firm's staff
 * and the people at their own service provider(s); see visibleTo().
 */
class StaffPresenceController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // The Overview → Employees tab asks for the firm only. The home
        // presence board stays everyone with a live login.
        return response()->json(self::payload(
            $request->user(),
            $request->query('scope') === 'firm',
        ));
    }

    /**
     * The firm's staff and the reader's own provider colleagues.
     *
     * @return list<int>
     */
    private static function visibleTo(User $viewer): array
    {
        $companyIds = CompanyMember::query()->active()
            ->where('user_id', $viewer->id)
            ->pluck('company_id');

        $colleagues = $companyIds->isEmpty() ? collect() : CompanyMember::query()->active()
            ->whereIn('company_id', $companyIds)
            ->pluck('user_id');

        $staff = User::query()->whereIn('account_type', Role::STAFF)->pluck('id');

        return $staff->merge($colleagues)->push($viewer->id)->unique()->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @return array<string, mixed> */
    public static function payload(?User $viewer, bool $firmOnly = false): array
    {
        if ($viewer === null) {
            return ['staff' => false, 'employees' => []];
        }

        /*
         * Who this reader may see. The firm's staff see everyone. Everyone
         * else sees the firm's staff, plus the people at their own service
         * provider(s) — never another firm's contacts or other clients.
         */
        $seesEveryone = Role::can($viewer, 'presence.view') || Role::isStaff($viewer);
        $visibleIds = $seesEveryone ? null : self::visibleTo($viewer);

        /*
         * Everyone with a live login, not only Role::STAFF. The board used to
         * be the payroll; it is now the firm, so a client who is signed in
         * counts the same as a colleague. Work-plan status still belongs to
         * staff only - clients do not keep one.
         */
        /*
         * The columns the board actually draws, never `select *`.
         *
         * `users.preferences` is a JSON blob, and one of them holds an email
         * signature with a base64 image pasted into it: 5.4 MB on one row
         * against about a kilobyte on every other. The board reads every
         * approved account, so `select *` handed that row to PHP and paid
         * json_decode on it — 55ms of the board's 59ms, on every poll, for
         * every signed-in person, to answer a question about green dots.
         *
         * Only the messaging slice of preferences is wanted here (the
         * online-status and last-seen visibility settings), so that is the
         * only part fetched. {@see MessagingSettings::for()} reads it back
         * out of the same `preferences` key it always did.
         */
        $users = User::query()
            ->where('status', User::STATUS_APPROVED)
            ->when($firmOnly, fn ($query) => $query->whereIn('account_type', Role::STAFF))
            ->when($visibleIds !== null, fn ($query) => $query->whereIn('id', $visibleIds))
            ->select([
                'id', 'name', 'first_name', 'job_title', 'account_type',
                'avatar_url', 'provider_avatar_url', 'status',
            ])
            ->selectJsonPreference('messaging')
            ->with('presence')
            ->orderBy('name')
            ->get();

        // Work plans (office, remote, leave) are the firm's business.
        $workStatuses = $seesEveryone
            ? WorkDay::publicStatusesForUsers($users->filter(fn (User $user) => Role::isStaff($user)))
            : [];
        // Availability costs four queries a head when asked one at a time.
        AvailabilityService::primeStates($users->pluck('id'));

        $employees = $users->map(function (User $user) use ($viewer, $workStatuses) {
            $presence = AvailabilityService::forViewer($user, $viewer);

            return [
                'id' => $user->id,
                'name' => $user->name,
                'firstName' => $user->first_name,
                'jobTitle' => $user->job_title,
                'avatar' => $user->avatar_url,
                'accountType' => $user->account_type,
                'self' => $user->id === $viewer->id,
                'online' => (bool) ($presence['online'] ?? false),
                'lastSeen' => $presence['lastSeen'] ?? null,
                'lastSeenAt' => $presence['lastSeenAt'] ?? null,
                'status' => $presence['status'] ?? null,
                'statusLabel' => $presence['statusLabel'] ?? null,
                'statusSource' => $presence['statusSource'] ?? null,
                'statusMessage' => $presence['statusMessage'] ?? null,
                'statusIcon' => $presence['statusIcon'] ?? null,
                'workStatus' => $workStatuses[(int) $user->id] ?? null,
            ];
        })->sortBy(fn (array $p) => [
            // Ascending on 0/1 rather than a separate descending pass, so the
            // whole order is one comparison.
            $p['online'] ? 0 : 1,
            /*
             * Then most recently seen.
             *
             * Negated rather than sorted descending, because this column is
             * nullable: `desc` on a null would put everyone who has never
             * signed in at the head of the offline group, ahead of the
             * colleague who was here five minutes ago. Negated, never-seen is
             * 0 and lands after every real timestamp.
             */
            -($p['lastSeenAt'] ? strtotime($p['lastSeenAt']) : 0),
            // Everyone online was seen "now", so that group needs a real
            // tiebreak or its order is whatever the query happened to return.
            mb_strtolower((string) $p['name']),
        ])->values();

        return [
            'staff' => true,
            'employees' => $employees,
            // Administrators always see the widget; employees may too.
            'canManage' => Role::can($viewer, 'users.manage'),
        ];
    }
}
