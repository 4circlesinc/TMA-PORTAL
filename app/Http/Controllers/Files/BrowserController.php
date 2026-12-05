<?php

namespace App\Http\Controllers\Files;

use App\Models\CipApplication;
use App\Models\CipPerson;
use App\Models\Client;
use App\Models\FileItem;
use App\Models\Folder;
use App\Models\Share;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\Package;
use App\Support\Cip\PortalLibrary;
use App\Support\Cip\Removal;
use App\Support\Cip\Tree;
use App\Support\Files\FileAccess;
use App\Support\Files\FolderProvisioner;
use App\Support\Files\SyncScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The one listing endpoint behind every file area (All / Clients / My /
 * Shared with me / Shared folders / Favourites / File Box / Recent /
 * Recycle bin). Search, sort, filter and pagination all run in the database,
 * the browser never receives the whole table.
 */
class BrowserController extends BaseFilesController
{
    private const SECTIONS = ['all', 'my', 'shared', 'shared-folders', 'favorites', 'filebox', 'recent', 'recycle', 'clients'];

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $section = $request->query('section', 'all');
        if (! in_array($section, self::SECTIONS, true)) {
            $section = 'all';
        }

        // A leftover standalone "Clients" root still gets its rename the
        // first time anyone lists files — but the retired library is never
        // created anew: client folders live under their provider's folder in
        // the synced library (2026-08-31).
        if (Folder::whereNull('parent_id')
            ->where('folder_type', Folder::TYPE_ROOT)
            ->whereIn('name', FolderProvisioner::clientsRootNames())
            ->exists()) {
            FolderProvisioner::clientsRoot();
        }

        // A page of the folder, not the whole of it. perPage=0 used to mean
        // "everything" (capped at 100,000), which is how Clients answered with
        // 11,000 rows and never returned. The ceiling is 200, the same as an
        // explicit page; callers that still send 0 get a full page, not a hang.
        $requested = (int) $request->query('perPage', 60);
        $perPage = min(max($requested > 0 ? $requested : 200, 1), 200);
        $page = max((int) $request->query('page', 1), 1);
        $search = trim((string) $request->query('search', ''));

        // Browsing into a folder (breadcrumb navigation) is available in any
        // section; it lists that folder's children once the viewer may see it.
        $current = null;
        if ($uuid = $request->query('folder')) {
            $current = $this->findFolder($uuid);
            FileAccess::authorize($user, 'view', $current);
            Tree::healPostApprovalListing($current, $user);
            Tree::healAddOnListing($current, $user);
        }

        // Pickers ask to open on the applications library: the TMA CIP
        // Applications Portal folder, when this reader may open it.
        if (! $current && $request->query('start') === 'cip'
            && ($root = PortalLibrary::root()) && FileAccess::can($user, 'view', $root)) {
            $current = $root;
        }

        [$folderQuery, $fileQuery] = $this->queriesFor($section, $user, $current, $request);

        /*
         * An application or CIP number is every document's tag: searching
         * one finds that applicant's folder and every file filed under it,
         * however deep, instead of names at the top level. Still only what
         * this reader may see.
         */
        $numbered = $search !== '' && ! $current && in_array($section, ['all', 'clients'], true)
            ? self::clientIdsNumbered($search)
            : [];
        if ($numbered !== []) {
            $folderQuery = $this->visibleFolders($user)
                ->where('folder_type', Folder::TYPE_CLIENT)
                ->whereIn('client_id', $numbered);
            $fileQuery = $this->visibleFiles($user)
                ->whereIn('folder_id', Folder::query()->select('id')->whereIn('client_id', $numbered));
            $search = '';
        }

        // Optional: return only files or only folders. Used by Overview
        // "Latest Files" so a flood of recent folders can't starve the file list
        // (folder-first windowing below would otherwise return 0 files).
        $only = strtolower((string) $request->query('only', ''));
        if ($only === 'files') {
            $folderQuery = null;
        } elseif ($only === 'folders') {
            $fileQuery = null;
        }

        if ($folderQuery) {
            $this->applyFolderFilters($folderQuery, $request, $search);
        }
        if ($fileQuery) {
            $this->applyFileFilters($fileQuery, $request, $search);
        }

