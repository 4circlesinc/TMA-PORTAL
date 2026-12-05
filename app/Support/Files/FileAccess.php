<?php

namespace App\Support\Files;

use App\Models\CipDocument;
use App\Models\Client;
use App\Models\ClientAssignment;
use App\Models\CompanyMember;
use App\Models\CompanyStaffAssignment;
use App\Models\FileItem;
use App\Models\FileLibrarySetting;
use App\Models\Folder;
use App\Models\Share;
use App\Models\SharePointConnection;
use App\Models\User;
use App\Support\Access\PortalPermissions;
use App\Support\Access\Role;
use App\Support\Cip\ApplicationScope;
use App\Support\Cip\CipAccess;
use App\Support\Cip\Confirmation;
use App\Support\Cip\FolderAccess;
use App\Support\Cip\Package;
use App\Support\Cip\Tree;
use App\Support\Companies\CompanyAccess;
use App\Support\Companies\ContactIdentity;
use Illuminate\Support\Collection;

/**
 * The single server-side authorization surface for file/folder actions.
 * Every controller action runs through here, hidden buttons on the client are
 * never trusted. Access comes from ownership, the admin role, an active
 * share/assignment (directly on the item or on an ancestor folder), or, for
 * an external account, the client folders {@see FolderAccess} names.
 */
class FileAccess
{
    private const RANK = ['viewer' => 1, 'downloader' => 2, 'editor' => 3, 'full' => 4];

    /**
     * `comment` is held by every role, including viewer: if you can open a file
     * you can say something about it. Discussion is not a privileged action,
     * and withholding it from the people asked to look at something is what
     * pushes that conversation into email where nobody else can find it.
     */
    private const CAPS = [
        'viewer' => ['view', 'preview', 'comment'],
        'downloader' => ['view', 'preview', 'download', 'comment'],
        'editor' => ['view', 'preview', 'download', 'upload', 'rename', 'move', 'copy', 'comment'],
        'full' => ['view', 'preview', 'download', 'upload', 'rename', 'move', 'copy',
            'delete', 'restore', 'share', 'assign', 'link', 'comment'],
    ];

    /** Writes against a confirmed original package (section 15 / section 17). */
    private const PACKAGE_LOCKED = ['upload', 'rename', 'move', 'copy', 'delete', 'restore'];

    /**
     * Folder id => is it an application's own folder, worked out once for the
     * page being listed (Presenter::prime) so the menus do not ask per row.
     * Only the listing's Delete option reads it; can() always asks afresh.
     *
     * @var array<int, bool>
     */
    private static array $applicationFolderHint = [];

    /** @param  array<int, Folder>  $folders */
    public static function hintApplicationFolders(array $folders): void
    {
        $protected = array_flip(Tree::applicationFolderIds($folders));
        self::$applicationFolderHint = [];
        foreach ($folders as $folder) {
            self::$applicationFolderHint[$folder->id] = isset($protected[$folder->id]);
        }
    }

    public static function isAdmin(User $user): bool
    {
        return Role::isAdmin($user);
    }

    /**
     * Whether this file sits inside a personal OneDrive space.
     *
     * Used by AccessSources to decide whether to include the administrators
     * source in the "Shared with" panel. Admin access is bypassed for personal
     * drives, so the panel must not advertise it.
     */
    public static function isInPersonalDrive(FileItem $file): bool
    {
        return self::personalSpaceOwner($file->folder_id, $file->owner_id) !== null;
    }

    /** Folder flavour of {@see self::isInPersonalDrive}, same rule, same reasons. */
    public static function isPersonalSpaceFolder(Folder $folder): bool
    {
        return self::personalSpaceOwner($folder->id, $folder->owner_id) !== null;
    }

    /** Staff = internal users (never clients). Drives org/client/staff access. */
    public static function isStaff(User $user): bool
    {
        return Role::isStaff($user);
    }

    /** @var array<string, ClientAssignment|null> */
    private static array $liveAssignments = [];

    /** @var array<string, array{assignment: CompanyStaffAssignment, role: string|null}|null> */
    private static array $companyStaffRoles = [];

    /**
     * Effective role a user holds over a file (null = no access).
     *
     * Deliberately NOT memoised. A resolved role composes every rule below —
     * shares, folder grants, assignments, the org default, and the
     * personal-drive guard — so a cached ANSWER goes stale whenever any one
     * of them moves, including moves no model event can announce: a sync job
     * connecting a OneDrive, a settings toggle, an assignment lapsing by
     * date. A stale answer fails OPEN (it kept serving a colleague 'editor'
     * over a freshly connected personal drive). The row-level memos below
     * carry the query cost; recomposing from them is in-memory work.
     */
    public static function fileRole(User $user, FileItem $file): ?string
    {
        return self::computeFileRole($user, $file);
    }

