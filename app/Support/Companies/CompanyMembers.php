<?php

namespace App\Support\Companies;

use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\Invitation;
use App\Models\User;
use App\Support\Access\AccessSync;
use App\Support\Access\Role;
use App\Support\Activity\ActivityLogger;
use App\Support\Cip\Pages;
use App\Support\Clients\ClientDirectory;
use App\Support\Invitations\Invitations;
use App\Support\People\PersonName;
use App\Support\Mail\Deliveries;
use App\Support\Mail\Postcards;
use App\Support\Messaging\ClientConversations;
use App\Support\Notifications\Notifier;
use App\Support\Realtime\Live;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adding people to a company account, inviting them, and taking access away.
 *
 * A member row is created first and the invitation second, so the company can
 * be set up in full before anyone is emailed, and so an administrator can see
 * who is *meant* to have access, not only who has accepted.
 */
final class CompanyMembers
{
    /**
     * Add someone to a company. Links an existing account when the address
     * already has one, so nobody ends up with two.
     *
     * @param  array<string, mixed>  $attrs
     */
    public static function add(Company $company, array $attrs, User $by, bool $notify = true): CompanyMember
    {
        $rawEmail = isset($attrs['email']) ? trim((string) $attrs['email']) : '';
        $email = $rawEmail !== '' ? Str::lower($rawEmail) : null;
        $role = $attrs['role'] ?? CompanyRoles::MEMBER;
        $postedName = isset($attrs['name']) ? trim((string) $attrs['name']) : '';

        $existingUser = $email
            ? User::query()->whereRaw('LOWER(email) = ?', [$email])->first()
            : null;
        // A transfer hands over the login it already has. The address on the
        // contact can differ from the account, and looking up by address
        // alone used to miss it and file the person with no account.
        if (! $existingUser && ! empty($attrs['user_id'])) {
            $existingUser = User::query()->find($attrs['user_id']);
            if ($existingUser && ! $email) {
                $email = Str::lower((string) $existingUser->email);
            }
        }

        // Re-adding somebody who was removed revives their row rather than
        // stacking a second membership. With no address and no login there
        // is nothing to match on: an empty lookup used to take the firm's
        // newest member and write this person over them.
        $member = null;
        if ($existingUser || $email) {
            $member = CompanyMember::where('company_id', $company->id)
                ->where(function ($q) use ($email, $existingUser) {
                    if ($existingUser) {
                        $q->orWhere('user_id', $existingUser->id);
                    }
                    if ($email) {
                        $q->orWhereRaw('LOWER(email) = ?', [$email]);
                    }
                })
                ->latest('id')
                ->first();
        }
        $member ??= new CompanyMember;

        $userId = self::liveUserId($existingUser, $member);
        $locationId = CompanyLocations::idFor(
            $company,
            isset($attrs['location_uid']) ? (string) $attrs['location_uid'] : null,
        );
        $name = $postedName !== '' ? $postedName : ($member->name ?: $existingUser?->name);

        $member->forceFill(array_merge([
            'company_id' => $company->id,
            'location_id' => $locationId,
            'user_id' => $userId,
            'client_id' => $attrs['client_id'] ?? $member->client_id,
            'name' => $name,
            'email' => $email ?? $member->email,
            'job_title' => $attrs['job_title'] ?? $member->job_title,
            'role' => $role,
            'is_primary' => (bool) ($attrs['is_primary'] ?? $member->is_primary ?? false),
            // An account that already exists is active straight away; anyone
            // else stays `invited` until they accept. A Recycle Bin or purged
            // login is not an account.
            'status' => $userId
                ? CompanyMember::STATUS_ACTIVE
                : CompanyMember::STATUS_INVITED,
            'added_by' => $member->added_by ?? $by->id,
            'removed_at' => null,
            'removed_by' => null,
        ], CompanyRoles::resolve($role, $attrs)))->save();

        if ($member->is_primary) {
            self::makePrimary($company, $member);
        }

        if ($userId && ($linked = User::find($userId))) {
            ContactIdentity::relink($member, $linked);
        }

        ActivityLogger::log([
            'actor' => $by,
            'type' => 'company.member_added',
            'module' => 'clients',
            'description' => $by->name.' added '.$member->displayName().' to '.$company->name
                .' as '.$member->roleLabel(),
            'subject' => $company,
            'metadata' => ['companyUid' => $company->uid, 'role' => $member->role],
        ]);

        $member->unsetRelation('user');
        if ($member->user) {
            if ($notify) {
                self::mailAdded($company, $member, $by);
            }
            ClientConversations::attachLogin($member->user);
        }

        // Portal access is a contact at the firm: Provider users reads the
        // company people list, which is clients — not memberships alone.
        // A contact is not an applicant, so this does not file a folder
        // under Citizenship Applications.
        self::ensureContact($member->fresh() ?? $member, $by);

        return $member->fresh();
    }

