<?php

namespace App\Support\Files;

use App\Models\CipApplication;
use App\Models\CipProvider;
use App\Models\Client;
use App\Models\FileLibrarySetting;
use App\Models\Folder;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Creates and maintains the system-managed folders: the citizenship
 * applications library and "Staff Files" roots, one main folder per
 * application (linked by client_id, never by name), each application's
 * configured default subfolders, and per-staff folders.
 *
 * Everything here is idempotent - safe to call again without creating
 * duplicates - because provisioning is triggered by events (a client is
 * created, a staff account is approved) that can retry.
 */
class FolderProvisioner
{
    public const ROOT_CLIENTS = 'Citizenship Applications Portal';

    /** Older labels. Looked up so an existing install is renamed, not duplicated. */
    public const ROOT_CLIENTS_ALIASES = ['Citizenship By Investment Application', 'Client', 'Clients', 'Client Files'];

    public const ROOT_STAFF = 'Staff Files';

    /**
     * Who owns something that belongs to the firm rather than to a person.
     *
     * The firm's own account (portal.system_account_email), because these
     * files are the firm's: the SharePoint libraries, the provisioned folders,
     * anything created with no obvious human owner.
     *
     * It used to be "the earliest administrator", which was simply whoever was
     * seeded first, so thirty thousand citizenship documents were filed under
     * one partner's name and the Owner column read as a wall of that person.
     * That fallback is still here for an install with no service account, but
     * it is the fallback now rather than the rule.
     */
    public static function systemOwnerId(?User $fallback = null): int
    {
        $systemId = self::systemAccountId();
        if ($systemId) {
            return $systemId;
        }

        $adminId = User::where('account_type', 'Administrator')->orderBy('id')->value('id');

        return $adminId ?? $fallback?->id ?? User::orderBy('id')->value('id');
    }

    /** The firm's own account, if it exists. Null on an install without one. */
    public static function systemAccountId(): ?int
    {
        $email = trim((string) config('portal.system_account_email'));
        if ($email === '') {
            return null;
        }

        return User::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->value('id');
    }

    public static function clientsRoot(): Folder
    {
        return self::ensureRoot(self::ROOT_CLIENTS, self::ROOT_CLIENTS_ALIASES);
    }

    /** The current library name plus every label it has ever gone by. */
    public static function clientsRootNames(): array
    {
        return array_values(array_unique(array_merge([self::ROOT_CLIENTS], self::ROOT_CLIENTS_ALIASES)));
    }

    /**
     * The name every surface should print for this folder.
     *
     * The citizenship library has gone by Client, Clients and Client Files.
     * Listings, breadcrumbs and Recent Files walk the stored name, so a root
     * that has not been rewritten yet would keep advertising the old label.
     * The folder's own name is still what it is; this is only what we show.
     */
    public static function displayName(Folder $folder): string
    {
        if ($folder->folder_type === Folder::TYPE_ROOT
            && $folder->parent_id === null
            && in_array($folder->name, self::clientsRootNames(), true)) {
            return self::ROOT_CLIENTS;
        }

        return $folder->name;
    }

    public static function staffRoot(): Folder
    {
        return self::ensureRoot(self::ROOT_STAFF);
    }