    private static function computeFileRole(User $user, FileItem $file): ?string
    {
        // Checked BEFORE the admin short-circuit on purpose, see the method.
        $driveOwner = self::personalSpaceOwner($file->folder_id, $file->owner_id);
        if ($driveOwner !== null) {
            if ($driveOwner === $user->id) {
                return 'full';
            }

            /*
             * Everyone else gets EXACTLY what the owner handed out, and
             * nothing else. Not the firm-wide default, not an all-staff folder
             * grant, not administrator reach, but a share the owner chose to
             * make still works, because choosing who sees your own files is
             * the point of keeping the drive private in the first place.
             */
            $shared = [self::shareRole($user, 'file', $file->id)];
            foreach (self::chainFolders($file->folder_id) as $folder) {
                $shared[] = self::shareRole($user, 'folder', $folder->id);
            }

            return self::highest(array_filter($shared)) ?? self::cipChecklistRole($user, $file);
        }

        if (self::isAdmin($user) || $file->owner_id === $user->id) {
            return 'full';
        }

        $roles = [self::shareRole($user, 'file', $file->id)];
        foreach (self::chainFolders($file->folder_id) as $folder) {
            $roles[] = self::shareRole($user, 'folder', $folder->id);
            // The Clients container is a door into All Files, not a grant over
            // every client tree sitting under it.
            if (self::isClientsRoot($folder)) {
                continue;
            }
            $roles[] = self::systemFolderRole($user, $folder);
        }

        $roles[] = self::organizationDefaultRole($user, $file);

        return self::highest(array_filter($roles)) ?? self::cipChecklistRole($user, $file);
    }

    /**
     * Preview and download on a checklist file the reader can already open
     * the application for.
     *
     * The Documents tab and the dependant's checklist hand out the file's
     * own preview address. That address used to answer from the folder the
     * bytes happened to sit in, so a scan that was filed with no folder, or
     * that still sat in the uploader's OneDrive, came back 403 on the same
     * screen that listed it. The slot is the grant: someone who may see the
     * application may see the paper on it. Downloader, not a rewrite of
     * whatever drive the file was left in, and a file that is not a slot
     * stays exactly as private as it was.
     */
    private static function cipChecklistRole(User $user, FileItem $file): ?string
    {
        if (! CipAccess::enabled() || ! CipAccess::canReach($user)) {
            return null;
        }

        $applicationIds = CipDocument::query()
            ->where('file_id', $file->id)
            ->pluck('application_id');

        if ($applicationIds->isEmpty()) {
            return null;
        }

        $visible = ApplicationScope::query($user)
            ->whereIn('cip_applications.id', $applicationIds)
            ->exists();

        return $visible ? 'downloader' : null;
    }

    /**
     * The firm-wide default: ordinary files are visible to everyone on staff.
     *
     * The library is meant to be shared, and making every upload private until
     * somebody remembers to share it is what pushes documents back into email.
     * Administrators can turn this off in File Library settings.
     *
     * Scope, decided by the firm (2026-07-31): **everything is firm-wide**,
     * including personal staff folders and unfiled File Box uploads. Staff
     * folders are a filing convenience here, not a privacy boundary.
     *
     * Exactly TWO things are still excluded, and both are load-bearing:
     *
     *  - **Clients are never covered.** `isStaff` excludes them, so this can
     *    never widen what a client account sees.
     *  - **Anything under a client folder** stays limited to that client's
     *    assigned team. Section 2 and section 21 are explicit that client-private documents
     *    are not shared with every organization member unless chosen, and a
     *    client's contracts leaking firm-wide is a different order of mistake
     *    from a colleague seeing a draft early.
     *  - **Anything synced from a personal OneDrive.** A SharePoint library is
     *    shared by intent; somebody's OneDrive is not. It holds meeting
     *    recordings, auto-saved chat attachments and drafts they never chose to
     *    publish. The firm-wide default must never reach into one: the owner
     *    decides who sees their own files, file by file.
     */
    private static function organizationDefaultRole(User $user, FileItem $file): ?string
    {
        if (! self::isStaff($user) || ! FileLibrarySetting::defaultOrgAccess()) {
            return null;
        }

        foreach (self::chainFolders($file->folder_id) as $folder) {
            if ($folder->folder_type === Folder::TYPE_CLIENT) {
                return null;
            }

            if (self::isPersonalDriveFolder($folder)) {
                return null;
            }
        }

        return FileLibrarySetting::defaultOrgRole();
    }

    /**
     * Is this folder the root of, or inside, a synced personal OneDrive?
     *
     * Checked against the CONNECTION rather than a flag on the folder, because
     * the connection is what knows whose drive it is. A folder carries no
     * memory of where it came from, and copying that fact onto every folder at
     * import time would mean one missed write silently publishes a drive.
     */
    /**
     * Whose personal OneDrive this sits in, if it sits in one at all.
     *
     * Returns null for everything that is not inside a synced personal drive —
     * which is almost everything, and the owner's id when it is.
     *
     * This runs ahead of the administrator short-circuit, which is the whole
     * point. `isAdmin` grants 'full' over the entire library, so without this
     * every administrator could read every colleague's OneDrive: their drafts,
     * their meeting recordings, their auto-saved chat attachments. The firm's
     * rule is that a personal drive is the owner's alone (2026-08-05), and
     * "alone" has to mean alone or it means nothing.
     *
     * A leaving employee's files are still reachable, in Microsoft 365, by a
     * tenant administrator, which is where that decision belongs. It is not
     * something the portal should quietly grant.
     */
    private static function personalDriveOwner(?int $folderId): ?int
    {
        if ($folderId === null) {
            return null;
        }

        foreach (self::chainFolders($folderId) as $folder) {
            if (self::isPersonalDriveFolder($folder)) {
                return $folder->owner_id;
            }
        }

        return null;
    }

    /** folder_id => is a connected personal drive. */
    private static array $personalDrives = [];