    /**
     * Make sure a company member is also a contact row on that company.
     *
     * The Provider contacts tab (and the firm card's contacts list) draw from
     * `clients` attached to the company. Membership alone used to grant sign-in
     * without a contact, so people with portal access were invisible there.
     */
    public static function ensureContact(CompanyMember $member, ?User $by = null): ?Client
    {
        $company = $member->relationLoaded('company')
            ? $member->company
            : Company::query()->find($member->company_id);

        if ($company === null) {
            return null;
        }

        $email = $member->displayEmail();
        $emailKey = $email ? Str::lower($email) : null;
        $userId = $member->hasLiveAccount() ? $member->user_id : null;

        $client = null;
        if ($member->client_id) {
            $client = Client::query()->find($member->client_id);
        }

        if ($client === null && $userId) {
            $client = Client::query()
                ->where('user_id', $userId)
                ->where(function ($q) use ($company) {
                    $q->where('company_id', $company->id)->orWhereNull('company_id');
                })
                ->orderByRaw('CASE WHEN company_id = ? THEN 0 ELSE 1 END', [$company->id])
                ->orderBy('id')
                ->first();
        }

        if ($client === null && $emailKey) {
            $client = Client::query()
                ->where('company_id', $company->id)
                ->whereRaw('LOWER(email) = ?', [$emailKey])
                ->orderBy('id')
                ->first();
        }

        $created = false;
        if ($client === null) {
            $name = $member->displayName();
            $parts = PersonName::split($name, $email);
            if (PersonName::looksLikeEmail($name) && $parts['first'] !== '') {
                $name = trim(implode(' ', array_filter([$parts['first'], $parts['middle'], $parts['last']])));
            }
            $uidBase = Str::slug($name) ?: ($emailKey ? Str::slug(Str::before($emailKey, '@')) : 'contact');
            $uid = self::uniqueClientUid($uidBase !== '' ? $uidBase : 'contact');
            $first = $parts['first'] !== '' ? $parts['first'] : $name;
            $last = $parts['last'];

            $client = Client::create([
                'uid' => $uid,
                'name' => $name,
                'client_type' => 'private',
                'company_id' => $company->id,
                'company' => $company->name,
                'referral_type' => Client::REFERRAL_NONE,
                'email' => $email,
                'user_id' => $userId,
                'initial' => mb_strtoupper(mb_substr($name, 0, 1)),
                'initial_color' => 'blue',
                'data' => [
                    'firstName' => $first,
                    'lastName' => $last,
                    'emails' => $email ? [['type' => 'work', 'value' => $email]] : [],
                    'phones' => [],
                    'addresses' => [],
                    'importantDates' => [],
                    'work' => [
                        'company' => $company->name,
                        'jobTitle' => $member->job_title,
                    ],
                ],
                'created_by' => $by?->id ?? $member->added_by,
            ]);
            $created = true;
        } else {
            $patch = [];
            if ($client->company_id !== $company->id) {
                $patch['company_id'] = $company->id;
                $patch['company'] = $company->name;
            }
            if ($userId && $client->user_id === null) {
                $patch['user_id'] = $userId;
            }
            if ($email && ! $client->email) {
                $patch['email'] = $email;
            }
            // Rows created from an invite often kept the mailbox as `name`.
            // Once we know the person, prefer their real label. An address is
            // not a label: camila.carvalho@firm.com is Camila Carvalho.
            $display = $member->displayName();
            if (PersonName::looksLikeEmail($display)) {
                $parsed = PersonName::split($display, $email);
                $human = trim(implode(' ', array_filter([$parsed['first'], $parsed['middle'], $parsed['last']])));
                if ($human !== '') {
                    $display = $human;
                }
            }
            $profile = $client->data ?? [];
            $profileFirst = is_array($profile) ? trim((string) ($profile['firstName'] ?? '')) : '';
            if (is_array($profile) && PersonName::looksLikeEmail($profileFirst)) {
                $parsed = PersonName::split($profileFirst, $email ?: $profileFirst);
                if ($parsed['first'] !== '') {
                    $profile['firstName'] = $parsed['first'];
                    if (trim((string) ($profile['lastName'] ?? '')) === '' && $parsed['last'] !== '') {
                        $profile['lastName'] = $parsed['last'];
                    }
                    $patch['data'] = $profile;
                }
            }
            $stored = trim((string) $client->name);
            $emailKeyStored = strtolower(trim((string) ($client->email ?? '')));
            if ($display !== '' && $display !== $stored
                && ($stored === '' || str_contains($stored, '@') || strtolower($stored) === $emailKeyStored)) {
                $patch['name'] = $display;
                $patch['initial'] = mb_strtoupper(mb_substr($display, 0, 1));
            }
            if ($patch !== []) {
                $client->forceFill($patch)->save();
            }
        }

        if ($member->client_id !== $client->id) {
            $member->forceFill(['client_id' => $client->id])->save();
        }

        if ($created) {
            Cache::forget('companies.directory');
            ClientDirectory::flush();
            Live::staff(Live::CLIENTS);
            Live::staff(Live::COMPANIES);
        }

        return $client->fresh();
    }

