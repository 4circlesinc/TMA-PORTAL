<?php

namespace App\Http\Controllers;

use App\Support\Realtime\Live;
use App\Models\Client;
use App\Models\ClientAssignment;
use App\Models\CompanyMember;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\ApplicationScope;
use App\Support\Cip\Assignments as CipAssignments;
use App\Support\Cip\CipAccess;
use App\Support\Clients\Assignments;
use App\Support\Clients\ClientDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Assigning staff to clients. Assignment is what grants a staff member access
 * to a client's folder (FileAccess reads the level), so creating and ending
 * assignments is administrator-only; staff may read who is assigned.
 *
 * The work itself lives in App\Support\Clients\Assignments, this only decides
 * who may ask and what shape the answer takes.
 */
class ClientAssignmentController extends Controller
{
    // The assignment list is employees only now, see assignableStaff. The
    // former ['Administrator', 'Employee'] constant has no other consumer.

    /**
     * Staff assigned to a client, live ones first.
     *
     * Staff read this with the client directory. A service provider reading
     * an application they filed may read the same list — it is the Assigned
     * tab on that file — without the directory of people they could add.
     * Writing an assignment stays with clients.assign.
     */
    public function index(Request $request, string $uid): JsonResponse
    {
        $user = $request->user();
        $client = Client::where('uid', $uid)->firstOrFail();
        $staff = Role::can($user, 'clients.view');
        if (! $staff) {
            abort_unless(CipAccess::canReach($user), 403);
            abort_unless(
                in_array((int) $client->id, ApplicationScope::visibleClientIds($user), true),
                404,
            );
        }

        return response()->json([
            'assignments' => $this->present($client),
            'history' => $this->presentHistory($client),
            'assignable' => $staff ? $this->assignableStaff($client) : [],
            'roles' => $staff ? $this->roleOptions() : [],
            'levels' => $staff ? array_keys(ClientAssignment::LEVELS) : [],
        ]);
    }

    /**
     * Clients assigned to the signed-in staff member (their client list).
     *
     * An administrator's list is every client, whether or not anybody ever
     * created an assignment row for them. They can already open, edit and
     * manage every client, so a "my clients" list that came back empty was
     * only ever describing the paperwork rather than their actual reach.
     *
     * Derived rather than stored: writing a row per administrator per client
     * would need a backfill, a hook on every new client, another on every
     * promotion to Administrator, and a cleanup on every demotion, four
     * chances for the table to drift out of step with the rule it is meant to
     * express. The rule lives here instead, so it is right by construction.
     */
    public function mine(Request $request): JsonResponse
    {
        $this->authorizeStaff($request);

        $user = $request->user();

        $clients = Role::isAdmin($user)
            ? Client::orderBy('name')->get()
            : Client::whereIn(
                'id',
                ClientAssignment::live()->where('user_id', $user->id)->pluck('client_id')
            )->orderBy('name')->get();

        return response()->json([
            'clients' => $clients->map(fn (Client $c) => [
                'id' => $c->uid,
                'name' => $c->name,
                'folderUuid' => $c->folder?->uuid,
            ])->values(),
        ]);
    }

