<?php

namespace App\Support\Cip;

use App\Models\CipApplication;
use App\Models\CipPerson;
use App\Models\Client;
use App\Models\FileItem;
use App\Models\Folder;
use App\Models\User;
use App\Support\Files\CommentReads;
use App\Support\Files\FolderProvisioner;
use App\Support\Files\FolderTree;
use App\Support\Files\Naming;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The application's folder tree (section 6), and the client record it hangs from.
 *
 * Section 6 asks for one repository per individual, and they hang off the client:
 *
 *     Asem Haddad
 *       ├── Main Applicant
 *       ├── Sponsor              (only when there is one)
 *       ├── Dependent 1
 *       ├── Dependent 2
 *       └── Additional Documents
 *             ├── Non-Compliance Responses
 *             ├── Queries Responses
 *             └── DD Query Responses
 *
 * An Add-On is one person, so they get their own client folder and the four
 * drawers the brief names:
 *
 *     Mei Wei
 *       ├── Add-On Applicant
 *       ├── Supporting Documents
 *       ├── Assessment Feedback
 *       └── Additional Documents
 *             ├── Non-Compliance Responses
 *             ├── Queries Responses
 *             └── DD Query Responses
 *
 * **Where it hangs.** Every application's main applicant gets a lightweight
 * client-hub record, created here if the applicant is not already one, and
 * the people are provisioned straight into that client's folder. Two reasons.
 * It makes the Service-Provider path (the applicant has no portal account)
 * and the Private-Client path the same shape. And a client folder is carved
 * out of the firm-wide default that makes every staff member a downloader —
 * so an application's documents are not readable by the whole firm the moment
 * they are uploaded, which they would be anywhere else in the library.
 *
 * **Addressed by id.** `cip_applications.folder_id` and `cip_people.folder_id`
 * hold the links. Client folders rename themselves to follow the client's
 * name, so a tree that found its folders by name would detach the first time
 * anyone was renamed.
 *
 * **Owned by the service account.** Not the uploader: `folders.owner_id`
 * cascades on delete, and an owner's rights cannot be revoked, so a provider
 * contact owning the tree would take it with them when their account closed,
 * and would outrank Phase 7's submission lock.
 */
class Tree
{
    public const ADDITIONAL = 'Additional Documents';

    /** Section 17 — what still accepts paper after the original package is frozen. */
    public const ADDITIONAL_NON_COMPLIANCE = 'Non-Compliance Responses';

    public const ADDITIONAL_QUERIES = 'Queries Responses';

    public const ADDITIONAL_DD_QUERY = 'DD Query Responses';

    /** @var list<string> */
    public const ADDITIONAL_DRAWERS = [
        self::ADDITIONAL_NON_COMPLIANCE,
        self::ADDITIONAL_QUERIES,
        self::ADDITIONAL_DD_QUERY,
    ];

    /**
     * Names the three drawers used to wear, so a later provision can rename
     * them rather than mint empty copies beside the files already filed.
     *
     * @var array<string, list<string>>
     */
    private const ADDITIONAL_DRAWER_ALIASES = [
        self::ADDITIONAL_NON_COMPLIANCE => ['Non-Compliance Requests'],
        self::ADDITIONAL_QUERIES => ['Queries'],
        self::ADDITIONAL_DD_QUERY => ['Unit Requests', 'Supplementary Documents'],
    ];

    public const POST_APPROVAL = 'Post-Approval Documents';

    /*
     * Where an appeal's paper goes, and the only drawer open while the file
     * is in the appeal lane. The original package is frozen by then and the
     * Additional Documents drawers belong to the Unit's queries on the first
     * decision; an appeal answers the decision itself, so it gets its own.
     */
    public const APPEAL = 'Appeal Documents';

    /** Add-On person folder: profile and identity records. */
    public const ADD_ON_APPLICANT = 'Add-On Applicant';

    /** The main applicant's spouse's folder, beside Dependent 1, 2, 3. */
    public const SPOUSE = 'Spouse';

    /** Required documentation for that Add-On type. */
    public const SUPPORTING = 'Supporting Documents';

    /** Reviewer feedback and update requests. */
    public const ASSESSMENT_FEEDBACK = 'Assessment Feedback';

    /**
     * The four drawers section 4 opens on an Add-On file, hanging off that
     * person's own client folder so a second Add-On never shares them.
     *
     * @var list<string>
     */
    public const ADD_ON_DRAWERS = [
        self::ADD_ON_APPLICANT,
        self::SUPPORTING,
        self::ASSESSMENT_FEEDBACK,
        self::ADDITIONAL,
    ];

    /**
     * Give the application a client record, a folder tree, and one folder per
     * person. Safe to call again: it fills in what is missing.
     *
     * The people hang directly off the client:
     *
     *     Asem Haddad
     *       ├── Main Applicant
     *       ├── Sponsor              (only when there is one)
     *       ├── Dependent 1
     *       ├── Dependent 2
     *       └── Additional Documents
     *             ├── Non-Compliance Responses
     *             ├── Queries Responses
     *             └── DD Query Responses
     *
     * Not under a folder named for the application. Somebody opening a client
     * wants the people, and a numbered folder holding one more folder called
     * "Main Applicant" is a click that tells them nothing they did not know.
     * ⚠ The trade is that a second application for the same client shares
     * these folders rather than getting its own set.
     */
    /**
     * Is this folder part of a live application's structure: the applicant's
     * folder, an application's root, a person's folder, or one of the standard
     * drawers? Nobody deletes those from the File Library (2026-12-05): an
     * application left without its folder has nowhere to file its papers.
     * Folders somebody made by hand inside them stay theirs to remove.
     */
    public static function isApplicationFolder(Folder $folder): bool
    {
        return self::applicationFolderIds([$folder]) !== [];
    }