    /**
     * Backfill contact rows for everyone who already has (or is being given)
     * portal access at these firms, so the Provider contacts tab catches up.
     *
     * @param  Collection<int, Company>|iterable<int, Company>  $companies
     */
    public static function ensureContactsForCompanies(iterable $companies, ?User $by = null): void
    {
        $list = $companies instanceof Collection ? $companies : collect($companies);
        if ($list->isEmpty()) {
            return;
        }

        $companyIds = $list->pluck('id')->all();
        $members = CompanyMember::query()
            ->current()
            ->whereIn('company_id', $companyIds)
            ->with(['user:id,name,email', 'company:id,uid,name'])
            ->get();

        foreach ($members as $member) {
            self::ensureContact($member, $by);
        }

        // Directory payload may have loaded clients before the backfill.
        foreach ($list as $company) {
            $company->unsetRelation('clients');
        }
    }

    private static function uniqueClientUid(string $base): string
    {
        $base = trim($base, '-') ?: 'contact';
        $uid = $base;
        $n = 2;
        while (Client::withTrashed()->where('uid', $uid)->exists()) {
            $uid = $base.'-'.$n;
            $n++;
        }

        return $uid;
    }

    /**
     * Whether this address can receive a company invitation.
     *
     * A Recycle Bin account still occupies `users.email`, so a new signup
     * cannot take it. Sending an invite that cannot be accepted looks like
     * the mail never arrived.
     */
    public static function assertInvitable(?string $email): void
    {
        $email = $email ? Str::lower(trim($email)) : '';
        abort_if($email === '', 422, 'Add an email address before inviting them.');

        abort_if(
            User::onlyTrashed()->where('email', $email)->exists(),
            422,
            'This address belongs to a deleted account. Restore it from the Recycle Bin first.',
        );
    }

    /**
     * Invite a member who has no account yet.
     */
    public static function invite(Company $company, CompanyMember $member, User $by): Invitation
    {
        $email = $member->displayEmail();
        abort_if(! $email, 422, 'Add an email address before inviting them.');
        abort_if($member->hasLiveAccount(), 422, 'This person already has portal access.');
        self::assertInvitable($email);

        // Invitation acceptance links the login onto the contact row.
        self::ensureContact($member, $by);
        $member = $member->fresh(['location']) ?? $member;
        $office = $member->location?->name;

        [$invitation] = Invitations::issue([
            'type' => Invitation::TYPE_COMPANY_MEMBER,
            'email' => $email,
            'name' => $member->name,
            'client_id' => $member->client_id,
            'company_id' => $company->id,
            'role' => 'Client',
            'access' => [
                'companyRole' => $member->roleLabel(),
                'companyMemberUuid' => $member->uuid,
                'office' => $office,
            ],
            'invited_by' => $by->id,
        ]);

        Invitations::send($invitation);
        $invitation = $invitation->fresh() ?? $invitation;

        abort_if(
            $invitation->status === Invitation::STATUS_FAILED,
            422,
            $invitation->last_error ?: 'The invitation email could not be sent.',
        );

        ActivityLogger::log([
            'actor' => $by,
            'type' => 'company.member_invited',
            'module' => 'clients',
            'description' => $by->name.' invited '.$email.' to '.$company->name,
            'subject' => $company,
            'metadata' => ['companyUid' => $company->uid, 'invitationId' => $invitation->uuid],
        ]);

        return $invitation;
    }