    public function store(Request $request, string $uid): JsonResponse
    {
        $this->authorizeAdmin($request);
        $client = Client::where('uid', $uid)->firstOrFail();

        $data = $request->validate([
            'userId' => ['required', 'integer', Rule::exists('users', 'id')],
            'role' => ['nullable', Rule::in(array_keys(ClientAssignment::ROLES))],
            'level' => ['required', Rule::in(array_keys(ClientAssignment::LEVELS))],
            'primary' => ['sometimes', 'boolean'],
            'startsAt' => ['nullable', 'date'],
            'endsAt' => ['nullable', 'date', 'after:now'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'endsAt.after' => 'An end date has to be in the future.',
        ]);

        $staff = User::findOrFail($data['userId']);
        $application = $client->cipApplications()->with('provider')->latest('id')->first();
        $contact = $application
            ? CipAssignments::assignableContacts($application)->firstWhere('id', $staff->id)
            : null;

        if ($contact) {
            CipAssignments::grantContact($application, $contact, $request->user());
            CipAssignments::assign(
                $application,
                $contact,
                $request->user(),
                CipAssignments::SERVICE_PROVIDER_CONTACT,
            );

            return response()->json([
                'assignments' => $this->present($client->fresh()),
                'assignable' => $this->assignableStaff($client->fresh()),
            ]);
        }

        // Only internal staff can be assigned to a client.
        abort_unless(Role::isStaff($staff), 422, 'Only staff can be assigned to a client.');

        Assignments::assign($client, $staff, [
            'role' => $data['role'] ?? 'general',
            'level' => $data['level'],
            'primary' => $request->boolean('primary'),
            'startsAt' => $data['startsAt'] ?? null,
            'endsAt' => $data['endsAt'] ?? null,
            'notes' => $data['notes'] ?? null,
        ], $request->user());

        // The assignee's own directory changes shape too, this row is what
        // puts the client in it.
        Live::staffAnd(Live::CLIENTS, [$staff->id]);
        ClientDirectory::flushFor($staff);

        return response()->json([
            'assignments' => $this->present($client->fresh()),
            'assignable' => $this->assignableStaff($client->fresh()),
        ]);
    }

    /** Change the role, level, end date or primary flag of an assignment. */
    public function update(Request $request, string $uid, int $userId): JsonResponse
    {
        $this->authorizeAdmin($request);
        $client = Client::where('uid', $uid)->firstOrFail();

        $data = $request->validate([
            'role' => ['nullable', Rule::in(array_keys(ClientAssignment::ROLES))],
            'level' => ['nullable', Rule::in(array_keys(ClientAssignment::LEVELS))],
            'primary' => ['sometimes', 'boolean'],
            'endsAt' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $staff = User::findOrFail($userId);
        $current = ClientAssignment::live()
            ->where('client_id', $client->id)->where('user_id', $userId)->firstOrFail();

        Assignments::assign($client, $staff, [
            'role' => $data['role'] ?? $current->role,
            'level' => $data['level'] ?? $current->permission_level,
            'primary' => $request->has('primary') ? $request->boolean('primary') : $current->is_primary,
            'endsAt' => array_key_exists('endsAt', $data) ? $data['endsAt'] : $current->ends_at,
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $current->notes,
        ], $request->user());

        Live::staffAnd(Live::CLIENTS, [$userId]);
        ClientDirectory::flushFor($staff);

        return response()->json(['assignments' => $this->present($client->fresh())]);
    }

    /** Hand this client's assignment to somebody else in one move. */
    public function reassign(Request $request, string $uid, int $userId): JsonResponse
    {
        $this->authorizeAdmin($request);
        $client = Client::where('uid', $uid)->firstOrFail();

        $data = $request->validate([
            'toUserId' => ['required', 'integer', Rule::exists('users', 'id')],
        ]);

        $from = ClientAssignment::live()
            ->where('client_id', $client->id)->where('user_id', $userId)->firstOrFail();
        $to = User::findOrFail($data['toUserId']);

        abort_unless(Role::isStaff($to), 422, 'Only staff can be assigned to a client.');
        abort_if($to->id === $userId, 422, 'Choose a different staff member.');

        Assignments::reassign($client, $from, $to, $request->user());

        Live::staffAnd(Live::CLIENTS, [$userId, $to->id]);
        ClientDirectory::flushFor($from->user);
        ClientDirectory::flushFor($to);

        return response()->json([
            'assignments' => $this->present($client->fresh()),
            'assignable' => $this->assignableStaff($client->fresh()),
        ]);
    }

    /**
     * End an assignment. The row is kept as history, see Assignments::end —
     * so this removes the access without erasing the record.
     */
    public function destroy(Request $request, string $uid, int $userId): JsonResponse
    {
        $this->authorizeAdmin($request);
        $client = Client::where('uid', $uid)->firstOrFail();

        $assignment = ClientAssignment::live()
            ->where('client_id', $client->id)->where('user_id', $userId)->first();

        if ($assignment) {
            Assignments::end($client, $assignment, $request->user());
        }

        Live::staffAnd(Live::CLIENTS, [$userId]);
        ClientDirectory::flushFor($assignment?->user);

        return response()->json([
            'assignments' => $this->present($client->fresh()),
            'history' => $this->presentHistory($client->fresh()),
            'assignable' => $this->assignableStaff($client->fresh()),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function present(Client $client): array
    {
        $assignments = ClientAssignment::live()
            ->where('client_id', $client->id)
            ->with(['user', 'assigner'])
            ->orderByDesc('is_primary')
            ->get();

        // Which provider and office each person comes from. Firm staff have
        // no membership and come back without one.
        $offices = CompanyMember::query()
            ->active()
            ->whereIn('user_id', $assignments->pluck('user_id')->all())
            ->with(['company:id,name', 'location:id,name,kind'])
            ->get()
            ->keyBy('user_id');

        return $assignments
            ->map(function (ClientAssignment $a) use ($offices) {
                $member = $offices->get($a->user_id);

                return $a->toRecord() + [
                    'companyName' => $member?->company?->name,
                    'locationName' => $member?->location?->name,
                    'locationKind' => $member?->location?->kind,
                ];
            })
            ->values()->all();
    }

    /** Assignments that have ended, who used to look after this client. */
    private function presentHistory(Client $client): array
    {
        return ClientAssignment::where('client_id', $client->id)
            ->where('status', ClientAssignment::STATUS_ENDED)
            ->with(['user', 'assigner'])
            ->latest('ended_at')
            ->limit(20)
            ->get()
            ->map(fn (ClientAssignment $a) => $a->toRecord())
            ->values()->all();
    }

    /** @return array<int, array<string, string>> */
    private function roleOptions(): array
    {
        return collect(ClientAssignment::ROLES)
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values()->all();
    }

    /**
     * Staff who could be assigned, everyone internal who does not already
     * hold a live assignment on this client.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * Who may still be added to this client.
     *
     * Three exclusions, each for a different reason:
     *
     *  - anyone already assigned, or the list offers work that is done;
     *  - administrators, who reach every client already (see
     *    ClientAssignmentController::mine), an assignment row would grant
     *    nothing and imply they had been singled out for this one;
     *  - whoever created the client, who is its default assignee. Offering
     *    John a chance to assign John is the interface asking a question it
     *    already knows the answer to.
     */
    private function assignableStaff(?Client $client = null): array
    {
        $taken = $client
            ? ClientAssignment::live()->where('client_id', $client->id)->pluck('user_id')->all()
            : [];

        if ($client?->created_by) {
            $taken[] = (int) $client->created_by;
        }

        $staff = User::whereIn('account_type', Role::OFFICERS)
            ->where('status', 'approved')
            ->whereNotIn('id', $taken)
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'avatar' => $u->photoUrl(),
                'accountType' => $u->account_type,
                'personRole' => $u->roleName(),
            ])->values()->all();

        return array_merge($this->assignableProviderContacts($client, $taken), $staff);
    }

    /**
     * Contacts of the service provider that filed this client's application.
     *
     * The Assigned picker is how someone is put on the file. The people
     * responsible inside the firm are that provider's own contacts, not
     * every contact in the portal.
     *
     * @param  list<int>  $taken
     * @return list<array<string, mixed>>
     */
    private function assignableProviderContacts(?Client $client, array $taken): array
    {
        if ($client === null) {
            return [];
        }

        $application = $client->cipApplications()->with('provider')->latest('id')->first();

        if ($application === null) {
            return [];
        }

        return CipAssignments::assignableContacts($application)
            ->reject(fn (User $u) => in_array($u->id, $taken, true))
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'avatar' => $u->photoUrl(),
                'accountType' => $u->account_type,
                'personRole' => Role::isServiceProviderAdmin($u)
                    ? 'Service Provider admin'
                    : 'Service provider contact',
                'role' => CipAssignments::SERVICE_PROVIDER_CONTACT,
            ])->values()->all();
    }

    private function authorizeStaff(Request $request): void
    {
        abort_unless(Role::can($request->user(), 'clients.view'), 403, 'Staff only.');
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless(Role::can($request->user(), 'clients.assign'), 403, 'Only administrators can manage assignments.');
    }
}