    /**
     * Which of these folders are an application's own (see isApplicationFolder),
     * answered for a whole listing in a handful of queries rather than per row.
     *
     * @param  iterable<Folder>  $folders
     * @return list<int>
     */
    public static function applicationFolderIds(iterable $folders): array
    {
        // Every folder in an application tree carries the applicant (stampClient).
        $candidates = collect($folders)->filter(
            fn (Folder $f) => $f->client_id !== null || $f->folder_type === Folder::TYPE_CLIENT
        )->values();
        if ($candidates->isEmpty()) {
            return [];
        }

        $drawers = array_merge(
            [self::ADDITIONAL, self::POST_APPROVAL, self::APPEAL, self::SUPPORTING, self::ASSESSMENT_FEEDBACK, self::ADD_ON_APPLICANT],
            self::ADDITIONAL_DRAWERS,
        );
        $ids = $candidates->pluck('id')->all();
        $drawerParents = $candidates->filter(fn (Folder $f) => $f->parent_id && in_array($f->name, $drawers, true))
            ->pluck('parent_id')->unique()->all();
        // For a drawer inside Additional Documents, the root is one level further up.
        $parents = $drawerParents === [] ? collect() : Folder::query()
            ->whereIn('id', $drawerParents)->get(['id', 'name', 'parent_id'])->keyBy('id');
        $grand = $parents->filter(fn ($p) => $p->name === self::ADDITIONAL && $p->parent_id)->pluck('parent_id')->all();

        $roots = array_flip(CipApplication::query()
            ->whereIn('folder_id', array_values(array_unique(array_merge($ids, $drawerParents, $grand))))
            ->pluck('folder_id')->map(fn ($id) => (int) $id)->all());
        $people = array_flip(CipPerson::query()->whereIn('folder_id', $ids)->whereHas('application')
            ->pluck('folder_id')->map(fn ($id) => (int) $id)->all());
        $clientIds = $candidates->filter(fn (Folder $f) => $f->folder_type === Folder::TYPE_CLIENT && $f->client_id)
            ->pluck('client_id')->unique()->all();
        $filedClients = $clientIds === [] ? [] : array_flip(CipApplication::query()->whereIn('client_id', $clientIds)
            ->distinct()->pluck('client_id')->map(fn ($id) => (int) $id)->all());

        return $candidates->filter(function (Folder $f) use ($drawers, $parents, $roots, $people, $filedClients) {
            if (isset($roots[$f->id]) || isset($people[$f->id])) {
                return true;
            }
            if ($f->folder_type === Folder::TYPE_CLIENT && $f->client_id && isset($filedClients[(int) $f->client_id])) {
                return true;
            }
            if (! $f->parent_id || ! in_array($f->name, $drawers, true)) {
                return false;
            }
            // A drawer straight under an application root, or inside its Additional Documents.
            if (isset($roots[(int) $f->parent_id])) {
                return true;
            }
            $parent = $parents->get($f->parent_id);

            return $parent && $parent->name === self::ADDITIONAL && isset($roots[(int) $parent->parent_id]);
        })->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public static function provision(CipApplication $application, ?User $actor = null): Folder
    {
        $application->loadMissing(['people', 'provider']);

        $client = self::client($application, $actor);
        $root = $client->folder ?: FolderProvisioner::provisionClientFolder($client, $actor);

        /*
         * A file filed straight into post-approval has no pre-approval paper,
         * so it gets no person folders out here. Its people live under
         * Post-Approval Documents, which provisionPostApproval builds, and
         * making them in both places left every person listed twice in the
         * client folder — one of each pair permanently empty.
         *
         * A file that REACHED post-approval the ordinary way keeps its
         * pre-approval folders: they hold the package that was submitted.
         * The test is what the application carries, not where it stands now.
         */
        if (! self::filedIntoPostApproval($application)) {
            foreach ($application->people as $person) {
                self::personFolder($person, $root, $actor);
            }
        }

        // One shared drawer for everything that belongs to the file rather
        // than to a person on it, plus the section 17 purpose folders inside it.
        self::provisionAdditionalDrawers($application, $actor, $root);

        if (($application->phase ?? '') === Phase::ADD_ON) {
            self::provisionAddOnDrawers($application, $actor, $root);
        }

        /*
         * Stamp the application folder BEFORE relocating Add-On scans.
         * placeAddOnFiles → destination → addOnDestination used to call
         * provision again while folder_id was still null, which looped.
         */
        if ($application->folder_id !== $root->id) {
            $application->forceFill(['folder_id' => $root->id])->save();
        }

        if (($application->phase ?? '') === Phase::ADD_ON) {
            foreach ($application->people as $person) {
                $person->setRelation('application', $application);
                DocumentSlots::placeAddOnFiles($person, $actor);
            }
        }

        self::stampClient($root, $client);
        self::pruneOrphanPersonFolders($application, $actor);

        return $root;
    }

    /**
     * Was this application filed directly into post-approval?
     *
     * Not "is it post-approval now": a file that walked the ordinary lane has
     * pre-approval folders full of the package it submitted, and those stay.
     * A file created in the post-approval phase never had that paper, so the
     * only tree it needs is the one under Post-Approval Documents.
     *
     * `submitted_at` is the marker, because it is stamped when a file goes to
     * the Unit and is null on a file that was entered after that happened.
     */
    private static function filedIntoPostApproval(CipApplication $application): bool
    {
        return ($application->phase ?? Phase::PRE_APPROVAL) === Phase::POST_APPROVAL
            && $application->submitted_at === null;
    }

    /**
     * Additional Documents and the three response drawers: non-compliance,
     * queries, and DD queries. Safe to call again; missing drawers are filled
     * in, and the older names are renamed into these.
     */
    public static function provisionAdditionalDrawers(
        CipApplication $application,
        ?User $actor = null,
        ?Folder $root = null,
    ): Folder {
        $root ??= $application->folder_id ? Folder::find($application->folder_id) : null;
        if ($root === null) {
            $root = self::provision($application, $actor);
        }

        /*
         * One drawer, found by purpose, not by the exact letters currently
         * painted on it.
         *
         * SharePoint's create-folder conflict rule is `rename`, which yields
         * "Additional Documents 1" (no parentheses). Inbound sync used to
         * copy that name back onto the portal row, after which the next
         * provision could not see the drawer it had just made and minted
         * another. Opening a client then showed Additional Documents 1, 3,
         * 5, 8… each with the empty purpose folders. Numbered siblings
         * are the same drawer; they are folded back into one here.
         */
        $additional = self::ensureChildDrawer($root, self::ADDITIONAL, $actor);
        foreach (self::ADDITIONAL_DRAWERS as $name) {
            self::ensureChildDrawer($additional, $name, $actor);
        }

        return $additional;
    }

    /**
     * Open the Appeal Documents drawer, creating the tree if it is missing.
     *
     * Same shape as {@see provisionAdditionalDrawers}: called when the file
     * enters the appeal lane, so the folder exists before anybody is told to
     * upload into it.
     */
    public static function provisionAppeal(
        CipApplication $application,
        ?User $actor = null,
        ?Folder $root = null,
    ): Folder {
        $root ??= $application->folder_id ? Folder::find($application->folder_id) : null;
        if ($root === null) {
            $root = self::provision($application, $actor);
        }

        return self::ensureChildDrawer($root, self::APPEAL, $actor);
    }

    /**
     * Supporting Documents and Assessment Feedback beside the Add-On
     * person's folder. Additional Documents is already opened by
     * {@see provisionAdditionalDrawers}; this fills the other two so a
     * newly created Add-On always has the four drawers the brief names.
     */
    public static function provisionAddOnDrawers(
        CipApplication $application,
        ?User $actor = null,
        ?Folder $root = null,
    ): Folder {
        $root ??= $application->folder_id ? Folder::find($application->folder_id) : null;
        if ($root === null) {
            $root = self::provision($application, $actor);
        }

        self::ensureChildDrawer($root, self::SUPPORTING, $actor);
        self::ensureChildDrawer($root, self::ASSESSMENT_FEEDBACK, $actor);

        return $root;
    }

    /**
     * Collapse numbered Add-On drawer copies when someone opens the
     * person's folder in the file browser.
     */
    public static function healAddOnListing(Folder $folder, ?User $actor = null): void
    {
        $application = CipApplication::query()
            ->where('folder_id', $folder->id)
            ->where('phase', Phase::ADD_ON)
            ->first();

        if ($application === null && $folder->parent_id) {
            $application = CipApplication::query()
                ->where('folder_id', $folder->parent_id)
                ->where('phase', Phase::ADD_ON)
                ->orderBy('id')
                ->first();
        }

        if ($application === null) {
            return;
        }

        self::provision($application, $actor);
    }

    /** Supporting Documents, if this Add-On already has a tree. */
    public static function supportingFolder(CipApplication $application): ?Folder
    {
        if (! $application->folder_id) {
            return null;
        }

        $root = Folder::find($application->folder_id);

        return $root ? self::existingDrawer($root, self::SUPPORTING) : null;
    }

    /** Assessment Feedback, if this Add-On already has a tree. */
    public static function assessmentFeedbackFolder(CipApplication $application): ?Folder
    {
        if (! $application->folder_id) {
            return null;
        }

        $root = Folder::find($application->folder_id);

        return $root ? self::existingDrawer($root, self::ASSESSMENT_FEEDBACK) : null;
    }

    /** The Appeal Documents drawer, if this application already has a tree. */
    public static function appealFolder(CipApplication $application): ?Folder
    {
        if (! $application->folder_id) {
            return null;
        }

        $root = Folder::find($application->folder_id);

        return $root ? self::existingDrawer($root, self::APPEAL) : null;
    }

    /** The Additional Documents drawer, if this application already has a tree. */
    public static function additionalFolder(CipApplication $application): ?Folder
    {
        if (! $application->folder_id) {
            return null;
        }

        $root = Folder::find($application->folder_id);

        return $root ? self::existingDrawer($root, self::ADDITIONAL) : null;
    }

    /**
     * One purpose drawer inside Additional Documents, if the tree exists.
     */
    public static function additionalDrawer(CipApplication $application, string $canonical): ?Folder
    {
        $additional = self::additionalFolder($application);

        return $additional ? self::existingDrawer($additional, $canonical) : null;
    }

    /**
     * The purpose drawer the provider side should upload into, given where
     * the file stands: Non-Compliance Responses, or DD Query Responses.
     */
    public static function responseFolder(CipApplication $application): ?Folder
    {
        $canonical = match ($application->status) {
            Status::NON_COMPLIANT, Status::QR_SUBMITTED => self::ADDITIONAL_NON_COMPLIANCE,
            Status::DD_QUERY => self::ADDITIONAL_DD_QUERY,
            default => null,
        };

        return $canonical ? self::additionalDrawer($application, $canonical) : null;
    }

    /**
     * @return array{uuid: string, name: string}|null
     */
    public static function responseFolderPayload(CipApplication $application): ?array
    {
        $folder = self::responseFolder($application);
        if ($folder === null) {
            return null;
        }

        return [
            'uuid' => $folder->uuid,
            'name' => $folder->name,
        ];
    }

    /**
     * Is this the name of a managed CIP drawer, including the numbered
     * copies Graph's conflict-rename leaves behind ("Additional Documents 1")?
     */
    public static function isDrawerVariant(string $canonical, string $name): bool
    {
        $name = trim($name);
        $canonical = trim($canonical);
        if ($name === '' || $canonical === '') {
            return false;
        }
        foreach (self::labelsForDrawer($canonical) as $label) {
            if (self::nameMatchesDrawer($label, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function labelsForDrawer(string $canonical): array
    {
        return array_values(array_unique(array_merge(
            [$canonical],
            self::ADDITIONAL_DRAWER_ALIASES[$canonical] ?? [],
        )));
    }

    private static function nameMatchesDrawer(string $label, string $name): bool
    {
        if (strcasecmp($name, $label) === 0) {
            return true;
        }

        return (bool) preg_match(
            '/^'.preg_quote($label, '/').'(?:\s+\(?\d+\)?)?$/iu',
            $name,
        );
    }

    /** The canonical drawer this name is a copy of, if it is one. */
    public static function canonicalDrawerName(string $name): ?string
    {
        foreach (array_merge(
            [self::ADDITIONAL, self::APPEAL, self::POST_APPROVAL, self::SUPPORTING, self::ASSESSMENT_FEEDBACK],
            self::ADDITIONAL_DRAWERS,
        ) as $canonical) {
            if (self::isDrawerVariant($canonical, $name)) {
                return $canonical;
            }
        }

        return null;
    }

    /**
     * Drawers hanging off these parents whose names match any of the
     * canonical labels, including numbered copies.
     *
     * @param  list<int>  $parentIds
     * @param  list<string>  $canonicals
     * @return Collection<int, Folder>
     */
    public static function drawersNamed(array $parentIds, array $canonicals, bool $trashed = false): Collection
    {
        $parentIds = array_values(array_unique(array_filter($parentIds)));
        if ($parentIds === [] || $canonicals === []) {
            return collect();
        }

        $query = $trashed ? Folder::onlyTrashed() : Folder::query();

        return $query
            ->whereIn('parent_id', $parentIds)
            ->get()
            ->filter(function (Folder $folder) use ($canonicals) {
                foreach ($canonicals as $canonical) {
                    if (self::isDrawerVariant($canonical, $folder->name)) {
                        return true;
                    }
                }

                return false;
            })
            ->values();
    }

    /** The existing managed drawer under this parent, if there is one. */
    public static function existingDrawer(Folder $parent, string $canonical, ?int $exceptId = null): ?Folder
    {
        $matches = Folder::query()
            ->where('parent_id', $parent->id)
            ->get()
            ->filter(fn (Folder $child) => self::isDrawerVariant($canonical, $child->name))
            ->when($exceptId, fn ($rows) => $rows->reject(fn (Folder $child) => $child->id === $exceptId))
            ->sortBy('id')
            ->values();

        return $matches->first(fn (Folder $child) => strcasecmp($child->name, $canonical) === 0)
            ?? $matches->first();
    }

    /**
     * The post-approval repository tree under the client folder.
     *
     * One drawer for the lane, then one folder per person, then the COR / NIC /
     * Passport pack drawers inside each person. The link lives on
     * {@see CipApplication::$post_approval_folder_id} so uploads can be filed
     * there without walking the tree by name.
     *
     *     Post-Approval Documents
     *       ├── Main Applicant
     *       │     ├── COR
     *       │     ├── NIC
     *       │     └── Passport
     *       └── Dependent 1
     *             ├── COR
     *             ├── NIC
     *             └── Passport
     */
    public static function provisionPostApproval(CipApplication $application, ?User $actor = null): Folder
    {
        $application->loadMissing(['people', 'client']);

        $root = $application->folder_id
            ? Folder::find($application->folder_id)
            : self::provision($application, $actor);

        if ($root === null) {
            $root = self::provision($application, $actor);
        }

        $postRoot = self::ensureChildDrawer($root, self::POST_APPROVAL, $actor);

        if ($application->post_approval_folder_id !== $postRoot->id) {
            $application->forceFill(['post_approval_folder_id' => $postRoot->id])->save();
        }

        foreach ($application->people as $person) {
            $person->setRelation('application', $application);
            self::postApprovalPersonFolder($person, $postRoot, $actor);
            DocumentSlots::placePostApprovalFiles($person, $actor);
        }

        self::pruneOrphanPersonFolders($application, $actor);

        return $postRoot;
    }

    /**
     * Collapse numbered person-folder copies when someone opens the
     * post-approval drawer in the file browser.
     *
     * Opening the CIP file already does this. The Documents tab lists through
     * the files API, and without this it would keep showing Dependent 1 11,
     * Dependent 1 14… until somebody opened the application itself.
     */
    public static function healPostApprovalListing(Folder $folder, ?User $actor = null): void
    {
        if (self::canonicalDrawerName($folder->name) !== self::POST_APPROVAL) {
            return;
        }

        $application = CipApplication::query()
            ->where('post_approval_folder_id', $folder->id)
            ->first();

        if ($application === null && $folder->parent_id) {
            $application = CipApplication::query()
                ->where('folder_id', $folder->parent_id)
                ->where('phase', Phase::POST_APPROVAL)
                ->orderBy('id')
                ->first();
        }

        if ($application === null) {
            return;
        }

        self::provisionPostApproval($application, $actor);
    }

    /**
     * One person's folder inside the post-approval tree.
     *
     * The id is the link, not the name. Finding it by the exact letters is
     * what let one file grow a hundred person folders: SharePoint renames a
     * colliding push to "Dependent 1 39" ({@see Drive::createFolder}'s
     * conflictBehavior) and the inbound sync used to copy that suffix onto
     * the portal row, so the next provision no longer recognised the folder
     * and made another. Numbered copies are the same folder; they are folded
     * back into one here, and the id remembers which folder is whose.
     */
    public static function postApprovalPersonFolder(
        CipPerson $person,
        ?Folder $postRoot = null,
        ?User $actor = null,
    ): Folder {
        $person->loadMissing('application');

        $postRoot ??= $person->application->post_approval_folder_id
            ? Folder::find($person->application->post_approval_folder_id)
            : null;

        if ($postRoot === null) {
            $postRoot = self::provisionPostApproval($person->application, $actor);
        }

        $name = self::folderName($person);
        $folder = self::ensurePersonFolder(
            $postRoot,
            $name,
            $person->post_approval_folder_id,
            $actor,
            $person->id,
        );

        if ($person->post_approval_folder_id !== $folder->id) {
            $person->forceFill(['post_approval_folder_id' => $folder->id])->save();
        }

        self::provisionPackFolders($folder, $actor);

        return $folder;
    }

    /**
     * The person-folder name this one is a numbered copy of, if it is one.
     *
     * "Dependent 1 39" and "Main Applicant 44" are the same folder as
     * "Dependent 1" and "Main Applicant": SharePoint appends the number when a
     * pushed folder collides with one already there. Deliberately NOT part of
     * {@see self::canonicalDrawerName}, which answers about the shared drawers
     * and must keep saying "no" for a person's folder.
     */
    public static function canonicalPersonName(string $name): ?string
    {
        $name = trim($name);

        foreach (['Main Applicant', 'Sponsor', self::SPOUSE, self::ADD_ON_APPLICANT] as $label) {
            if (preg_match('/^'.preg_quote($label, '/').'(?:\s+\(?\d+\)?)?$/iu', $name)) {
                return $label;
            }
        }

        // "Dependent 2" keeps its own number; only a SECOND one is the copy.
        if (preg_match('/^Dependent\s+(\d+)(?:\s+\(?\d+\)?)?$/iu', $name, $m)) {
            return 'Dependent '.$m[1];
        }

        return null;
    }

    /**
     * Is this the name of a managed person folder, including the numbered
     * copies Graph's conflict-rename leaves behind ("Dependent 1 14")?
     */
    public static function isPersonFolderVariant(string $canonical, string $name): bool
    {
        $name = trim($name);
        $canonical = trim($canonical);
        if ($name === '' || $canonical === '') {
            return false;
        }
        if (strcasecmp($name, $canonical) === 0) {
            return true;
        }

        return self::canonicalPersonName($name) === $canonical;
    }

    /**
     * The existing person folder under this parent, if there is one.
     *
     * Numbered copies ("Dependent 1 14") count as the canonical name.
     */
    public static function existingPersonFolder(Folder $parent, string $canonical, ?int $exceptId = null): ?Folder
    {
        $matches = Folder::query()
            ->where('parent_id', $parent->id)
            ->get()
            ->filter(fn (Folder $child) => self::isPersonFolderVariant($canonical, $child->name))
            ->when($exceptId, fn ($rows) => $rows->reject(fn (Folder $child) => $child->id === $exceptId))
            ->sortBy('id')
            ->values();

        return $matches->first(fn (Folder $child) => strcasecmp($child->name, $canonical) === 0)
            ?? $matches->first();
    }

    /**
     * COR, NIC and Passport drawers inside one post-approval person folder.
     *
     * Created empty so the Documents tab has somewhere to file each pack
     * before the first scan lands. Uploads still go through
     * {@see DocumentSlots}; these drawers are the filing place, not the
     * checklist.
     */
    public static function provisionPackFolders(Folder $personFolder, ?User $actor = null): void
    {
        foreach ([Pack::COR, Pack::NIC, Pack::PASSPORT] as $pack) {
            self::ensureChildDrawer($personFolder, Pack::folder($pack), $actor);
        }
    }

    /**
     * The person this folder belongs to: their pre-approval repository, or
     * their folder under Post-Approval Documents.
     *
     * Pack drawers (COR / NIC / Passport) are children of the person folder,
     * so the caller walks up until this matches.
     */
    public static function personAt(Folder $folder): ?CipPerson
    {
        $person = CipPerson::where('folder_id', $folder->id)->first()
            ?? CipPerson::where('post_approval_folder_id', $folder->id)->first();

        if ($person !== null) {
            return $person;
        }

        if ($folder->parent_id === null) {
            return null;
        }

        $application = CipApplication::query()
            ->where('post_approval_folder_id', $folder->parent_id)
            ->first();

        if ($application === null) {
            return null;
        }

        $application->loadMissing('people');

        foreach ($application->people as $candidate) {
            $candidate->setRelation('application', $application);

            $wanted = self::folderName($candidate);
            if (self::isPersonFolderVariant($wanted, $folder->name)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Give every folder in the tree the client it sits under.
     *
     * `folders.client_id` is a denormalisation the readers lean on:
     * {@see Attention} and
     * {@see CommentReads::unreadByClient} find a
     * client's documents by joining it, so a folder that does not carry it is
     * a folder whose conversations no indicator can see.
     *
     * It was only ever written at creation, copied from whatever the parent
     * held at that moment, and two paths leave it NULL: a tree built before
     * the client row existed, and {@see self::childNamed} finding a folder by
     * name instead of making one, which returns it as it is. Nothing went
     * back for either. Chen Wei's Main Applicant folder held 21 comments and
     * a NULL, so the dot that exists to find them could not see a single one.
     *
     * Only NULLs are filled. A folder naming a different client is making a
     * claim this method has no better information than, and quietly
     * reassigning documents between clients is not a repair.
     */
    private static function stampClient(Folder $root, Client $client): void
    {
        $ids = array_merge([$root->id], FolderTree::descendantIdsWithTrashed($root));

        Folder::withTrashed()
            ->whereIn('id', $ids)
            ->whereNull('client_id')
            ->update(['client_id' => $client->id]);
    }

    /**
     * The main applicant's client-hub record, created if this is the first
     * time the portal has heard of them.
     *
     * Not linked to a user account: most applicants never sign in, and a
     * client row without a `user_id` is the hub's normal shape for somebody
     * the firm holds a file on.
     */
    public static function client(CipApplication $application, ?User $actor = null): Client
    {
        if ($application->client) {
            /*
             * True the referral up while we are here.
             *
             * The hub's Company column and the provider tab's client count
             * both read referred_by_company_id, and a client attached to an
             * application some way other than this method, imported, made by
             * hand, linked before the referral was written, drifts: Galaxy
             * Partners showed three applications and zero clients. The filing
             * firm is the referrer, so a client an application names is
             * brought in step rather than left contradicting the table.
             */
            $firm = $application->provider?->company_id;

            if ($firm) {
                $patch = [];
                if ($application->client->referred_by_company_id !== $firm) {
                    $patch['referred_by_company_id'] = $firm;
                    $patch['referral_type'] = Client::REFERRAL_COMPANY;
                }
                // Applicants are referred by the firm, not contacts at it.
                // Leaving company_id set puts them on Provider contacts.
                if ((int) $application->client->company_id === (int) $firm) {
                    $patch['company_id'] = null;
                }
                if ($patch !== []) {
                    $application->client->forceFill($patch)->save();
                }
            }

            self::syncClientName($application);

            return $application->client;
        }

        $main = $application->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $name = $main?->fullName() ?: (
            ($application->isAddOn() ? 'Add-On ' : 'Application ').$application->displayNumber()
        );

        $client = Client::create([
            'uid' => self::uid($name, $application),
            'name' => $name,
            'client_type' => 'private',
            // The provider that filed it is the referring company, which is
            // exactly what the hub's referral column means.
            'referral_type' => $application->provider?->company_id
                ? Client::REFERRAL_COMPANY
                : Client::REFERRAL_PRIVATE,
            'referred_by_company_id' => $application->provider?->company_id,
            'initial' => Str::upper(Str::substr($name, 0, 1)),
            'initial_color' => 'blue',
            'data' => [
                'firstName' => $main?->first_name,
                'lastName' => $main?->last_name,
                // The join back, so the hub profile can open the application.
                'cip' => ['applicationUuid' => $application->uuid],
            ],
            'created_by' => $actor?->id,
        ]);

        $application->forceFill(['client_id' => $client->id])->save();
        $application->setRelation('client', $client);

        return $client;
    }

    /**
     * What a person's folder is called.
     *
     * Not {@see Dependents::label}, which answers the government's question —
     * "Qualified Dependent 2", the classification section 5 computes from the
     * dates of birth. A folder answers a simpler one: whose papers are these.
     *
     * A spouse's folder is "Spouse". It used to be numbered among the
     * dependants ("Dependent 1"), which is not what anybody looking for the
     * spouse's papers would open. The dependants run 1, 2, 3 down the tree
     * among themselves, in the order the classification puts them.
     */
    public static function folderName(CipPerson $person): string
    {
        if ($person->role === CipPerson::ROLE_MAIN_APPLICANT) {
            $person->loadMissing('application');

            // The folder keeps its name when an Add-On goes on to post-approval.
            return $person->application?->isAddOn()
                ? self::ADD_ON_APPLICANT
                : 'Main Applicant';
        }
        if ($person->role === CipPerson::ROLE_SPONSOR) {
            return 'Sponsor';
        }
        if (self::isSpouse($person)) {
            return self::SPOUSE;
        }

        // One composite key, not a list of them: sortBy() reads an array as
        // [column, direction] pairs, so passing two closures sorted by
        // neither and one dependant came out ahead of another. Unnumbered
        // people sort last, then by id so the order is total and two
        // dependants never swap places between renders.
        $order = $person->application?->people
            ->where('role', CipPerson::ROLE_DEPENDENT)
            ->reject(fn (CipPerson $p) => self::isSpouse($p))
            ->sortBy(fn (CipPerson $p) => ($p->dependent_ordinal ?? 9999) * 1000000 + $p->id)
            ->values()
            ->search(fn (CipPerson $p) => $p->id === $person->id);

        return 'Dependent '.(is_int($order) ? $order + 1 : 1);
    }

    /** A dependant on the file as the main applicant's spouse. */
    private static function isSpouse(CipPerson $person): bool
    {
        return $person->role === CipPerson::ROLE_DEPENDENT
            && $person->relationship === CipPerson::RELATIONSHIP_SPOUSE;
    }

    /**
     * One person, one repository. Renamed rather than recreated when the
     * numbering changes, the link is the id, so the name is free to follow.
     */
    public static function personFolder(CipPerson $person, Folder $root, ?User $actor = null): Folder
    {
        $name = self::folderName($person);
        $folder = self::ensurePersonFolder($root, $name, $person->folder_id, $actor, $person->id);

        if ($person->folder_id !== $folder->id) {
            $person->forceFill(['folder_id' => $folder->id])->save();
        }

        return $folder;
    }

    /**
     * Rename every person's folder to match their current place. Called after
     * dependants are renumbered, so "Dependent 2" is never the folder of
     * somebody who has become the first.
     */
    public static function resyncNames(CipApplication $application): void
    {
        $application->load('people');
        self::syncClientName($application, force: true);

        self::renamePersonFolders($application);

        self::pruneOrphanPersonFolders($application);
    }

    /**
     * Each person's folders, in both trees, renamed to what
     * {@see folderName()} calls them now. Renamed in place, never merged:
     * the link is the id, and the papers inside stay where they are.
     *
     * @return int how many folders were renamed
     */
    public static function renamePersonFolders(CipApplication $application): int
    {
        $application->loadMissing('people');
        $renamed = 0;

        // The spouse first: their old "Dependent N" is the name a dependant
        // may be about to take, and SharePoint refuses a rename onto a name
        // a sibling still holds.
        $people = $application->people->sortBy(fn (CipPerson $p) => (self::isSpouse($p) ? 0 : 1_000_000_000) + $p->id);

        foreach ($people as $person) {
            $person->setRelation('application', $application);
            $name = self::folderName($person);

            // Both trees answer to the same numbering: a dependant who becomes
            // the first is "Dependent 1" in the package and in post-approval.
            foreach ([$person->folder_id, $person->post_approval_folder_id] as $folderId) {
                if (! $folderId) {
                    continue;
                }
                $folder = Folder::find($folderId);
                if ($folder && $folder->name !== $name) {
                    $folder->forceFill(['name' => $name])->save();
                    $renamed++;
                }
            }
        }

        return $renamed;
    }

    /**
     * Soft-delete Dependent / Spouse / Sponsor folders that no live person owns.
     *
     * Soft-deleting a duplicate dependent used to leave an empty "Dependent 8"
     * under Post-Approval Documents — Suha had four children and five folders.
     * Main Applicant / Add-On Applicant drawers are left alone even when briefly
     * unlinked; only numbered dependents, the spouse and the sponsor are pruned.
     *
     * @return int how many person folders were soft-deleted
     */
    public static function pruneOrphanPersonFolders(CipApplication $application, ?User $actor = null): int
    {
        $application->loadMissing('people');

        $liveFolderIds = $application->people
            ->flatMap(fn (CipPerson $person) => array_filter([
                $person->folder_id,
                $person->post_approval_folder_id,
            ]))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $parents = array_values(array_filter([
            $application->folder_id ? (int) $application->folder_id : null,
            $application->post_approval_folder_id ? (int) $application->post_approval_folder_id : null,
        ]));

        $removed = 0;

        foreach ($parents as $parentId) {
            foreach (Folder::query()->where('parent_id', $parentId)->get() as $child) {
                $canonical = self::canonicalPersonName($child->name);
                if ($canonical === null) {
                    continue;
                }

                $isDependent = (bool) preg_match('/^Dependent\s+\d+$/iu', $canonical)
                    || strcasecmp($canonical, self::SPOUSE) === 0;
                $isSponsor = strcasecmp($canonical, 'Sponsor') === 0;
                if (! $isDependent && ! $isSponsor) {
                    continue;
                }

                if (in_array((int) $child->id, $liveFolderIds, true)) {
                    continue;
                }

                CipPerson::withTrashed()
                    ->where(function ($query) use ($child) {
                        $query->where('folder_id', $child->id)
                            ->orWhere('post_approval_folder_id', $child->id);
                    })
                    ->each(function (CipPerson $person) use ($child) {
                        $attrs = [];
                        if ((int) $person->folder_id === (int) $child->id) {
                            $attrs['folder_id'] = null;
                        }
                        if ((int) $person->post_approval_folder_id === (int) $child->id) {
                            $attrs['post_approval_folder_id'] = null;
                        }
                        if ($attrs !== []) {
                            $person->forceFill($attrs)->save();
                        }
                    });

                FolderTree::softDeleteTree($child, (int) ($actor?->id ?? $child->owner_id));
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Name the hub record for the person, not the file.
     *
     * {@see self::client()} mints "Application {number}" when the main
     * applicant has no name yet — a draft's first autosave, a photo before
     * the identity fields. Later answers write the person and used to leave
     * the hub answering twice: the table from the person, the profile from
     * the client. The person is the name.
     *
     * Opening a file only replaces that fallback. A hub already named for
     * somebody — mixed case from before names were printed in capitals,
     * a name typed on the client itself — is left alone. Callers that just
     * wrote the person pass `$force` so a correction follows through.
     */
    public static function syncClientName(CipApplication $application, bool $force = false): void
    {
        $application->loadMissing(['client', 'people']);

        $client = $application->client;
        $main = $application->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $name = trim((string) ($main?->fullName() ?? ''));

        if (! $client || $name === '') {
            return;
        }

        // A client this application minted while its name was half typed. The
        // draft autosave can mint it after "MEI" and before the surname, and
        // the file-fallback test alone never let "MEI WEI" through afterwards,
        // so the folder kept the half name. Only a cut-off start of the full
        // name counts: a name somebody chose by hand is left as they chose it.
        $owned = (($client->data ?? [])['cip']['applicationUuid'] ?? null) === $application->uuid;
        $current = trim((string) $client->name);
        $cutOff = $owned && $current !== '' && mb_strlen($current) < mb_strlen($name)
            && str_starts_with(mb_strtolower($name), mb_strtolower($current));

        // The folder follows the client even when the client itself is left
        // alone: a folder minted as "Application GAL26-00001" stayed that way
        // once the client had its person's name by some other route.
        if (! $force && ! $cutOff && ! self::clientNameIsFileFallback($client, $application)) {
            FolderProvisioner::syncClientFolderName($client);

            return;
        }

        $data = $client->data ?? [];
        $same = $client->name === $name
            && ($data['firstName'] ?? null) === $main->first_name
            && ($data['lastName'] ?? null) === $main->last_name;

        if ($same) {
            FolderProvisioner::syncClientFolderName($client);

            return;
        }

        $data['firstName'] = $main->first_name;
        $data['lastName'] = $main->last_name;

        $client->forceFill([
            'name' => $name,
            'initial' => Str::upper(Str::substr($name, 0, 1)),
            'data' => $data,
        ])->save();

        FolderProvisioner::syncClientFolderName($client);
    }

    /**
     * Keep a client that is still named after the file in step with its number.
     *
     * An application whose applicant has no name yet is given a hub client
     * called "Application GAL26-00001", and a folder of the same name. When
     * the number changes with the firm that label would go on naming a
     * number the file no longer wears, in the table's Contact column and in
     * the library, until somebody types a name.
     *
     * Matched on this application's own previous number and nothing looser.
     * A client can be shared by two applications, and a pattern would rename
     * one application's stand-in for the other's move. A client somebody has
     * named, and one named for the Unit's CIP number, are left alone.
     */
    public static function followNumber(CipApplication $application, string $previousNumber): void
    {
        $application->loadMissing('client');
        $client = $application->client;

        if (! $client || $previousNumber === '') {
            return;
        }

        $prefix = $application->isAddOn() ? 'Add-On ' : 'Application ';

        if (strcasecmp(trim((string) $client->name), $prefix.$previousNumber) !== 0) {
            return;
        }

        $name = $prefix.$application->displayNumber();

        if ($name === $client->name) {
            return;
        }

        $client->forceFill([
            'name' => $name,
            'initial' => Str::upper(Str::substr($name, 0, 1)),
        ])->save();

        FolderProvisioner::syncClientFolderName($client);
    }

    /** Was this client minted as a stand-in for the file number? */
    private static function clientNameIsFileFallback(Client $client, CipApplication $application): bool
    {
        $name = trim((string) $client->name);
        if ($name === '') {
            return true;
        }

        $prefix = $application->isAddOn() ? 'Add-On ' : 'Application ';
        $needles = array_filter([
            $prefix.$application->displayNumber(),
            $application->internal_number ? $prefix.$application->internal_number : null,
            $application->cip_number ? 'Application '.$application->cip_number : null,
        ]);

        foreach ($needles as $needle) {
            if (strcasecmp($name, $needle) === 0) {
                return true;
            }
        }

        // Any "Application <number>" / "Add-On <number>": numbers this file wore
        // before (a transfer, a CIP number since replaced) name nobody either.
        return (bool) preg_match('/^(?:Application|Add-On)\s+[A-Z0-9-]*\d[A-Z0-9-]*$/iu', $name);
    }

    /**
     * A named drawer inside a folder the caller already holds.
     *
     * The public door for the requirement templates, whose `folder` column
     * says where a slot's uploads are filed ({@see DocumentSlots}). It is
     * deliberately this narrow: the caller hands over a parent and a NAME,
     * and the child is always created under that parent, there is no path
     * to walk and no other ancestor to reach, so a folder name typed on a
     * template can never file a document outside the person's own folder.
     */
    public static function subfolder(Folder $parent, string $name, ?User $actor = null): Folder
    {
        return self::ensureChildDrawer($parent, $name, $actor);
    }

    /**
     * A child folder of this parent, found by name or created.
     *
     * Found by name only at creation time, once it exists the id is the
     * link. Two applications for the same client each have their own
     * "Main Applicant" under their own application folder, so the lookup is
     * scoped to the parent and never collides.
     */
    private static function childNamed(Folder $parent, string $name, ?User $actor): Folder
    {
        /*
         * Case is folded in PHP, on both sides.
         *
         * SQL lower() and Str::lower() disagree on anything beyond ASCII —
         * SQLite folds only A-Z, so comparing one against the other made a
         * drawer named "Ödeme" miss its own row and mint a duplicate sibling
         * on every batch. Drawer names are the administrator's to invent now,
         * in whatever language the firm works in, and one folder's children
         * are few enough that reading them is cheaper than being wrong.
         */
        $wanted = Str::lower(trim($name));
        $existing = Folder::query()
            ->where('parent_id', $parent->id)
            ->get()
            ->first(fn (Folder $child) => Str::lower($child->name) === $wanted);

        if ($existing) {
            return $existing;
        }

        return self::createChild($parent, $name, $actor);
    }

    /**
     * One managed person folder under this parent: found, healed, or created.
     *
     * Numbered copies ("Dependent 1 14") are the same folder as "Dependent 1".
     * They are folded into the linked row (or the oldest) and renamed back,
     * so a later provision cannot mistake the copy for a missing person and
     * mint another. "Dependent 2" is a different person and is left alone.
     */
    private static function ensurePersonFolder(
        Folder $parent,
        string $canonical,
        ?int $preferredId,
        ?User $actor,
        ?int $personId = null,
    ): Folder {
        return DB::transaction(function () use ($parent, $canonical, $preferredId, $actor, $personId) {
            Folder::query()->whereKey($parent->id)->lockForUpdate()->first();

            $matches = Folder::query()
                ->where('parent_id', $parent->id)
                ->get()
                ->filter(fn (Folder $child) => self::isPersonFolderVariant($canonical, $child->name))
                ->sortBy('id')
                ->values();

            /*
             * A folder somebody else on the file holds is theirs, whatever it
             * is called.
             *
             * Names move when people do: the spouse's "Dependent 1" became
             * "Spouse", and the dependant after it became "Dependent 1". Until
             * both have been renamed, the dependant's new name matches the
             * spouse's old folder, and folding that in as a "copy" would have
             * put the spouse's papers in the dependant's folder.
             */
            if ($personId !== null && $matches->isNotEmpty()) {
                $ids = $matches->pluck('id')->all();
                $held = CipPerson::query()
                    ->whereKeyNot($personId)
                    ->where(fn ($query) => $query
                        ->whereIn('folder_id', $ids)
                        ->orWhereIn('post_approval_folder_id', $ids))
                    ->get(['folder_id', 'post_approval_folder_id'])
                    ->flatMap(fn (CipPerson $other) => [(int) $other->folder_id, (int) $other->post_approval_folder_id])
                    ->all();

                $matches = $matches
                    ->reject(fn (Folder $child) => in_array((int) $child->id, $held, true))
                    ->values();
            }

            $preferred = $preferredId
                ? $matches->first(fn (Folder $child) => $child->id === $preferredId)
                : null;

            /*
             * A folder already linked to this person stays theirs even when
             * somebody renamed it off the Dependent / Main Applicant pattern.
             * The numbered copies still fold into it.
             */
            if ($preferred === null && $preferredId) {
                $linked = Folder::query()
                    ->whereKey($preferredId)
                    ->where('parent_id', $parent->id)
                    ->first();
                if ($linked) {
                    $preferred = $linked;
                    $matches = $matches
                        ->reject(fn (Folder $child) => $child->id === $linked->id)
                        ->prepend($linked)
                        ->values();
                }
            }

            if ($matches->isEmpty()) {
                return self::createChild($parent, $canonical, $actor);
            }

            $keeper = $preferred
                ?? $matches->first(fn (Folder $child) => strcasecmp($child->name, $canonical) === 0)
                ?? $matches->first();

            if (strcasecmp($keeper->name, $canonical) !== 0) {
                $keeper->forceFill(['name' => $canonical])->save();
            }

            foreach ($matches as $dupe) {
                if ($dupe->id === $keeper->id) {
                    continue;
                }
                self::absorbFolder($dupe, $keeper, $actor);
            }

            return $keeper->refresh();
        });
    }

    /**
     * One managed drawer under this parent: found, healed, or created.
     *
     * Numbered copies ("Additional Documents 1") are the same drawer as
     * the canonical name. They are folded into the oldest row and renamed
     * back, so a later provision cannot mistake the copy for a missing
     * folder and mint another.
     */
    private static function ensureChildDrawer(Folder $parent, string $canonical, ?User $actor): Folder
    {
        return DB::transaction(function () use ($parent, $canonical, $actor) {
            Folder::query()->whereKey($parent->id)->lockForUpdate()->first();

            $matches = Folder::query()
                ->where('parent_id', $parent->id)
                ->get()
                ->filter(fn (Folder $child) => self::isDrawerVariant($canonical, $child->name))
                ->sortBy('id')
                ->values();

            if ($matches->isEmpty()) {
                return self::createChild($parent, $canonical, $actor);
            }

            $keeper = $matches->first(
                fn (Folder $child) => strcasecmp($child->name, $canonical) === 0,
            ) ?? $matches->first();

            if (strcasecmp($keeper->name, $canonical) !== 0) {
                $keeper->forceFill(['name' => $canonical])->save();
            }

            foreach ($matches as $dupe) {
                if ($dupe->id === $keeper->id) {
                    continue;
                }
                self::absorbFolder($dupe, $keeper, $actor);
            }

            return $keeper->refresh();
        });
    }

    /** Move everything in $source into $target, then recycle the empty shell. */
    private static function absorbFolder(Folder $source, Folder $target, ?User $actor): void
    {
        foreach (FileItem::query()->where('folder_id', $source->id)->get() as $file) {
            $name = Naming::nextAvailable(
                $file->name,
                fn (string $candidate) => FileItem::query()
                    ->where('folder_id', $target->id)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($candidate)])
                    ->exists(),
            );
            $file->forceFill([
                'folder_id' => $target->id,
                'name' => $name,
            ])->save();
        }

        foreach (Folder::query()->where('parent_id', $source->id)->get() as $child) {
            $wanted = Str::lower($child->name);
            $existing = Folder::query()
                ->where('parent_id', $target->id)
                ->get()
                ->first(fn (Folder $sibling) => Str::lower($sibling->name) === $wanted);

            if ($existing) {
                self::absorbFolder($child, $existing, $actor);
            } else {
                $child->forceFill(['parent_id' => $target->id])->save();
            }
        }

        FolderTree::softDeleteTree($source, (int) ($actor?->id ?? $source->owner_id));
    }

    private static function createChild(Folder $parent, string $name, ?User $actor): Folder
    {
        return Folder::create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'folder_type' => Folder::TYPE_USER,
            'parent_id' => $parent->id,
            'client_id' => $parent->client_id,
            'owner_id' => $parent->owner_id,
            'created_by' => $actor?->id ?? $parent->owner_id,
        ]);
    }

    /** A hub uid nobody else holds. */
    private static function uid(string $name, CipApplication $application): string
    {
        $base = Str::slug($name) ?: 'applicant';
        $uid = $base.'-'.Str::lower($application->internal_number ?: Str::random(6));

        $i = 2;
        while (Client::withTrashed()->where('uid', $uid)->exists()) {
            $uid = $base.'-'.$i++;
        }

        return $uid;
    }
}