    /**
     * Attach an accepted invitation to its company membership. Called from the
     * invitation flow, which is the only thing that knows the account is real.
     */
    public static function linkAcceptedUser(Invitation $invitation, User $user): void
    {
        if ($invitation->type !== Invitation::TYPE_COMPANY_MEMBER || ! $invitation->company_id) {
            return;
        }

        $member = CompanyMember::where('company_id', $invitation->company_id)
            ->where(function ($q) use ($invitation) {
                $q->where('uuid', $invitation->access['companyMemberUuid'] ?? '')
                    ->orWhereRaw('LOWER(email) = ?', [Str::lower($invitation->email)]);
            })
            ->first();

        if (! $member) {
            return;
        }

        $member->forceFill([
            'user_id' => $user->id,
            'status' => CompanyMember::STATUS_ACTIVE,
            'name' => $user->name ?: $member->name,
            'email' => $member->email ?: $user->email,
        ])->save();

        ContactIdentity::relink($member, $user);
        self::ensureContact($member->fresh() ?? $member);

        ClientConversations::attachLogin($user);
    }

    /** Change a member's role, reseeding their permissions from it. */
    public static function changeRole(Company $company, CompanyMember $member, string $role, User $by, array $overrides = []): CompanyMember
    {
        $was = $member->role;

        $member->forceFill(array_merge(
            ['role' => $role],
            CompanyRoles::resolve($role, $overrides),
        ))->save();

        ActivityLogger::log([
            'actor' => $by,
            'type' => 'company.role_changed',
            'module' => 'clients',
            'description' => $by->name.' changed '.$member->displayName().' at '.$company->name
                .' to '.$member->roleLabel(),
            'subject' => $company,
            'old' => ['role' => $was],
            'new' => ['role' => $role],
        ]);

        if ($member->user) {
            Notifier::send([
                'user' => $member->user,
                'actor' => $by,
                'type' => 'company.role_changed',
                'title' => 'Your role at '.$company->name.' changed',
                'message' => 'You are now '.$member->roleLabel().'.',
                'subject' => $company,
            ]);
        }

        return $member->fresh();
    }

    /**
     * Take a member's access away.
     *
     * A member who held an account keeps their row as a record — provider
     * history binds to it. An invite that never became an account has no
     * history worth keeping: the row goes entirely and its invitation is
     * cancelled, so re-entering the same address later starts clean instead
     * of reviving a stale name.
     */
    /**
     * Removed from their only firm, an outside account is suspended
     * (the firm's call, 2026-12-03): a provider admin taking somebody off is
     * the account being retired, and it should stop signing in, not linger
     * as an active account in the firm's Users list. The account and its
     * history stay; an administrator can reactivate it from Users.
     *
     * Not firm staff, whose accounts are the firm's own, and not anybody who
     * still belongs to another firm.
     */
    private static function wouldSuspend(User $user): bool
    {
        return ! Role::isStaff($user)
            && $user->status !== User::STATUS_SUSPENDED
            && ! CompanyMember::query()->active()->where('user_id', $user->id)->exists()
            // Somebody who is also an applicant with a file of their own keeps it
            // (every contact has a hub record; only an application makes it theirs).
            && ! Client::query()->where('user_id', $user->id)->has('cipApplications')->exists();
    }