        /*
         * An applicant's name finds their folder too, however deep it sits,
         * beside whatever folders the name already matched. Folders only: a
         * name is not a tag, so it does not pull in every file they hold.
         */
        $named = $folderQuery && $numbered === [] && $search !== '' && ! $current
            && in_array($section, ['all', 'clients'], true) && ! $request->boolean('favorite')
            ? self::clientIdsNamed($search)
            : [];
        if ($named !== []) {
            $theirs = $this->visibleFolders($user)
                ->where('folder_type', Folder::TYPE_CLIENT)
                ->whereIn('client_id', $named)
                ->select('id');
            $matched = (clone $folderQuery)->select('id');
            $folderQuery = Folder::query()->where(fn ($w) => $w->whereIn('id', $matched)->orWhereIn('id', $theirs));
        }

        $lean = $request->boolean('lean');
        // Owner facet and exact totals scan the whole visible set. The File
        // Library paints a page of rows; those scans are what 504'd /portal/files
        // on a real library. Opt in with facets=1 / totals=1.
        $wantFacets = $request->boolean('facets');
        $wantTotals = $request->boolean('totals');

        $exactTotals = $section !== 'recent' && ! $lean && $wantTotals;
        $owners = ($wantFacets && ! $lean) ? $this->ownerFacet($folderQuery, $fileQuery) : [];

        $this->applyOwnerFilter($folderQuery, $fileQuery, $request);

        [$sort, $dir] = $this->sort($request, $section);
        $offset = ($page - 1) * $perPage;
        $folders = collect();
        $files = collect();

        $folderTotal = 0;
        $fileTotal = 0;
        $total = 0;
        $hasMore = false;

        if ($section === 'recent' && $folderQuery && $fileQuery) {
            [$folders, $files, $hasMore] = $this->recencyWindow($folderQuery, $fileQuery, $sort, $dir, $offset, $perPage, $user);
            $folderTotal = $folders->count();
            $fileTotal = $files->count();
            $total = $offset + $folderTotal + $fileTotal + ($hasMore ? 1 : 0);
        } elseif ($exactTotals) {
            $folderTotal = $folderQuery ? (clone $folderQuery)->count() : 0;
            $fileTotal = $fileQuery ? (clone $fileQuery)->count() : 0;
            $total = $folderTotal + $fileTotal;

            if ($folderQuery) {
                $this->orderFolders($folderQuery, $sort, $dir);
                $folders = $folderQuery->with(['owner', 'creator', 'parent'])
                    ->offset($offset)->limit($perPage)->get();
            }

            $taken = $folders->count();
            if ($fileQuery && $taken < $perPage) {
                $fileOffset = max(0, $offset - $folderTotal);
                $this->orderFiles($fileQuery, $sort, $dir);
                $files = $fileQuery->with(['owner', 'uploader', 'uploadedByMember', 'folder'])
                    ->offset($fileOffset)->limit($perPage - $taken)->get();
            }

            $hasMore = ($offset + $folders->count() + $files->count()) < $total;
        } else {
            // A page plus one extra row, no COUNT. Folders first, then files,
            // the same windowing as the totals path — Recent is handled above.
            if ($folderQuery) {
                $this->orderFolders($folderQuery, $sort, $dir);
                $folderRows = $folderQuery->with(['owner', 'creator', 'parent'])
                    ->offset($offset)->limit($perPage + 1)->get();
                $hasMore = $folderRows->count() > $perPage;
                $folders = $folderRows->take($perPage);
            }
            if ($fileQuery && $folders->count() < $perPage) {
                $this->orderFiles($fileQuery, $sort, $dir);
                $need = $perPage - $folders->count();
                $fileOffset = $offset > 0 && $folders->isEmpty() ? $offset : 0;
                $fetch = $need + 1;
                if ($section === 'recent' && FileAccess::isAdmin($user)) {
                    $fetch = min(($need + 1) * 3, 200);
                }
                $fileRows = $fileQuery->with(['owner', 'uploader', 'uploadedByMember', 'folder'])
                    ->offset($fileOffset)->limit($fetch)->get();
                if ($section === 'recent' && FileAccess::isAdmin($user)) {
                    [, $fileRows] = $this->dropForeignPersonalSpace($user, collect(), $fileRows);
                }
                $hasMore = $hasMore || $fileRows->count() > $need;
                $files = $fileRows->take($need);
            }
            $folderTotal = $folders->count();
            $fileTotal = $files->count();
            $total = $offset + $folderTotal + $fileTotal + ($hasMore ? 1 : 0);
        }