    /**
     * Is this folder a connected personal OneDrive?
     *
     * This used to run an uncached exists() per folder per call, over a
     * thousand queries to list one folder, the largest single cost in a file
     * listing. The note that stood here said memoising it fails OPEN, and it
     * was right: a naive static let a colleague open somebody's drive, and the
     * tests caught it within minutes.
     *
     * What makes caching safe is invalidation, not avoidance. The answer only
     * changes when a connection is written, so AppServiceProvider drops this
     * whenever one is saved or deleted. A drive connected mid-request is seen
     * by the next call, not the next deploy, and the failure mode is now
     * closed rather than open, because a cleared cache re-queries.
     */
    private static function isPersonalDriveFolder(Folder $folder): bool
    {
        if (! array_key_exists($folder->id, self::$personalDrives)) {
            self::$personalDrives[$folder->id] = SharePointConnection::where('drive_kind', 'onedrive')
                ->where('folder_id', $folder->id)
                ->exists();
        }

        return self::$personalDrives[$folder->id];
    }

    /**
     * Drop every memo that answers "what may this person reach": shares,
     * memberships, the provider-firm client list, contact identities and the
     * roles resolved from them. Folder rows stay, a share does not move a
     * folder. Called whenever a share, membership, provider, client or
     * application is written, see AppServiceProvider, and by
     * {@see self::forgetFolders()}.
     */
    public static function forgetGrants(): void
    {
        self::$shareRoles = [];
        self::$userShares = [];
        self::$companyShares = [];
        self::$companyMemberships = [];
        self::$liveAssignments = [];
        self::$companyStaffRoles = [];

        FolderAccess::forget();
        ApplicationScope::forget();
        ContactIdentity::forget();
    }

    /** Called whenever a SharePoint connection changes, see AppServiceProvider. */
    public static function forgetPersonalDrives(): void
    {
        self::$personalDrives = [];
        self::$personalRootOwnerIds = null;
    }

    /**
     * Whose personal space this sits in, if anyone's.
     *
     * Two shapes of "personal OneDrive in the portal":
     *
     *  - **Folder-linked** (onedrive:connect): the drive appears as one portal
     *    folder; anything under that folder is the drive owner's alone.
     *  - **Root-mirrored** (connect via OAuth): the drive syncs into the top
     *    of its owner's own library, the connection has no portal folder. The
     *    personal space is then the owner's tree of ordinary user folders and
     *    their unfiled root files, because that tree IS the drive's mirror,
     *    and anything added to it flows back into the drive.
     *
     * Same consequence either way: owner gets full, everyone else, including
     * administrators, gets exactly what an explicit share hands out.
     */
    private static function personalSpaceOwner(?int $folderId, ?int $ownerId): ?int
    {
        $viaDrive = self::personalDriveOwner($folderId);
        if ($viaDrive !== null) {
            return $viaDrive;
        }

        if ($folderId === null) {
            return ($ownerId !== null && self::hasPersonalRootConnection($ownerId)) ? $ownerId : null;
        }

        $treeOwner = null;
        foreach (self::chainFolders($folderId) as $folder) {
            // Any system folder in the chain means this is firm structure,
            // not a personal tree.
            if ($folder->folder_type !== Folder::TYPE_USER || ! $folder->owner_id) {
                return null;
            }
            $treeOwner = (int) $folder->owner_id; // ends at the topmost ancestor
        }

        return ($treeOwner !== null && self::hasPersonalRootConnection($treeOwner)) ? $treeOwner : null;
    }

    /** Per-request cache of user ids that have a root-mirrored OneDrive. */
    private static ?array $personalRootOwnerIds = null;

    /**
     * Whether a user has a root-mirrored OneDrive connection.
     *
     * Previously ran a live DB query on every call, one per unique user id
     * encountered while walking file/folder chains, which on a busy listing
     * could mean dozens of identical queries. We now resolve the full set once
     * per request and answer from that set.
     *
     * Failure mode is identical to isPersonalDriveFolder: clearing
     * forgetPersonalDrives() drops this cache too, so a connection added or
     * removed mid-request is seen by the next call.
     */
    private static function hasPersonalRootConnection(int $userId): bool
    {
        return in_array($userId, self::personalRootOwnerIds(), true);
    }