    private static function suspendNow(User $user, Company $company, User $by): void
    {
        $user->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        AccessSync::userSuspended($user, $by);

        ActivityLogger::log([
            'actor' => $by,
            'type' => 'account.suspended',
            'module' => 'users',
            'description' => $user->name.' was suspended on being removed from '.$company->name,
            'subject' => $user,
        ]);

        Live::staffAnd(Live::USERS, [$user->id]);

        // The firm's administrators are told: an account was retired by a
        // provider, and they are the ones who can bring it back.
        User::query()
            ->where('account_type', 'Administrator')
            ->where('status', 'approved')
            ->get()
            ->each(fn (User $admin) => Notifier::send([
                'user' => $admin,
                'actor' => $by,
                'type' => 'account.suspended_by_provider',
                'title' => $user->name.'’s account was suspended',
                'message' => $by->name.' removed '.$user->name.' from '.$company->name
                    .', their only firm, so their account was suspended. Reactivate it from Users if that was a mistake.',
                'action_url' => '/users',
                'subject' => $user,
                'email' => true,
            ]));
    }

    public static function remove(Company $company, CompanyMember $member, User $by, bool $notify = true, bool $suspend = true): CompanyMember
    {
        if (! $member->user_id) {
            Invitation::query()
                ->where('type', Invitation::TYPE_COMPANY_MEMBER)
                ->where('company_id', $company->id)
                ->whereRaw('LOWER(email) = ?', [Str::lower((string) $member->displayEmail())])
                ->whereIn('status', Invitation::LIVE_STATUSES)
                ->get()
                ->each(fn (Invitation $invitation) => Invitations::cancel($invitation, $by));

            ActivityLogger::log([
                'actor' => $by,
                'type' => 'company.member_removed',
                'module' => 'clients',
                'description' => $by->name.' removed '.$member->displayName().' from '.$company->name,
                'subject' => $company,
                'metadata' => ['companyUid' => $company->uid],
            ]);

            $member->delete();

            return $member;
        }

        $member->forceFill([
            'status' => CompanyMember::STATUS_REMOVED,
            'is_primary' => false,
            'removed_at' => now(),
            'removed_by' => $by->id,
        ])->save();

        ActivityLogger::log([
            'actor' => $by,
            'type' => 'company.member_removed',
            'module' => 'clients',
            'description' => $by->name.' removed '.$member->displayName().' from '.$company->name,
            'subject' => $company,
            'metadata' => ['companyUid' => $company->uid],
        ]);

        // A merge moves people across firms; only a real removal retires them.
        $suspending = $member->user && $suspend && self::wouldSuspend($member->user);

        if ($member->user && $notify) {
            self::mailRemoved($company, $member, $by, $suspending);
        }

        if ($suspending) {
            self::suspendNow($member->user, $company, $by);
        }

        return $member->fresh();
    }

    /**
     * Move a provider contact onto a different service provider.
     *
     * The contact row is what Provider contacts lists. Portal access is a
     * membership of that same firm, so it goes with them, and so does an
     * invitation that has not been accepted yet. Nothing is emailed: this is
     * how a contact filed on the wrong firm is put on the right one, and they
     * should not hear that they joined a firm they were never meant to be at.
     */
    public static function transferContact(Client $client, Company $from, Company $to, User $by): Client
    {
        abort_unless(
            (int) $client->company_id === (int) $from->id,
            422,
            'This contact is not at that service provider.',
        );
        abort_if(
            (int) $from->id === (int) $to->id,
            422,
            'This contact is already at that service provider.',
        );
        abort_if($to->isArchived(), 422, 'That service provider is archived.');
        abort_if(
            $client->cipApplications()->exists(),
            422,
            'This person has a citizenship application. Change the service provider on the application instead.',
        );

        $client = DB::transaction(function () use ($client, $from, $to, $by) {
            $fill = [
                'company_id' => $to->id,
                'company' => $to->name,
            ];
            // Only a profile we can read is updated. Replacing anything else
            // with a fresh array wiped the person's name, email and the rest
            // of the account down to the company line.
            $data = $client->data;
            if (is_array($data)) {
                $work = is_array($data['work'] ?? null) ? $data['work'] : [];
                $work['company'] = $to->name;
                $data['work'] = $work;
                $fill['data'] = $data;
            }

            $client->forceFill($fill)->save();

            self::moveMemberships($client, $from, $to, $by);

            ActivityLogger::log([
                'actor' => $by,
                'type' => 'company.contact_transferred',
                'module' => 'clients',
                'description' => $by->name.' moved '.$client->contactDisplayName().' from '.$from->name.' to '.$to->name,
                'subject' => $client,
                'old' => ['companyUid' => $from->uid, 'company' => $from->name],
                'new' => ['companyUid' => $to->uid, 'company' => $to->name],
            ]);

            return $client->fresh() ?? $client;
        });

        Cache::forget('companies.directory');
        ClientDirectory::flush();
        Live::staff(Live::CLIENTS);
        Live::staff(Live::COMPANIES);

        return $client;
    }