        $presenter = $this->presenter($request);
        // Direct child counts on the page. Unread chips walk the reader's
        // own threads, not each folder's subtree — see CommentReads::unreadByFolder.
        $withStats = $section !== 'recycle' && ! $lean;
        $presenter->prime($files->all(), $folders->all(), $withStats);

        $applications = [];
        if ($section === 'recycle' && $current === null) {
            $applications = Removal::recycleBinRows($user);
            if ($page > 1) {
                $applications = [];
            }
        }

        $tags = self::numberTags(array_merge(
            $folders->pluck('client_id')->all(),
            $files->map(fn (FileItem $f) => $f->folder?->client_id)->all(),
        ));

        return response()->json([
            'section' => $section,
            'folder' => $current ? [
                'id' => $current->uuid,
                'name' => FolderProvisioner::displayName($current),
                'permissions' => FileAccess::folderListingPerms($user, $current),
                'packageLocked' => Package::locksFolder($current),
            ] : null,
            'breadcrumb' => $current ? $this->breadcrumb($user, $current) : [],
            'folders' => $folders->map(fn (Folder $f) => $presenter->folder($f, $withStats)
                + ['tags' => $tags[(int) $f->client_id] ?? []])->values(),
            'files' => $files->map(fn (FileItem $f) => $presenter->file($f)
                + ['tags' => $tags[(int) $f->folder?->client_id] ?? []])->values(),
            'applications' => $applications,
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total + count($applications),
            'hasMore' => $hasMore,
            'counts' => ['folders' => $folderTotal, 'files' => $fileTotal, 'applications' => count($applications)],
            'owners' => $owners,
        ]);
    }

    /**
     * The owners of everything in scope, with how much each holds.
     *
     * Two grouped counts, one per table, rather than a row per item, so the
     * facet costs the same whether the folder holds ten files or ten thousand.
     * Both queries arrive already narrowed to what this account may see, which
     * is what keeps the facet from naming people whose files the viewer cannot
     * open.
     *
     * @return array<int, array{id: int, name: string, n: int}>
     */
    private function ownerFacet(?Builder $folderQuery, ?Builder $fileQuery): array
    {
        $counts = [];

        foreach ([$folderQuery, $fileQuery] as $query) {
            if (! $query) {
                continue;
            }

            // reorder(): the listing sorts by columns this GROUP BY does not
            // name, which Postgres rejects outright.
            $rows = (clone $query)->reorder()
                ->selectRaw('owner_id, count(*) as n')
                ->groupBy('owner_id')
                ->pluck('n', 'owner_id');

            foreach ($rows as $ownerId => $n) {
                if (! $ownerId) {
                    continue;
                }
                $counts[$ownerId] = ($counts[$ownerId] ?? 0) + (int) $n;
            }
        }

        if (! $counts) {
            return [];
        }

        $names = User::query()->whereIn('id', array_keys($counts))->pluck('name', 'id');

        $owners = [];
        foreach ($counts as $id => $n) {
            // A deleted account still owns rows; without a name there is
            // nothing to put in the menu, so it is left out rather than
            // offered as a blank line that filters to something.
            if (! isset($names[$id])) {
                continue;
            }
            $owners[] = ['id' => (int) $id, 'name' => $names[$id], 'n' => $n];
        }

        // Busiest first, the useful end of a list nobody wants to read.
        usort($owners, fn ($a, $b) => [$b['n'], strtolower($a['name'])] <=> [$a['n'], strtolower($b['name'])]);

        return $owners;
    }

    private function applyOwnerFilter(?Builder $folderQuery, ?Builder $fileQuery, Request $request): void
    {
        $owner = (int) $request->query('owner', 0);
        if (! $owner) {
            return;
        }

        foreach ([$folderQuery, $fileQuery] as $query) {
            if ($query) {
                $query->where('owner_id', $owner);
            }
        }
    }

    /** @return array{0: ?Builder, 1: ?Builder} [folderQuery, fileQuery] */
    private function queriesFor(string $section, User $user, ?Folder $current, Request $request): array
    {
        // When browsing inside a folder, list that folder's direct children,
        // scoped to what this user may actually see. Without the visibility
        // scope an admin browsing a client folder returns every subfolder and
        // file even if they have no access, and a large client folder returns
        // the whole unindexed table for non-admin users.
        if ($current) {
            return $this->childrenQueries($user, $current);
        }

        return match ($section) {
            'my' => [
                $this->ownedFolders($user)->whereNull('parent_id'),
                $this->ownedFiles($user)->whereNull('folder_id'),
            ],
            'filebox' => [
                null,
                $this->ownedFiles($user)->whereNull('folder_id'),
            ],
            'favorites' => [
                $this->favoriteFolders($user),
                $this->favoriteFiles($user),
            ],
            'shared' => [
                Folder::query()->whereIn('id', FileAccess::sharedFolderIds($user) ?: [0]),
                FileItem::query()->whereIn('id', FileAccess::sharedFileIds($user) ?: [0]),
            ],
            'shared-folders' => [
                $this->sharedOutFolders($user),
                null,
            ],
            'recent' => [
                // Recency, not tree position, so unlike 'all'/'my' this isn't
                // scoped to `whereNull('parent_id')`, a nested folder that
                // was just touched belongs here too. A trashed folder's whole
                // subtree is soft-deleted with it (FolderTree::softDeleteTree),
                // so the default non-trashed scope already excludes orphans.
                // The bare "Clients"/"Staff Files" root anchors are
                // structural scaffolding auto-provisioned for every user, not
                // activity, excluded, or a brand new user's Recent would show
                // nothing but two empty containers created moments earlier.
                // Actual client/organization/staff folders (not the root type)
                // still belong here.
                $this->recentFolders($user),
                // File Box files (folder_id null) must be included: `folder_id
                // NOT IN (...)` is never true for NULL, so they'd silently drop.
                $this->recentFiles($user),
            ],
            'recycle' => [
                $this->trashedTopFolders($user),
                $this->trashedTopFiles($user),
            ],
            'clients' => [
                // The main folder for each client this account may open, not
                // the "Clients" root (that root lists every client and is
                // administrator-only). Staff see assigned clients, a provider
                // contact sees the folders their firm filed.
                $this->visibleFolders($user, withDescendants: false)->where('folder_type', Folder::TYPE_CLIENT),
                null,
            ],
            default => $this->allSectionQueries($user),
        };
    }

    /**
     * All Files. Staff see the organization tree. External CIP accounts see
     * only the Clients library, never Staff Files or anyone else's drive.
     *
     * @return array{0: ?Builder, 1: ?Builder}
     */
    private function allSectionQueries(User $user): array
    {
        if (! Role::can($user, 'files.viewOrg')) {
            // No org tree for an external CIP account: their All Files is
            // the client folders they may open, wherever those live now that
            // the standalone root is retired.
            return [
                $this->visibleFolders($user, withDescendants: false)
                    ->where('folder_type', Folder::TYPE_CLIENT),
                null,
            ];
        }

        return [
            $this->visibleFolders($user, withDescendants: false)->whereNull('parent_id'),
            $this->visibleFiles($user, withDescendants: false)->whereNull('folder_id'),
        ];
    }

    /**
     * Direct children of a folder the viewer may already open.
     *
     * Access flows down, so once authorize(view) has passed, the children are
     * visible — except on a TYPE_ROOT container (Clients, Staff Files), whose
     * children are peer folders with independent grants. Those still have to
     * be filtered to what this account is actually granted, without walking
     * every descendant of every grant just to list the first level.
     *
     * @return array{0: Builder, 1: Builder}
     */
    private function childrenQueries(User $user, Folder $current): array
    {
        if (FileAccess::isAdmin($user)) {
            return [
                Folder::query()->where('parent_id', $current->id),
                FileItem::query()->where('folder_id', $current->id),
            ];
        }

        if ($current->folder_type === Folder::TYPE_ROOT) {
            $granted = SyncScope::grantedFolderIds($user);

            return [
                Folder::query()->where('parent_id', $current->id)->whereIn('id', $granted ?: [0]),
                FileItem::query()->where('folder_id', $current->id)->where(function ($w) use ($user) {
                    $w->where('owner_id', $user->id)
                        ->orWhereIn('id', FileAccess::sharedFileIds($user) ?: [0]);
                }),
            ];
        }

        return [
            Folder::query()->where('parent_id', $current->id),
            FileItem::query()->where('folder_id', $current->id),
        ];
    }

    /* ── visibility scopes ─────────────────────────── */

    private function visibleFolders(User $user, bool $withDescendants = true): Builder
    {
        return Folder::query()->when(! FileAccess::isAdmin($user), function ($q) use ($user, $withDescendants) {
            if ($withDescendants) {
                $q->whereRaw('id IN ('.SyncScope::visibleFolderTreeSql($user).')');

                return;
            }
            $ids = SyncScope::grantedFolderIds($user);
            $q->whereIn('id', $ids ?: [0]);
        })->when(FileAccess::isAdmin($user), function ($q) use ($user) {
            // Administrators see the whole library EXCEPT other people's
            // root-mirrored OneDrive space: FileAccess denies opening it, so
            // listing it would only advertise names nobody may click.
            $hidden = array_values(array_diff(FileAccess::personalRootOwnerIds(), [$user->id]));
            if ($hidden !== []) {
                $q->whereNot(fn ($w) => $w->where('folder_type', Folder::TYPE_USER)
                    ->whereIn('owner_id', $hidden)
                    ->whereNotIn('id', FileAccess::sharedFolderIds($user) ?: [0]));
            }
        });
    }

    private function visibleFiles(User $user, bool $withDescendants = true): Builder
    {
        return FileItem::query()->when(! FileAccess::isAdmin($user), function ($q) use ($user, $withDescendants) {
            $ids = FileAccess::sharedFileIds($user);
            $folderSql = $withDescendants
                ? SyncScope::visibleFolderTreeSql($user)
                : null;
            $granted = $withDescendants ? [] : SyncScope::grantedFolderIds($user);
            $q->where(function ($w) use ($user, $ids, $folderSql, $granted, $withDescendants) {
                $w->where('owner_id', $user->id)
                    ->orWhereIn('id', $ids ?: [0]);
                if ($withDescendants) {
                    $w->orWhereRaw('folder_id IN ('.$folderSql.')');
                } else {
                    $w->orWhereIn('folder_id', $granted ?: [0]);
                }
            });
        })->when(FileAccess::isAdmin($user), function ($q) use ($user) {
            $hidden = array_values(array_diff(FileAccess::personalRootOwnerIds(), [$user->id]));
            if ($hidden === []) {
                return;
            }
            // Keep this off the Recent hot path's ORDER BY updated_at: a
            // correlated NOT over personal folders forced a sequential scan
            // of file_items. Unfiled files owned by a hidden account are
            // dropped; foldered personal files are excluded by folder_type.
            $q->where(function ($w) use ($user, $hidden) {
                $w->whereNotIn('owner_id', $hidden)
                    ->orWhereIn('id', FileAccess::sharedFileIds($user) ?: [0])
                    ->orWhere(function ($p) use ($hidden) {
                        $p->whereNotNull('folder_id')
                            ->whereNotIn('folder_id', Folder::query()->select('id')
                                ->where('folder_type', Folder::TYPE_USER)
                                ->whereIn('owner_id', $hidden));
                    });
            });
        });
    }

    /**
     * Recent's folder side. Administrators skip the personal-drive WHERE that
     * made ORDER BY updated_at LIMIT a sequential scan of the whole table;
     * those rows are dropped in {@see recencyWindow} after the page is read.
     */
    private function recentFolders(User $user): Builder
    {
        $q = FileAccess::isAdmin($user)
            ? Folder::query()
            : $this->visibleFolders($user);

        return $q->where('folder_type', '!=', Folder::TYPE_ROOT)
            ->orderByDesc('updated_at');
    }

    /**
     * Recent's file side. Same reason as {@see recentFolders}: the admin
     * personal-drive OR cannot use an updated_at index, and that is what
     * 504'd dashboard widgets asking for `section=recent&lean=1`.
     */
    private function recentFiles(User $user): Builder
    {
        $q = FileAccess::isAdmin($user)
            ? FileItem::query()
            : $this->visibleFiles($user);

        return $q->where(fn ($w) => $w->whereNull('folder_id')
            ->orWhereNotIn('folder_id', Folder::onlyTrashed()->select('id')))
            ->orderByDesc('updated_at');
    }

    private function ownedFolders(User $user): Builder
    {
        return Folder::query()->where('owner_id', $user->id);
    }

    private function ownedFiles(User $user): Builder
    {
        return FileItem::query()->where('owner_id', $user->id);
    }

    private function favoriteFolders(User $user): Builder
    {
        $ids = $user->favorites()->where('item_type', 'folder')->pluck('item_id')->all();

        return Folder::query()->whereIn('id', $ids ?: [0]);
    }

    private function favoriteFiles(User $user): Builder
    {
        $ids = $user->favorites()->where('item_type', 'file')->pluck('item_id')->all();

        return FileItem::query()->whereIn('id', $ids ?: [0]);
    }

    private function sharedOutFolders(User $user): Builder
    {
        $ids = Share::query()
            ->where('item_type', 'folder')->whereNull('revoked_at')
            ->pluck('item_id')->unique()->all();

        return $this->visibleFolders($user, withDescendants: false)->whereIn('id', $ids ?: [0]);
    }

    private function trashedFolderIds(): array
    {
        return Folder::onlyTrashed()->pluck('id')->all() ?: [0];
    }

    private function trashedTopFolders(User $user): Builder
    {
        $trashed = $this->trashedFolderIds();

        $hidden = Removal::recycledFolderIds();

        return Folder::onlyTrashed()
            ->when(! FileAccess::isAdmin($user), fn ($q) => $q->where('owner_id', $user->id))
            // Only the top of a deleted subtree, so contents aren't listed twice.
            ->where(fn ($q) => $q->whereNull('parent_id')->orWhereNotIn('parent_id', $trashed))
            ->when($hidden !== [], fn ($q) => $q->whereNotIn('id', $hidden));
    }

    private function trashedTopFiles(User $user): Builder
    {
        $trashed = $this->trashedFolderIds();

        return FileItem::onlyTrashed()
            ->when(! FileAccess::isAdmin($user), fn ($q) => $q->where('owner_id', $user->id))
            ->where(fn ($q) => $q->whereNull('folder_id')->orWhereNotIn('folder_id', $trashed));
    }

    /** Below this a search is a name, not a number: "26" would match every file. */
    private const NUMBER_SEARCH_MIN = 4;

    /**
     * Applicants whose application or CIP number contains the search.
     *
     * @return list<int>
     */
    public static function clientIdsNumbered(string $search): array
    {
        $term = mb_strtolower(trim($search));
        if (mb_strlen($term) < self::NUMBER_SEARCH_MIN) {
            return [];
        }
        $like = '%'.$term.'%';

        return CipApplication::query()
            ->whereNotNull('client_id')
            ->where(fn ($q) => $q->whereRaw('LOWER(internal_number) LIKE ?', [$like])
                ->orWhereRaw('LOWER(cip_number) LIKE ?', [$like]))
            ->limit(200)
            ->pluck('client_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** Below this a name search would match half the book. */
    private const NAME_SEARCH_MIN = 3;

    /**
     * Applicants whose name, or the name of anyone on their applications
     * (dependants and sponsors included), contains the search.
     *
     * @return list<int>
     */
    public static function clientIdsNamed(string $search): array
    {
        $term = mb_strtolower(trim($search));
        if (mb_strlen($term) < self::NAME_SEARCH_MIN) {
            return [];
        }
        $like = '%'.$term.'%';

        $fromClients = Client::query()->whereRaw('LOWER(name) LIKE ?', [$like])->limit(200)->pluck('id');
        $fromPeople = CipApplication::query()
            ->whereNotNull('client_id')
            ->whereIn('id', CipPerson::query()->select('application_id')->where(fn ($q) => $q
                ->whereRaw('LOWER(first_name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(last_name) LIKE ?', [$like])
                ->orWhereRaw("LOWER(first_name || ' ' || last_name) LIKE ?", [$like])))
            ->limit(200)
            ->pluck('client_id');

        return $fromClients->concat($fromPeople)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Each applicant's numbers, the tags their documents carry: the
     * application number and, once the Unit has issued it, the CIP number,
     * for every application they have (Add-Ons included).
     *
     * @param  array<int, mixed>  $clientIds
     * @return array<int, list<string>>
     */
    public static function numberTags(array $clientIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        if ($ids === []) {
            return [];
        }

        $tags = [];
        CipApplication::query()
            ->whereIn('client_id', $ids)
            ->where('status', '!=', \App\Support\Cip\Status::DRAFT)
            ->orderBy('id')
            ->get(['client_id', 'internal_number', 'cip_number'])
            ->each(function (CipApplication $application) use (&$tags) {
                foreach ([$application->internal_number, $application->cip_number] as $number) {
                    $number = trim((string) $number);
                    if ($number !== '' && ! in_array($number, $tags[$application->client_id] ?? [], true)) {
                        $tags[$application->client_id][] = $number;
                    }
                }
            });

        return $tags;
    }

    /* ── filters, search, sort ─────────────────────── */

    private function applyFolderFilters(Builder $q, Request $request, string $search): void
    {
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $q->whereRaw('LOWER(name) LIKE ?', [$like]);
        }
        if ($request->boolean('favorite')) {
            $q->whereIn('id', $request->user()->favorites()->where('item_type', 'folder')->pluck('item_id')->all() ?: [0]);
        }
    }

    private function applyFileFilters(Builder $q, Request $request, string $search): void
    {
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $q->where(function ($w) use ($search, $like) {
                $w->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(extension) = ?', [mb_strtolower($search)])
                    ->orWhereHas('owner', fn ($o) => $o->whereRaw('LOWER(name) LIKE ?', [$like]))
                    ->orWhereHas('uploader', fn ($o) => $o->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }
        if ($type = $request->query('type')) {
            $exts = $this->extensionsForCategory($type);
            if ($exts) {
                $q->whereIn('extension', $exts);
            }
        }
        if ($ext = $request->query('extension')) {
            $q->where('extension', strtolower($ext));
        }
        if ($request->boolean('favorite')) {
            $q->whereIn('id', $request->user()->favorites()->where('item_type', 'file')->pluck('item_id')->all() ?: [0]);
        }
    }

    /**
     * @param  string  $section  Recent is ordered by when things changed, so
     *                           that is its default rather than by name — the
     *                           alphabetical default made the section a second
     *                           copy of All Files that happened to be flatter.
     */
    private function sort(Request $request, string $section = 'all'): array
    {
        $default = $section === 'recent' ? 'modified' : 'name';
        $sort = $request->query('sort', $default);
        $defaultDir = $section === 'recent' && $sort === 'modified' ? 'desc' : 'asc';
        $dir = strtolower($request->query('dir', $defaultDir)) === 'desc' ? 'desc' : 'asc';
        $allowed = ['name', 'created', 'modified', 'size', 'type', 'owner'];

        return [in_array($sort, $allowed, true) ? $sort : $default, $dir];
    }

    /**
     * One window over both tables, ordered together.
     *
     * Everywhere else the listing takes folders first and gives files what is
     * left, which is how a file manager should read a folder. Recent is not a
     * folder: it is a single list in time order, and folders-first turned it
     * into "every folder you can see, alphabetically, and files only once you
     * run out of folders" — which for any real library meant never. The
     * Overview widget worked around it by asking for `only=files`, so the same
     * account saw recent files there and an empty table here.
     *
     * Both sides are read to the end of the requested window and merged in
     * PHP. That costs `offset + perPage` rows per table, which is bounded by
     * the same clamp as any other page.
     *
     * @return array{0: Collection, 1: Collection, 2: bool}
     */
    private function recencyWindow(Builder $folderQuery, Builder $fileQuery, string $sort, string $dir, int $offset, int $perPage, User $user): array
    {
        $reach = $offset + $perPage + 1;
        // Administrators read a wider window so dropping colleagues' personal
        // drives afterwards still fills the page.
        $fetch = FileAccess::isAdmin($user) ? min($reach * 3, 200) : $reach;

        $this->orderFolders($folderQuery, $sort, $dir);
        $this->orderFiles($fileQuery, $sort, $dir);

        $folders = $folderQuery->with(['owner', 'creator', 'parent'])->limit($fetch)->get();
        $files = $fileQuery->with(['owner', 'uploader', 'uploadedByMember', 'folder'])->limit($fetch)->get();

        if (FileAccess::isAdmin($user)) {
            [$folders, $files] = $this->dropForeignPersonalSpace($user, $folders, $files);
        }

        // Microseconds, not seconds: a bulk import writes hundreds of rows
        // inside one second, and a whole-second key would order them by which
        // table they came out of rather than by when they landed.
        $key = match ($sort) {
            'created' => fn ($row) => $row->created_at?->getPreciseTimestamp(6) ?? 0,
            'modified' => fn ($row) => $row->updated_at?->getPreciseTimestamp(6) ?? 0,
            // Folders have no size or extension to compare against a file's,
            // so those orderings fall back to the one column both tables share.
            default => fn ($row) => mb_strtolower((string) $row->name),
        };

        $merged = $folders->map(fn ($row) => ['kind' => 'folder', 'row' => $row, 'key' => $key($row)])
            ->concat($files->map(fn ($row) => ['kind' => 'file', 'row' => $row, 'key' => $key($row)]))
            ->sortBy('key', SORT_REGULAR, $dir === 'desc')
            ->values();

        $hasMore = $merged->count() > $offset + $perPage;
        $page = $merged->slice($offset, $perPage);

        return [
            $page->where('kind', 'folder')->pluck('row')->values(),
            $page->where('kind', 'file')->pluck('row')->values(),
            $hasMore,
        ];
    }

    /**
     * Drop other people's personal OneDrive rows from a page already read.
     *
     * Kept off the SQL of Recent so ORDER BY updated_at LIMIT can use an
     * index. Shared items stay: an explicit share is how a personal file
     * is supposed to appear in someone else's library.
     *
     * @param  Collection<int, Folder>  $folders
     * @param  Collection<int, FileItem>  $files
     * @return array{0: Collection, 1: Collection}
     */
    private function dropForeignPersonalSpace(User $user, Collection $folders, Collection $files): array
    {
        FileAccess::warmChains($folders->pluck('id')->merge($files->pluck('folder_id')));

        $sharedFolders = array_fill_keys(FileAccess::sharedFolderIds($user), true);
        $sharedFiles = array_fill_keys(FileAccess::sharedFileIds($user), true);

        $folders = $folders->reject(fn (Folder $f) => FileAccess::isPersonalSpaceFolder($f)
            && $f->owner_id !== $user->id
            && ! isset($sharedFolders[$f->id]))->values();

        $files = $files->reject(fn (FileItem $f) => FileAccess::isInPersonalDrive($f)
            && $f->owner_id !== $user->id
            && ! isset($sharedFiles[$f->id]))->values();

        return [$folders, $files];
    }

    private function orderFolders(Builder $q, string $sort, string $dir): void
    {
        match ($sort) {
            'created' => $q->orderBy('created_at', $dir),
            'modified' => $q->orderBy('updated_at', $dir),
            default => $q->orderBy('name', $dir),
        };
    }

    private function orderFiles(Builder $q, string $sort, string $dir): void
    {
        match ($sort) {
            'created' => $q->orderBy('created_at', $dir),
            'modified' => $q->orderBy('updated_at', $dir),
            'size' => $q->orderBy('size', $dir),
            'type' => $q->orderBy('extension', $dir)->orderBy('name', 'asc'),
            default => $q->orderBy('name', $dir),
        };
    }

    private function extensionsForCategory(string $category): array
    {
        $map = [
            'pdf' => ['pdf'],
            'word' => ['doc', 'docx', 'rtf', 'odt'],
            'excel' => ['xls', 'xlsx', 'ods', 'csv'],
            'powerpoint' => ['ppt', 'pptx', 'odp'],
            'image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tiff', 'heic', 'svg'],
            'video' => ['mp4', 'mov', 'webm', 'mkv', 'avi', 'm4v'],
            'audio' => ['mp3', 'wav', 'ogg', 'm4a', 'flac', 'aac'],
            'archive' => ['zip', 'rar', '7z', 'tar', 'gz'],
            'text' => ['txt', 'md', 'log'],
        ];

        return $map[strtolower($category)] ?? [];
    }

    private function breadcrumb(User $user, Folder $folder): array
    {
        FileAccess::warmChains([$folder->id]);

        $line = FileAccess::lineage($folder->id)->reverse()->values();

        /*
         * Drop ancestors this reader cannot open. A provider contact's
         * application sits under the firm's SharePoint drawer; the names
         * above that folder are the library, and the crumb must not offer
         * them as a way in.
         */
        $start = 0;
        foreach ($line as $i => $node) {
            if (! FileAccess::can($user, 'view', $node)) {
                $start = $i + 1;
            }
        }

        return $line->slice($start)
            ->values()
            ->map(fn (Folder $node) => ['id' => $node->uuid, 'name' => FolderProvisioner::displayName($node)])
            ->all();
    }
}