    /**
     * @param  list<string>  $aliases
     */
    private static function ensureRoot(string $name, array $aliases = []): Folder
    {
        $names = array_values(array_unique(array_merge([$name], $aliases)));

        $root = Folder::whereNull('parent_id')
            ->where('folder_type', Folder::TYPE_ROOT)
            ->whereIn('name', $names)
            ->first();

        if ($root) {
            if ($root->name !== $name) {
                $root->forceFill(['name' => $name])->save();
            }

            return $root;
        }

        $ownerId = self::systemOwnerId();

        return Folder::create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'folder_type' => Folder::TYPE_ROOT,
            'parent_id' => null,
            'owner_id' => $ownerId,
            'created_by' => $ownerId,
        ]);
    }

    /**
     * Ensure the client has a main folder (+ configured default subfolders) and
     * that clients.folder_id points at it. Returns the main folder.
     */
    public static function provisionClientFolder(Client $client, ?User $actor = null): Folder
    {
        $existing = $client->folder_id ? Folder::withTrashed()->find($client->folder_id) : null;
        if (! $existing) {
            $existing = Folder::where('folder_type', Folder::TYPE_CLIENT)
                ->where('client_id', $client->id)
                ->first();
        }

        if (! $existing) {
            $ownerId = self::systemOwnerId($actor);
            $root = self::clientParentFolder($client) ?? self::clientsRoot();
            $existing = Folder::create([
                'uuid' => (string) Str::uuid(),
                'name' => self::uniqueChildName($client->name ?: 'Client', $root->id),
                'folder_type' => Folder::TYPE_CLIENT,
                'client_id' => $client->id,
                'parent_id' => $root->id,
                'owner_id' => $ownerId,
                'created_by' => $actor?->id ?? $ownerId,
            ]);
        }

        // Found in the recycle bin: bring it back rather than hand back a
        // deleted folder that every drawer is then built inside, unseen.
        if ($existing->trashed()) {
            self::restoreClientFolder($existing);
        }

        if ($client->folder_id !== $existing->id) {
            $client->forceFill(['folder_id' => $existing->id])->save();
        }

        self::ensureSubfolders($existing, FileLibrarySetting::clientSubfolders());

        return $existing;
    }

    /**
     * Restore a binned client folder: itself, everything deleted with it or
     * after (what went to the bin together), and any binned folder above it
     * so it can be seen. Files someone deleted on their own before the folder
     * went stay deleted, and an ancestor comes back alone, not its contents.
     */
    private static function restoreClientFolder(Folder $folder): void
    {
        $since = ($folder->deleted_at ?? now())->copy()->subMinute();
        $ids = array_merge([$folder->id], FolderTree::descendantIdsWithTrashed($folder));

        \Illuminate\Support\Facades\DB::transaction(function () use ($folder, $ids, $since) {
            \App\Models\FileItem::withTrashed()->whereIn('folder_id', $ids)
                ->where('deleted_at', '>=', $since)->restore();
            Folder::withTrashed()->whereIn('id', $ids)
                ->where('deleted_at', '>=', $since)->restore();

            $parentId = $folder->parent_id;
            for ($depth = 0; $parentId && $depth < 32; $depth++) {
                $parent = Folder::withTrashed()->find($parentId);
                if (! $parent) {
                    break;
                }
                if ($parent->trashed()) {
                    $parent->restore();
                }
                $parentId = $parent->parent_id;
            }
        });

        $folder->refresh();
    }

    /**
     * Where a client's folder belongs: the service provider's folder in the
     * Citizenship Applications library, which syncs with SharePoint. The
     * provider comes from the client's CIP application, else the referring
     * company, else the reserved private-clients bucket. Only an install
     * with no linked provider folders at all falls back to the standalone
     * clients root — retired on this one (2026-08-31).
     */
    public static function clientParentFolder(Client $client): ?Folder
    {
        $provider = CipProvider::query()
            ->whereNotNull('folder_id')
            ->whereIn('id', CipApplication::query()
                ->select('provider_id')
                ->where('client_id', $client->id))
            ->first();

        if (! $provider && $client->referred_by_company_id) {
            $provider = CipProvider::query()
                ->whereNotNull('folder_id')
                ->where('company_id', $client->referred_by_company_id)
                ->first();
        }

        $provider ??= CipProvider::query()
            ->whereNotNull('folder_id')
            ->where('code', CipProvider::PRIVATE_CLIENT_CODE)
            ->first();

        return $provider?->folder;
    }

    /**
     * Create a personal staff folder for a user, linked by subject_user_id.
     * No-op if one already exists. Returns the folder, or null if disabled.
     */
    public static function provisionStaffFolder(User $staff, ?User $actor = null): ?Folder
    {
        $existing = Folder::where('folder_type', Folder::TYPE_STAFF)
            ->where('subject_user_id', $staff->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $ownerId = self::systemOwnerId($actor);
        $root = self::staffRoot();

        return Folder::create([
            'uuid' => (string) Str::uuid(),
            'name' => self::uniqueChildName($staff->name ?: $staff->email, $root->id),
            'folder_type' => Folder::TYPE_STAFF,
            'subject_user_id' => $staff->id,
            'parent_id' => $root->id,
            'owner_id' => $ownerId,
            'created_by' => $actor?->id ?? $ownerId,
        ]);
    }

    /**
     * Keep the visible folder name in step with the client's name, without ever
     * changing the folder relationship. Only renames the main client folder.
     */
    public static function syncClientFolderName(Client $client): void
    {
        if (! $client->folder_id) {
            return;
        }

        $folder = Folder::find($client->folder_id);
        $desired = Naming::clean($client->name ?: 'Client');

        if (! $folder || $desired === '' || $folder->name === $desired) {
            return;
        }

        $folder->forceFill(['name' => self::uniqueChildName($desired, $folder->parent_id, $folder->id)])->save();
    }

    /**
     * Create any of the named subfolders that don't already exist, and say
     * which ones were actually created.
     *
     * Public because folder templates create folders the same way the client
     * defaults do, see {@see FolderTemplates::apply()}. Skipping a name that
     * is already there (rather than making "Contracts (2)") is what lets a
     * template be applied to the same folder twice without consequence.
     *
     * @param  array<int, string>  $names
     * @return list<string> the names created, in order
     */
    public static function applySubfolders(Folder $parent, array $names): array
    {
        $created = [];

        foreach ($names as $name) {
            $clean = Naming::clean((string) $name);
            if ($clean === '') {
                continue;
            }

            $exists = Folder::where('parent_id', $parent->id)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($clean)])
                ->exists();

            if ($exists) {
                continue;
            }

            Folder::create([
                'uuid' => (string) Str::uuid(),
                'name' => $clean,
                'folder_type' => Folder::TYPE_USER,
                'parent_id' => $parent->id,
                'owner_id' => $parent->owner_id,
                'created_by' => $parent->created_by,
            ]);

            $created[] = $clean;
        }

        return $created;
    }

    private static function ensureSubfolders(Folder $parent, array $names): void
    {
        self::applySubfolders($parent, $names);
    }

    /** A sibling-unique name under a parent, appending " (2)", " (3)" as needed. */
    private static function uniqueChildName(string $base, ?int $parentId, ?int $ignoreId = null): string
    {
        $base = Naming::clean($base) ?: 'Folder';

        return Naming::nextAvailable($base, fn ($candidate) => Folder::where('parent_id', $parentId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($candidate)])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists());
    }
}