    /**
     * Portal access at the firm this contact is leaving, handed to the firm
     * they are joining. A login keeps its old row as history. An invite that
     * never became an account is retargeted first, so accepting the link they
     * already have puts them on the right firm.
     */
    private static function moveMemberships(Client $client, Company $from, Company $to, User $by): void
    {
        $email = $client->email ? Str::lower(trim($client->email)) : null;

        $members = CompanyMember::query()
            ->current()
            ->where('company_id', $from->id)
            ->where(function ($q) use ($client, $email) {
                $q->where('client_id', $client->id);
                if ($client->user_id) {
                    $q->orWhere(function ($q) use ($client) {
                        $q->where('user_id', $client->user_id)
                            ->where(function ($q) use ($client) {
                                $q->whereNull('client_id')->orWhere('client_id', $client->id);
                            });
                    });
                }
                if ($email) {
                    $q->orWhere(function ($q) use ($email, $client) {
                        $q->whereRaw('LOWER(email) = ?', [$email])
                            ->where(function ($q) use ($client) {
                                $q->whereNull('client_id')->orWhere('client_id', $client->id);
                            });
                    });
                }
            })
            ->get();

        foreach ($members as $member) {
            $flags = [];
            foreach (CompanyRoles::ABILITIES as $ability) {
                $flags[$ability] = (bool) $member->{$ability};
            }

            $moved = self::add($to, array_merge([
                'email' => $member->email ?: ($member->displayEmail() ?: $client->email),
                'name' => $member->name ?: ($member->user?->name ?: $client->name),
                'job_title' => $member->job_title,
                'role' => $member->role ?: CompanyRoles::MEMBER,
                'client_id' => $client->id,
                'user_id' => $member->user_id,
            ], $flags), $by, notify: false);

            self::retargetInvitations($from, $to, $member, $moved, $client);

            if ((int) $moved->id !== (int) $member->id) {
                self::remove($from, $member, $by, notify: false);
            }
        }
    }

    /**
     * Point a still-open invitation at the membership on the new firm.
     *
     * Done before the old membership is removed: removing somebody who never
     * signed in cancels the invitation that is still addressed to that firm.
     */
    private static function retargetInvitations(
        Company $from,
        Company $to,
        CompanyMember $leaving,
        CompanyMember $moved,
        Client $client,
    ): void {
        $emails = array_values(array_unique(array_filter([
            Str::lower(trim((string) $leaving->email)),
            Str::lower(trim((string) $leaving->displayEmail())),
            Str::lower(trim((string) $client->email)),
        ])));

        Invitation::query()
            ->where('type', Invitation::TYPE_COMPANY_MEMBER)
            ->where('company_id', $from->id)
            ->whereIn('status', Invitation::LIVE_STATUSES)
            ->where(function ($q) use ($emails, $client, $leaving) {
                $q->where('client_id', $client->id)
                    ->orWhere('access->companyMemberUuid', $leaving->uuid);
                foreach ($emails as $email) {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }
            })
            ->get()
            ->each(function (Invitation $invitation) use ($to, $moved, $client) {
                $access = $invitation->access ?? [];
                $access['companyMemberUuid'] = $moved->uuid;
                $invitation->forceFill([
                    'company_id' => $to->id,
                    'client_id' => $client->id,
                    'access' => $access,
                ])->save();
            });
    }