    /** Users whose OneDrive mirrors into the root of their own library. */
    public static function personalRootOwnerIds(): array
    {
        if (self::$personalRootOwnerIds === null) {
            self::$personalRootOwnerIds = SharePointConnection::where('drive_kind', 'onedrive')
                ->whereNull('folder_id')
                ->whereNotNull('created_by')
                ->pluck('created_by')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return self::$personalRootOwnerIds;
    }

    /**
     * Effective role a user holds over a folder (null = no access).
     * Not memoised, for the same fail-open reasons as {@see self::fileRole}.
     */
    public static function folderRole(User $user, Folder $folder): ?string
    {
        return self::computeFolderRole($user, $folder);
    }

    private static function computeFolderRole(User $user, Folder $folder): ?string
    {
        $driveOwner = self::personalSpaceOwner($folder->id, $folder->owner_id);
        if ($driveOwner !== null) {
            if ($driveOwner === $user->id) {
                return 'full';
            }

            // Same rule as fileRole: only an explicit share reaches inside.
            $shared = [];
            foreach (self::chainFolders($folder->id) as $f) {
                $shared[] = self::shareRole($user, 'folder', $f->id);
            }

            return self::highest(array_filter($shared));
        }

        if (self::isAdmin($user) || $folder->owner_id === $user->id) {
            return 'full';
        }

        $roles = [];
        foreach (self::chainFolders($folder->id) as $f) {
            $roles[] = self::shareRole($user, 'folder', $f->id);
            if (self::isClientsRoot($f) && $f->id !== $folder->id) {
                continue;
            }
            $roles[] = self::systemFolderRole($user, $f);
        }

        return self::highest(array_filter($roles));
    }

    /**
     * Access a folder's kind grants directly - independent of shares.
     * Organization folders open to all staff, a staff member's own personal
     * folder, a client folder for the staff assigned to that client, and a
     * client folder sitting on a CIP application the reader may already see.
     * External accounts match none of the staff rules: a provider contact
     * reaches a client folder when their firm filed it, see {@see FolderAccess}.
     */
    private static function systemFolderRole(User $user, Folder $folder): ?string
    {
        if ($folder->folder_type === Folder::TYPE_ORGANIZATION
            && $folder->audience === 'all_staff'
            && self::isStaff($user)) {
            // A personal drive is never firm-wide, whatever it is typed as.
            // The connect flow no longer types one this way, but this is the
            // grant that would publish a whole OneDrive to every colleague, so
            // it does not rely on that alone.
            return self::isPersonalDriveFolder($folder) ? null : ($folder->audience_role ?: 'viewer');
        }

        if ($folder->folder_type === Folder::TYPE_STAFF
            && $folder->subject_user_id === $user->id) {
            return 'full';
        }

        if ($folder->folder_type === Folder::TYPE_CLIENT && $folder->client_id !== null) {
            if (self::isStaff($user)) {
                // Ended assignments are kept as history, so this must ask for the
                // live one, without the scope an expired row could be picked up
                // and hand back access that was taken away.
                $assignment = self::liveClientAssignment($user, (int) $folder->client_id);

                // Staff assigned to the whole company reach the folders of the
                // contacts beneath it, when their assignment says it should.
                // Officers also read the folder of a CIP application they may
                // see: the caseload is firm-wide, and the Documents tab is
                // the filing, not a second permission.
                return self::highest(array_filter([
                    $assignment?->fileRole(),
                    self::companyStaffRole($user, $folder->client_id),
                    self::cipApplicationFolderRole($user, (int) $folder->client_id),
                ]));
            }

            return FolderAccess::folderRole($user, $folder);
        }

        // The Clients library root, so All Files has somewhere to land.
        // Viewer only: they may open it, they may not file next to every
        // client. Staff Files stays closed. Children are still filtered by
        // the TYPE_CLIENT rules above, so another firm's folders stay hidden.
        if (self::isClientsRoot($folder) && ! self::isStaff($user) && CipAccess::canReach($user)) {
            return 'viewer';
        }

        return null;
    }

    /** The firm-wide Clients container, not a person folder and not Staff Files. */
    public static function isClientsRoot(Folder $folder): bool
    {
        return $folder->folder_type === Folder::TYPE_ROOT
            && $folder->parent_id === null
            && in_array($folder->name, FolderProvisioner::clientsRootNames(), true);
    }

    /**
     * Folder ids a user can see at the top level through system rules (not
     * shares or ownership): organization folders open to all staff, their own
     * staff folder, and their assigned client folders. External accounts see
     * the client folders {@see FolderAccess} names, nothing else.
     */
    public static function systemVisibleFolderIds(User $user): array
    {
        if (! self::isStaff($user)) {
            $reachable = FolderAccess::clientIdsFor($user);

            if ($reachable === []) {
                return [];
            }

            $drawers = FolderAccess::drawerIdsFor($user);

            return Folder::where('folder_type', Folder::TYPE_CLIENT)
                ->whereIn('client_id', $reachable)
                ->when($drawers !== [], fn ($q) => $q->whereNotIn('id', $drawers))
                ->pluck('id')->all();
        }

        $orgIds = Folder::where('folder_type', Folder::TYPE_ORGANIZATION)
            ->where('audience', 'all_staff')
            ->pluck('id')->all();

        $staffIds = Folder::where('folder_type', Folder::TYPE_STAFF)
            ->where('subject_user_id', $user->id)
            ->pluck('id')->all();

        // Directly assigned clients, plus the ones reached through a company
        // assignment that covers the contacts beneath it, plus every client
        // sitting on a CIP application this account may already see.
        $reachable = array_unique(array_merge(
            ClientAssignment::live()->where('user_id', $user->id)->pluck('client_id')->all(),
            CompanyAccess::clientIdsThroughCompanies($user),
            ApplicationScope::visibleClientIds($user),
        ));

        $clientIds = Folder::where('folder_type', Folder::TYPE_CLIENT)
            ->whereIn('client_id', $reachable)
            ->pluck('id')->all();

        return array_values(array_unique([...$orgIds, ...$staffIds, ...$clientIds]));
    }

    /**
     * The role a staff member holds over a client's folder because they are
     * assigned to the company that client belongs to.
     */
    private static function liveClientAssignment(User $user, int $clientId): ?ClientAssignment
    {
        $key = $user->id.'|'.$clientId;
        if (! array_key_exists($key, self::$liveAssignments)) {
            self::$liveAssignments[$key] = ClientAssignment::live()
                ->where('client_id', $clientId)
                ->where('user_id', $user->id)
                ->first();
        }

        // The ROW is cached; liveness is a clock test, re-asked on every
        // read. An assignment that ends by date must stop granting on its
        // own — no write fires when time passes, so no event can clear this.
        $assignment = self::$liveAssignments[$key];

        return $assignment && $assignment->isLive() ? $assignment : null;
    }

    /**
     * Download-and-read on a client folder because this account may already
     * see a CIP application for that person.
     *
     * Assignment still names who is working the file. Seeing the rest of the
     * caseload has to reach the Documents tab, or opening a colleague's
     * application would paint "folder isn’t ready" over a tree that exists.
     */
    private static function cipApplicationFolderRole(User $user, int $clientId): ?string
    {
        if (! CipAccess::enabled() || ! CipAccess::canReach($user)) {
            return null;
        }

        return in_array($clientId, ApplicationScope::visibleClientIds($user), true)
            ? 'downloader'
            : null;
    }

    private static function companyStaffRole(User $user, int $clientId): ?string
    {
        $cacheKey = $user->id.'|'.$clientId;
        if (! array_key_exists($cacheKey, self::$companyStaffRoles)) {
            self::$companyStaffRoles[$cacheKey] = self::companyStaffGrant($user, $clientId);
        }

        $grant = self::$companyStaffRoles[$cacheKey];

        // Same clock rule as liveClientAssignment: the cached row must still
        // be live now, not merely have been live when it was fetched.
        return $grant && $grant['assignment']->isLive() ? $grant['role'] : null;
    }

    /** @return array{assignment: CompanyStaffAssignment, role: string|null}|null */
    private static function companyStaffGrant(User $user, int $clientId): ?array
    {
        if (! self::isStaff($user)) {
            return null;
        }

        $companyId = Client::whereKey($clientId)->value('company_id');

        if (! $companyId) {
            return null;
        }

        $assignment = CompanyStaffAssignment::live()
            ->where('company_id', $companyId)
            ->where('user_id', $user->id)
            ->first();

        // An assignment scoped to the company alone stops at the company's own
        // files, it is not a way to read every contact's folder.
        if (! $assignment || ! $assignment->reachesClients()) {
            return null;
        }

        if (! $assignment->reachesFutureClients()) {
            $addedAt = Client::whereKey($clientId)->value('created_at');
            if ($addedAt !== null && $addedAt > $assignment->created_at) {
                return null;
            }
        }

        return ['assignment' => $assignment, 'role' => $assignment->fileRole()];
    }

    public static function can(User $user, string $ability, FileItem|Folder $item): bool
    {
        $role = $item instanceof FileItem
            ? self::fileRole($user, $item)
            : self::folderRole($user, $item);

        if ($role === null) {
            return false;
        }

        if (! self::roleGrants($role, $ability, $item)) {
            return false;
        }

        /*
         * Section 17: a confirmed original package is view-only.
         *
         * Checked after the role (so view/download/comment still pass) and
         * after the admin/owner short-circuit inside fileRole()/folderRole()
         * (so neither full rights nor owning the bytes can rewrite a package
         * the Unit is about to be handed). Person folders freeze; Additional
         * Documents does not. View, preview, download and comment stay.
         */
        if (in_array($ability, self::PACKAGE_LOCKED, true)) {
            $frozen = $item instanceof FileItem
                ? Package::locksFile($item)
                : Package::locksFolder($item);

            if ($frozen) {
                return false;
            }
        }

        // An application's own folders are never deleted from the library,
        // by anyone: the application would be left with nowhere to file.
        if ($ability === 'delete' && $item instanceof Folder && Tree::isApplicationFolder($item)) {
            return false;
        }

        /*
         * Renaming a firm-level container — a library root, an organization
         * folder, a client or staff main folder; anything that is not a
         * personal TYPE_USER folder — is an administrator's call, the same
         * split colour() and icon() already draw: those names are the firm's
         * navigation, not a personal label.
         */
        if ($ability === 'rename' && $item instanceof Folder
            && $item->folder_type !== Folder::TYPE_USER
            && ! self::isAdmin($user)) {
            return false;
        }

        /* A client's right to re-share is the firm's to decide, not the item
           role's, an owner or editor role says what they may do with the
           file, not who else may end up holding it. Settings > Advanced
           Preferences > Permissions turns this on; it is off by default, so a
           client sharing onward is something a firm opts into. Every share
           path in the portal reaches this method, which is why the rule lives
           here rather than in each controller. */
        if ($ability === 'share' && Role::isClient($user) && ! PortalPermissions::allowsClientSharing()) {
            return false;
        }

        /*
         * A client's records are not assigned file by file.
         *
         * Who works on a client is a client assignment. ClientAssignment,
         * with a job role and an end date, kept in step by AccessSync, and
         * everything under that client's folder follows from it. A share
         * bolted onto one document would be a second, invisible door: nothing
         * closes it when the assignment ends, it appears in no client's
         * assigned-staff list, and it says the person works on that file
         * rather than that client, which is not a thing the firm tracks.
         *
         * So assignment is refused on anything inside a client's tree, and
         * refused here rather than in the menu that surfaces it: the endpoint
         * is the door, and the applicant's Documents tab, the File Library and
         * anything added later all reach this method.
         *
         * The rest of the row menu is untouched. Naming a colleague in a
         * comment still lets them in ({@see AccessGrants}), that is the way
         * in for a document, and it leaves a record of who was asked and why.
         */
        if ($ability === 'assign' && self::inClientTree($item)) {
            return false;
        }

        return true;
    }

    /**
     * Listing-row permissions from one role lookup.
     *
     * The File Library used to call {@see self::can()} once per ability per
     * row. Each call re-walked the folder chain and re-queried shares, which
     * is why opening a client folder sat on a skeleton long after the root
     * listing had painted.
     *
     * @return array<string, bool>
     */
    public static function fileListingPerms(User $user, FileItem $file): array
    {
        $perms = self::listingPerms($user, $file, [
            'preview', 'download', 'upload', 'rename', 'move', 'copy', 'delete', 'share', 'assign',
        ]);
        // A review chip is a working label, not a rewrite of the file. Section 17
        // freeze blocks upload/rename/delete so the original scans stay put;
        // it must not take the status picker away.
        $perms['review'] = Role::isStaff($user) && ($perms['preview'] ?? false);
        unset($perms['upload']);

        return $perms;
    }

    /**
     * @return array<string, bool>
     */
    public static function folderListingPerms(User $user, Folder $folder): array
    {
        return self::listingPerms($user, $folder, [
            'view', 'upload', 'download', 'rename', 'move', 'copy', 'delete', 'share', 'assign',
        ]);
    }

    /**
     * @param  list<string>  $abilities
     * @return array<string, bool>
     */
    private static function listingPerms(User $user, FileItem|Folder $item, array $abilities): array
    {
        $role = $item instanceof FileItem
            ? self::fileRole($user, $item)
            : self::folderRole($user, $item);
        $caps = self::CAPS[$role] ?? [];

        $frozen = false;
        foreach (self::PACKAGE_LOCKED as $locked) {
            if (in_array($locked, $caps, true)) {
                $frozen = $item instanceof FileItem
                    ? Package::locksFile($item)
                    : Package::locksFolder($item);
                break;
            }
        }

        $inClient = self::inClientTree($item);
        $out = [];

        foreach ($abilities as $ability) {
            if (! self::roleGrants($role, $ability, $item)) {
                $out[$ability] = false;

                continue;
            }
            if (in_array($ability, self::PACKAGE_LOCKED, true) && $frozen) {
                $out[$ability] = false;

                continue;
            }
            if ($ability === 'rename' && $item instanceof Folder
                && $item->folder_type !== Folder::TYPE_USER
                && ! self::isAdmin($user)) {
                $out[$ability] = false;

                continue;
            }
            if ($ability === 'share' && Role::isClient($user) && ! PortalPermissions::allowsClientSharing()) {
                $out[$ability] = false;

                continue;
            }
            if ($ability === 'assign' && $inClient) {
                $out[$ability] = false;

                continue;
            }
            if ($ability === 'delete' && $item instanceof Folder
                && (self::$applicationFolderHint[$item->id] ?? Tree::isApplicationFolder($item))) {
                $out[$ability] = false;

                continue;
            }
            $out[$ability] = true;
        }

        return $out;
    }

    /** Folder and its ancestors, self first, using the warmed chain cache. */
    public static function lineage(?int $folderId): Collection
    {
        return self::chainFolders($folderId);
    }

    /**
     * Whether this role grants the ability, including the Documents-tab rule:
     * anyone who can open a client's file or folder may download it.
     *
     * Viewer vs downloader is a File Library share distinction — preview
     * without taking a copy. Client records are a working folder for the
     * assigned team (and anyone else who can already open them). Withholding
     * download there is what sends the same PDF around in email. Firm-wide
     * viewer shares on ordinary library files stay preview-only.
     */
    private static function roleGrants(?string $role, string $ability, FileItem|Folder $item): bool
    {
        $caps = self::CAPS[$role] ?? [];
        if (in_array($ability, $caps, true)) {
            return true;
        }

        return $ability === 'download'
            && self::inClientTree($item)
            && (in_array('preview', $caps, true) || in_array('view', $caps, true));
    }

    /**
     * Is this item part of a client's records?
     *
     * Asked of the whole chain rather than the item's own folder. `client_id`
     * is inherited as subfolders are created (FolderProvisioner, Cip\Tree), so
     * the parent alone would usually answer it, but a folder made by hand
     * inside a client's tree carries whatever `create()` gave it, and "usually
     * inherited" is not a permission rule. The chain is already cached from
     * the role check a few lines above, so this costs no query.
     */
    private static function inClientTree(FileItem|Folder $item): bool
    {
        $folderId = $item instanceof FileItem ? $item->folder_id : $item->id;

        return self::chainFolders($folderId)->contains(fn (Folder $f) => $f->client_id !== null);
    }

    /** Abort with a clear 403 unless the user may perform the ability. */
    public static function authorize(User $user, string $ability, FileItem|Folder $item): void
    {
        abort_unless(self::can($user, $ability, $item), 403, 'Permission denied.');
    }

    /**
     * Where may this account put something?
     *
     * Uploading to the File Box (null folder) is the user's own area, so it is
     * open — except to a service-provider contact, whose entire reason to be in
     * the library is the client folders their firm filed. Anywhere else is a
     * document about somebody's citizenship application sitting outside that
     * application's file, where nobody working it will ever see it, so it is
     * refused rather than merely discouraged.
     *
     * This is the one gate every write goes through — upload, chunked upload,
     * new folder, move, copy, and a public file request — so the rule is stated
     * once here rather than at ten call sites.
     */
    public static function canUploadTo(User $user, ?Folder $folder): bool
    {
        /*
         * A file under appeal takes uploads in one drawer only. This sits
         * above the permission questions on purpose: it is not about who the
         * reader is — staff and the provider side are held to it alike —
         * but about which drawer the appeal's paper belongs in.
         */
        if (CipAccess::enabled() && ! Confirmation::appealAllowsUpload($folder)) {
            return false;
        }

        if (self::isProviderContact($user)) {
            return $folder !== null
                && self::inClientTree($folder)
                && self::can($user, 'upload', $folder);
        }

        return $folder === null ? true : self::can($user, 'upload', $folder);
    }

    /*
     * Deliberately not memoised on a static keyed by id. Ids repeat across
     * requests in a long-lived worker and across tests under RefreshDatabase,
     * so a cached "yes" for user 7 becomes a wrong answer about a different
     * user 7 later — which reads as an unexplained 403 on an ordinary upload.
     * Staff short-circuit before the query, and every caller asks once per
     * request, so there is nothing here worth caching.
     */
    private static function isProviderContact(User $user): bool
    {
        if (Role::isStaff($user) || ! CipAccess::enabled()) {
            return false;
        }

        return CipAccess::isProviderContact($user);
    }

    /** File ids shared/assigned directly to the user (for "Shared with me"). */
    public static function sharedFileIds(User $user): array
    {
        return self::activeUserShares($user, 'file')->pluck('item_id')->all();
    }

    /** Folder ids shared/assigned directly to the user. */
    public static function sharedFolderIds(User $user): array
    {
        return self::activeUserShares($user, 'folder')->pluck('item_id')->all();
    }

    private static function shareRole(User $user, string $type, int $id): ?string
    {
        $key = $user->id.'|'.$type.'|'.$id;
        if (array_key_exists($key, self::$shareRoles)) {
            return self::$shareRoles[$key];
        }

        $share = self::userShares($user, $type)[$id] ?? null;

        return self::$shareRoles[$key] = self::highest(array_filter([
            $share?->role,
            self::companyShareRole($user, $type, $id),
        ]));
    }

    /**
     * Every active share of one type held by this person, by item id.
     *
     * The old shape asked the shares table once per file and once per folder
     * in every chain it climbed — 28 round trips for a page of twenty
     * comments, each paid in full over a remote database. A person's own
     * shares are a short list; fetching them once and answering from memory
     * is what the per-key cache above was already pretending to do.
     *
     * @return array<int, Share>
     */
    private static function userShares(User $user, string $type): array
    {
        $key = $user->id.'|'.$type;

        if (! array_key_exists($key, self::$userShares)) {
            $byItem = [];
            foreach (self::activeUserShares($user, $type) as $share) {
                // First active share per item, the row the per-item query
                // used to return.
                $byItem[(int) $share->item_id] ??= $share;
            }
            self::$userShares[$key] = $byItem;
        }

        return self::$userShares[$key];
    }

    /**
     * Every active company share of one type reaching this person's firms,
     * grouped by item id. Same reasoning as {@see self::userShares()}.
     *
     * @param  Collection<int, CompanyMember>  $memberships
     * @return array<int, Collection<int, Share>>
     */
    private static function companyShares(User $user, string $type, Collection $memberships): array
    {
        $key = $user->id.'|'.$type;

        if (! array_key_exists($key, self::$companyShares)) {
            self::$companyShares[$key] = Share::where('kind', 'company')
                ->whereIn('target_company_id', $memberships->pluck('company_id'))
                ->where('item_type', $type)
                ->whereNull('revoked_at')
                ->get()
                ->filter(fn (Share $s) => $s->isActive())
                ->groupBy(fn (Share $s) => (int) $s->item_id)
                ->all();
        }

        return self::$companyShares[$key];
    }

    /**
     * Access that comes from being at a company the item was shared with.
     *
     * This is what makes company sharing worth having: one share row covers
     * everyone at the company, so joining grants access and being removed takes
     * it away with no share rows to maintain. A share may narrow itself to a
     * single company role, "Company finance contacts", via
     * `target_company_role`; null means every member.
     */
    private static function companyShareRole(User $user, string $type, int $id): ?string
    {
        $uid = (int) $user->id;
        if (! isset(self::$companyMemberships[$uid])) {
            self::$companyMemberships[$uid] = CompanyMember::active()->where('user_id', $uid)->get();
        }
        $memberships = self::$companyMemberships[$uid];

        if ($memberships->isEmpty()) {
            return null;
        }

        $shares = self::companyShares($user, $type, $memberships)[$id] ?? collect();

        $roles = [];

        foreach ($shares as $share) {
            $member = $memberships->firstWhere('company_id', $share->target_company_id);

            if (! $member) {
                continue;
            }

            // Scoped to one company role, and this person does not hold it.
            if ($share->target_company_role && $member->role !== $share->target_company_role) {
                continue;
            }

            // A company share still respects the member's own permissions: a
            // viewer does not become an editor because the folder was shared
            // with everyone.
            if (! $member->can('can_view_files')) {
                continue;
            }

            $roles[] = ($share->role === 'editor' || $share->role === 'full')
                && ! $member->can('can_upload_files')
                ? 'downloader'
                : $share->role;
        }

        return self::highest(array_filter($roles));
    }

    private static function activeUserShares(User $user, string $type)
    {
        return Share::where('kind', 'user')
            ->where('target_user_id', $user->id)
            ->where('item_type', $type)
            ->whereNull('revoked_at')
            ->get()
            ->filter(fn (Share $s) => $s->isActive())
            ->values();
    }

    /**
     * Ancestor folder ids for a folder id, self first, walking up to the root.
     *
     * Reads the same cached rows {@see self::chainFolders} walks, so a caller
     * that only wants ids does not re-query the chain a level at a time.
     *
     * @return list<int>
     */
    public static function chainIds(?int $folderId): array
    {
        return self::chainFolders($folderId)->map(fn (Folder $f) => (int) $f->id)->all();
    }

    /**
     * The folder and its ancestors as rows (self first), so callers can read
     * folder_type/audience/client_id without a query each. Cycle-safe.
     *
     * @return Collection<int, Folder>
     */
    /**
     * Folder rows already fetched, by id.
     *
     * Rows, not answers. The distinction matters: memoising *whether a folder
     * is a personal drive* fails open, because a drive connected mid-flight
     * would be read from a cache that says otherwise. A folder's own row is
     * not a permission decision, every rule above is still evaluated against
     * it on every call, and it is invalidated the moment any folder is
     * written, from the observer that already watches them.
     */
    private static array $folders = [];

    /** @var array<string, string|null> */
    private static array $shareRoles = [];

    /** @var array<string, array<int, Share>> keyed "user|type" */
    private static array $userShares = [];

    /** @var array<string, array<int, Collection>> keyed "user|type" */
    private static array $companyShares = [];

    /** @var array<int, Collection> */
    private static array $companyMemberships = [];

    /**
     * Fetch whole ancestor chains up front, one query per depth level.
     *
     * chainFolders below caches a row once it has seen it, but it can only
     * discover the next ancestor after fetching the current one, so a cold
     * cache costs one round trip per level, per chain. A listing asks about
     * dozens of chains and pays that serially: 11 folder lookups and 11
     * personal-drive checks, ~6s of a 19s response, purely in latency.
     *
     * Given the whole page's folder ids at once, the walk goes level by level
     * across every chain together, and the personal-drive flags they will all
     * be asked for resolve in one more query. Rows that do not exist are
     * cached as null so a missing parent is not re-asked either.
     *
     * @param  iterable<int|null>  $folderIds
     */
    public static function warmChains(iterable $folderIds): void
    {
        $queue = [];
        foreach ($folderIds as $id) {
            $id = (int) $id;
            if ($id && ! array_key_exists($id, self::$folders)) {
                $queue[$id] = true;
            }
        }

        $warmed = [];

        while ($queue) {
            $ids = array_keys($queue);
            $rows = Folder::withTrashed()->whereIn('id', $ids)->get();
            // Seed every id asked for as absent first; the rows that came
            // back overwrite it. Without this a folder whose parent_id points
            // nowhere would be re-queried on every chain that reaches it.
            foreach ($ids as $id) {
                self::$folders[$id] = null;
            }

            $queue = [];
            foreach ($rows as $row) {
                self::$folders[$row->id] = $row;
                $warmed[] = (int) $row->id;
                $parent = (int) $row->parent_id;
                if ($parent && ! array_key_exists($parent, self::$folders)) {
                    $queue[$parent] = true;
                }
            }
        }

        $unknown = array_values(array_filter(
            $warmed,
            fn (int $id) => ! array_key_exists($id, self::$personalDrives),
        ));

        if ($unknown === []) {
            return;
        }

        $connected = SharePointConnection::where('drive_kind', 'onedrive')
            ->whereIn('folder_id', $unknown)
            ->pluck('folder_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        foreach ($unknown as $id) {
            self::$personalDrives[$id] = $connected->has($id);
        }
    }

    /** Every caller here walks the same few chains; this fetches each once. */
    private static function chainFolders(?int $folderId): Collection
    {
        $chain = collect();
        $seen = [];

        while ($folderId !== null && ! isset($seen[$folderId])) {
            $seen[$folderId] = true;

            if (! array_key_exists($folderId, self::$folders)) {
                self::$folders[$folderId] = Folder::withTrashed()->find($folderId);
            }

            $folder = self::$folders[$folderId];
            if (! $folder) {
                break;
            }

            $chain->push($folder);
            $folderId = $folder->parent_id;
        }

        return $chain;
    }

    /**
     * Drop the folder rows.
     *
     * Called whenever a folder is created, moved, renamed or removed, a move
     * changes parent_id, which is the one field this cache is walking, so a
     * stale row would evaluate the rules against a tree that no longer exists.
     */
    public static function forgetFolders(): void
    {
        Package::forget();
        SyncScope::forget();
        self::forgetGrants();

        self::$folders = [];

        /*
         * The personal-drive answers go with them. Both caches are keyed by
         * folder id, and ids are reused, by a fresh database between tests,
         * and by any deployment restoring one. An id cached as "is a personal
         * drive" and then handed to a different folder is wrong in whichever
         * direction it lands: it denied firm-wide access to four ordinary
         * files before this line existed.
         */
        self::$personalDrives = [];
        self::$personalRootOwnerIds = null;
    }

    private static function highest(array $roles): ?string
    {
        $best = null;
        $bestRank = 0;

        foreach ($roles as $role) {
            $rank = self::RANK[$role] ?? 0;
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $best = $role;
            }
        }

        return $best;
    }
}