    /**
     * Place an existing account at a CIP service provider firm.
     *
     * One firm at a time: they leave any other provider firm without the
     * generic removed notice, and the dedicated added or switched postcard
     * is what they receive — never the company-member copy, and never a
     * combined "added or switched" letter.
     */
    public static function assignToProvider(Company $company, User $user, User $by, bool $asAdmin): void
    {
        $previous = CompanyMember::query()
            ->active()
            ->where('user_id', $user->id)
            ->whereHas(
                'company.cipProvider',
                fn ($q) => $q->where('active', true)->whereNotNull('company_id'),
            )
            ->with('company:id,uid,name')
            ->get();

        $alreadyHere = $previous->first(fn (CompanyMember $member) => $member->company_id === $company->id);
        $leaving = $previous->filter(fn (CompanyMember $member) => $member->company_id !== $company->id);

        // Leave and arrive together. Removing first and then failing to add
        // used to leave the account on no firm at all.
        DB::transaction(function () use ($leaving, $alreadyHere, $company, $user, $by) {
            foreach ($leaving as $member) {
                $from = $member->company ?? Company::query()->find($member->company_id);
                if ($from) {
                    self::remove($from, $member, $by, notify: false);
                }
            }

            if (! $alreadyHere) {
                self::add($company, [
                    'email' => $user->email,
                    'name' => $user->name,
                    'user_id' => $user->id,
                    'role' => CompanyRoles::MEMBER,
                ], $by, notify: false);
            }
        });

        $switched = $leaving->isNotEmpty();
        if (! $switched && $alreadyHere) {
            return;
        }

        $previousCompany = $leaving
            ->map(fn (CompanyMember $member) => $member->company?->name)
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        self::mailProviderAssigned(
            $company,
            $user,
            $by,
            $asAdmin,
            $switched,
            $previousCompany !== '' ? $previousCompany : null,
        );
    }

    /**
     * A Service Provider admin adding an existing portal account at their
     * firm. Same added-as-contact letter as the Users-page assignment, never
     * the generic company-member copy.
     */
    public static function notifyProviderContactAdded(Company $company, CompanyMember $member, User $by): void
    {
        $user = $member->user;
        if (! $user) {
            return;
        }

        self::mailProviderAssigned($company, $user, $by, asAdmin: false, switched: false, previousCompany: null);
    }

    /** Exactly one primary contact per company. */
    public static function makePrimary(Company $company, CompanyMember $member): void
    {
        CompanyMember::where('company_id', $company->id)
            ->where('id', '!=', $member->id)
            ->update(['is_primary' => false]);

        if (! $member->is_primary) {
            $member->forceFill(['is_primary' => true])->save();
        }
    }

    /**
     * Turn a client-hub contact into a company member, so staff do not retype
     * details the client record already holds.
     */
    public static function fromClient(Company $company, Client $client, string $role, User $by): CompanyMember
    {
        return self::add($company, [
            'client_id' => $client->id,
            'name' => $client->name,
            'email' => $client->email,
            'role' => $role,
        ], $by);
    }

    /**
     * Keep the Access row when a login is purged. The membership used to
     * cascade away with the user, so staff had to retype the address to invite
     * them as a new account.
     *
     * What it must not do is hand the company back. Access that had already
     * been taken away — including the removal `AccessSync` performs when the
     * account is moved to the Recycle Bin — stays taken away, so emptying the
     * bin cannot resurrect somebody in the Access list as freshly invited.
     */
    public static function parkForPurgedLogin(User $user): void
    {
        CompanyMember::where('user_id', $user->id)->get()->each(function (CompanyMember $member) use ($user) {
            $member->forceFill([
                'user_id' => null,
                'status' => $member->isRemoved()
                    ? CompanyMember::STATUS_REMOVED
                    : CompanyMember::STATUS_INVITED,
                'email' => $member->email ?: $user->email,
                'name' => $member->name ?: $user->name,
            ])->save();
        });
    }

    /**
     * A live login to attach, never a Recycle Bin row or a pointer at a user
     * who has already been purged.
     */
    private static function liveUserId(?User $existingUser, CompanyMember $member): ?int
    {
        if ($existingUser) {
            return $existingUser->id;
        }

        if (! $member->exists || ! $member->user_id) {
            return null;
        }

        return User::whereKey($member->user_id)->exists() ? $member->user_id : null;
    }

    /**
     * Bell + postcard when an existing account is added. The dedicated
     * postcard is the email: access changes must arrive even if the person is
     * online, and the generic notification twin was only a greeting and a
     * one-line stub.
     */
    private static function mailAdded(Company $company, CompanyMember $member, User $by): void
    {
        $user = $member->user;
        $provider = self::isProvider($company);
        $role = $member->roleLabel();
        $office = $member->location?->name;
        $at = $office ? ' at '.$office : '';

        Notifier::send([
            'user' => $user,
            'actor' => $by,
            'type' => 'company.member_added',
            'title' => 'You were added to '.$company->name,
            'message' => $provider
                ? 'You now have access to '.$company->name.'’s applications'.$at.' as '.$role.'.'
                : 'You now have access to '.$company->name.$at.' as '.$role.'.',
            'subject' => $company,
            // "Open company" means this company, not the applications list.
            'action_url' => Pages::company($company->uid),
            'email' => false,
        ]);

        if (! $user->email) {
            return;
        }

        Deliveries::send(
            Postcards::companyMemberAdded(
                $user->name ?: $member->displayName(),
                $company->name,
                self::portalUrl($company),
                $role,
                $by->name,
                $provider,
                $office,
            ),
            $user->email,
            $company,
            'companyMemberAdded',
            immediate: true,
        );
    }

    /** Bell + postcard when company access is taken away. */
    private static function mailRemoved(Company $company, CompanyMember $member, User $by, bool $suspended = false): void
    {
        $user = $member->user;
        $provider = self::isProvider($company);

        Notifier::send([
            'user' => $user,
            'actor' => $by,
            'type' => 'company.member_removed',
            'title' => 'Your access to '.$company->name.' was removed',
            'message' => $provider
                ? 'You no longer have access to '.$company->name.'’s applications through the portal.'
                : 'You no longer have access to '.$company->name.' through the portal.',
            'subject' => $company,
            'email' => false,
        ]);

        if (! $user->email) {
            return;
        }

        Deliveries::send(
            Postcards::companyMemberRemoved(
                $user->name ?: $member->displayName(),
                $company->name,
                url('/'),
                $by->name,
                $provider,
                $suspended,
            ),
            $user->email,
            $company,
            'companyMemberRemoved',
            immediate: true,
        );
    }

    /**
     * Bell + postcard when someone is placed at a service provider — from
     * the Users page, or when a Service Provider admin adds an existing
     * contact. Added and switched each have their own admin and contact
     * templates.
     */
    private static function mailProviderAssigned(
        Company $company,
        User $user,
        User $by,
        bool $asAdmin,
        bool $switched,
        ?string $previousCompany,
    ): void {
        $role = $asAdmin ? 'Service Provider admin' : 'service provider contact';
        $office = CompanyMember::query()
            ->where('company_id', $company->id)
            ->where('user_id', $user->id)
            ->with('location')
            ->first()
            ?->location
            ?->name;

        Notifier::send([
            'user' => $user,
            'actor' => $by,
            'type' => $switched ? 'company.role_changed' : 'company.member_added',
            'title' => $switched
                ? 'Your service provider was switched to '.$company->name
                : 'You were added to '.$company->name,
            'message' => $switched
                ? 'Your service provider has been switched to '.$company->name.'. You are a '.$role.' there.'
                : 'You have been added to '.$company->name.($office ? ' at '.$office : '').' as a '.$role.'.',
            'subject' => $company,
            'action_url' => Pages::company($company->uid),
            'email' => false,
        ]);

        if (! $user->email) {
            return;
        }

        Deliveries::send(
            Postcards::serviceProviderAssigned(
                $asAdmin,
                $switched,
                $user->first_name ?: $user->name,
                $company->name,
                self::portalUrl($company),
                $by->name,
                $previousCompany,
                $switched ? null : $office,
            ),
            $user->email,
            $company,
            $switched
                ? ($asAdmin ? 'serviceProviderAdminSwitched' : 'serviceProviderContactSwitched')
                : ($asAdmin ? 'serviceProviderAdminAdded' : 'serviceProviderContactAdded'),
            immediate: true,
        );
    }

    private static function isProvider(Company $company): bool
    {
        $company->loadMissing('cipProvider');

        return $company->cipProvider !== null;
    }

    private static function portalUrl(Company $company): string
    {
        return url(self::isProvider($company) ? Pages::HOME : '/');
    }
}
