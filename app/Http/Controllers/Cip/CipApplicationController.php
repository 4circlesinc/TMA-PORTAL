<?php

namespace App\Http\Controllers\Cip;

use App\Http\Controllers\Controller;
use App\Models\CipApplication;
use App\Models\CipDocument;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\Client;
use App\Models\ClientAssignment;
use App\Models\Company;
use App\Models\FileItem;
use App\Models\User;
use App\Support\Access\Role;
use App\Support\Cip\AdditionalDocuments;
use App\Support\Cip\AddOn;
use App\Support\Cip\AddOnRequirements;
use App\Support\Cip\Appeal;
use App\Support\Cip\ApplicantType;
use App\Support\Cip\Applications;
use App\Support\Cip\ApplicationScope;
use App\Support\Cip\Attention;
use App\Support\Cip\Buckets;
use App\Support\Cip\CipAccess;
use App\Support\Cip\Confirmation;
use App\Support\Cip\Corrections;
use App\Support\Cip\Countries;
use App\Support\Cip\Dependents;
use App\Support\Cip\DocumentComments;
use App\Support\Cip\DocumentSlots;
use App\Support\Cip\DocumentStatus;
use App\Support\Cip\DocumentTypes;
use App\Support\Cip\Engine;
use App\Support\Cip\Facets;
use App\Support\Cip\Intake;
use App\Support\Cip\InvestmentType;
use App\Support\Cip\Milestones;
use App\Support\Cip\PassportPhoto;
use App\Support\Cip\NotReady;
use App\Support\Cip\Notices;
use App\Support\Cip\PersonStatus;
use App\Support\Cip\Settlement;
use App\Support\Cip\Phase;
use App\Support\Cip\PostApproval;
use App\Support\Cip\ProviderTransfer;
use App\Support\Cip\Removal;
use App\Support\Cip\Requirements;
use App\Support\Cip\Review;
use App\Support\Cip\Stages;
use App\Support\Cip\Status;
use App\Support\Cip\StatusAttachment;
use App\Support\Cip\Submission;
use App\Support\Cip\Tree;
use App\Support\Files\CommentReads;
use App\Support\Files\FileType;
use App\Support\Files\Presenter;
use App\Support\Files\Thumbnail;
use App\Support\Realtime\Live;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * CIP applications: what the intake wizard needs, and filing one.
 *
 * The gate is CipAccess, not the capability matrix alone. Service Provider
 * contacts and Private Clients are promised application creation by section 1 and
 * hold no matrix capability by design. 404 rather than 403 throughout, the
 * portal's convention for anything a reader may not see.
 */
class CipApplicationController extends Controller
{
    /**
     * Set while a response carries many full records (the offline sync), so
     * the per-person picker is built the way a listing builds it. See
     * {@see PersonStatus::present()}.
     */
    private bool $manyRecords = false;

    /*
     * How many applications one sync page carries.
     *
     * Each is a whole family with their checklists, so this is not a cheap
     * row, and a first sync of the firm's whole book is a lot of them. Small
     * enough that a page answers before a phone gives up on it, large enough
     * that catching up after a week is not two hundred round trips.
     */
    private const SYNC_PAGE = 50;

    /**
     * Rows in one page of the main application table (section 8).
     *
     * A full page of the worklist, because the firm reads it as a list rather
     * than paging through it. The per-row cost is primed in one query apiece
     * (see {@see Review::primeTally()} and {@see Attention::forClients()}), so
     * this is three times the rows for the same number of round trips.
     */
    private const LIST_PAGE = 150;

    /**
     * The most rows the right sidebar will ever paint.
     *
     * A ceiling, not a page size: the sidebar asks for what fits its height
     * and this caps whatever it asks for, so a hand-written `?limit=5000`
     * cannot turn a preview back into the whole caseload.
     */
    private const PREVIEW_MAX = 15;

    /**
     * Column keys the table headers may ask to order by.
     *
     * Anything else is ignored rather than rejected: a typed URL with a typo
     * should still open the worklist, not a 422.
     */
    private const LIST_SORTS = [
        'number', 'applicant', 'provider', 'contact', 'email',
        'investment', 'family', 'status', 'assigned', 'filed',
        'cip', 'cor', 'main_applicant', 'relationship', 'submitted',
    ];

    /** Fields the Add-On tab's search box may be narrowed to. */
    private const ADDON_SEARCH = [
        'addon_number',
        'cip_number',
        'cor_number',
        'main_applicant',
        'addon_applicant',
    ];

    /** Everything the wizard needs to draw itself, in one request. */
    public function form(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canCreate($user), 404);

        $phase = Phase::PRE_APPROVAL;
        $requested = (string) $request->query('phase', '');
        if (Phase::isValid($requested)) {
            $phase = $requested;
        }

        $firms = Intake::providersFor($user);
        // Each firm's company logo, in one query, for the provider picker's faces.
        $logos = Company::query()
            ->whereIn('id', $firms->pluck('company_id')->filter()->unique()->values())
            ->whereNotNull('logo_url')
            ->pluck('logo_url', 'id');
        $providers = $firms
            ->map(fn (CipProvider $p) => [
                'id' => $p->uuid,
                'name' => $p->name,
                'code' => $p->code,
                'logoUrl' => $p->company_id ? ($logos[$p->company_id] ?? null) : null,
            ])
            ->values();

        return response()->json([
            'providers' => $providers,
            // One provider and no choice to make: the wizard shows the name
            // rather than a select of one.
            'providerFixed' => $providers->count() === 1,
            // Staff record the Unit's decision on the form. A service
            // provider's Add files the application and does not ask.
            'recordsDecision' => Role::isStaff($user),
            'countries' => Countries::options(),
            'investmentTypes' => InvestmentType::options(),
            'enterpriseCategories' => InvestmentType::enterpriseOptions(),
            'genders' => ['Male', 'Female'],
            'addonTypes' => collect(AddOn::typeOptions())
                ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
                ->values(),
            'addonRelationships' => collect(AddOn::relationshipOptions())
                ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
                ->values(),
            /*
             * The wizard's document sections, from the same templates the
             * admin screen edits, so a requirement added, reworded or
             * retired there changes what the form asks without a deploy.
             * Only the people the form collects: the applicant's list and
             * the sponsor's. The photo controls stay their own thing and
             * are gated by the passport_photo template's own flags.
             */
            'requirements' => [
                'principal' => Intake::documentFields(ApplicantType::PRINCIPAL_APPLICANT, $phase),
                'sponsor' => Intake::documentFields(ApplicantType::SPONSOR, $phase),
                'spouse' => Intake::documentFields(ApplicantType::SPOUSE, $phase),
                'dependent_under_16' => Intake::documentFields(ApplicantType::DEPENDENT_UNDER_16, $phase),
                'dependent_16_over' => Intake::documentFields(ApplicantType::DEPENDENT_16_OVER, $phase),
            ],
            'phase' => $phase,
            'photoRequired' => collect([
                'principal' => ApplicantType::PRINCIPAL_APPLICANT,
                'sponsor' => ApplicantType::SPONSOR,
                'spouse' => ApplicantType::SPOUSE,
                'dependent_under_16' => ApplicantType::DEPENDENT_UNDER_16,
                'dependent_16_over' => ApplicantType::DEPENDENT_16_OVER,
            ])->mapWithKeys(fn (string $type, string $key) => [
                $key => (bool) (Intake::photoRequirement($type, $phase)?->required
                    ?? in_array($key, ['principal', 'sponsor'], true)),
            ])->all(),
            'dependentAgeCutoff' => ApplicantType::cutoff(),
        ]);
    }

    /**
     * The number an application would wear under a firm, before it is saved.
     *
     * The number follows the firm, and the form shows that as it happens:
     * picking another service provider asks here and draws the answer in
     * place of the old number at once. Read-only; nothing is reserved, and
     * the save is what mints ({@see Applications::preview}).
     *
     * Only for a firm this reader may file under, the same list the select
     * was drawn from, and only for an application within their reach.
     */
    public function numberPreview(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canCreate($user), 404);

        $data = $request->validate([
            'providerId' => ['required', 'string', 'max:64'],
            'application' => ['nullable', 'string', 'max:64'],
            'phase' => ['nullable', 'string', Rule::in(Phase::ALL)],
        ]);

        $provider = Intake::providersFor($user)->firstWhere('uuid', $data['providerId']);
        abort_unless($provider, 404);

        $application = filled($data['application'] ?? null)
            ? ApplicationScope::findOrFail($user, $data['application'])
            : null;

        return response()->json([
            'providerId' => $provider->uuid,
            'number' => Applications::preview(
                $provider,
                $application,
                ($data['phase'] ?? null) === Phase::ADD_ON,
            ),
        ]);
    }

    /**
     * Resolve the granted parent an Add-On will be filed against.
     *
     * Named by CIP number and COR number rather than picked from a list, so
     * a mistyped pair is a 422 on the field that is wrong, not an empty
     * dropdown.
     */
    public function addOnParent(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canCreate($user), 404);

        $data = $request->validate([
            'cipNumber' => ['required', 'string', 'max:'.Submission::MAX_LENGTH],
            'corNumber' => ['nullable', 'string', 'max:64'],
            'applicantName' => ['nullable', 'string', 'max:191'],
        ], [
            'cipNumber.required' => 'Enter the CIP application number.',
        ]);

        $result = AddOn::lookup(
            $user,
            $data['cipNumber'],
            (string) ($data['corNumber'] ?? ''),
        );
        if (! ($result['ok'] ?? false)) {
            $field = match ($result['field'] ?? '') {
                'parentCipNumber' => 'cipNumber',
                'parentCorNumber' => 'corNumber',
                'parentApplicantName' => 'applicantName',
                default => $result['field'] ?? 'cipNumber',
            };

            return response()->json([
                'message' => $result['error'] ?? 'Parent application not found.',
                'errors' => [$field => [$result['error'] ?? 'Parent application not found.']],
            ], 422);
        }

        $parent = AddOn::findParent(
            $user,
            $data['cipNumber'],
            (string) ($data['corNumber'] ?? ''),
        );
        if ($parent && trim((string) ($data['applicantName'] ?? '')) !== '') {
            if ($why = AddOn::nameMismatch($parent, $data['applicantName'])) {
                return response()->json([
                    'message' => $why,
                    'errors' => ['applicantName' => [$why]],
                ], 422);
            }
        }

        return response()->json($result);
    }

    /**
     * Typeahead for the Add-On CIP number field: granted parents matching
     * what has been typed, so the reader can confirm the file before the
     * COR and name fields have to agree with it.
     */
    public function addOnParents(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canCreate($user), 404);

        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:191'],
        ]);

        return response()->json([
            'parents' => AddOn::suggest($user, (string) ($data['q'] ?? '')),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canCreate($user), 404);

        // A requirement takes a list of files; one file on its own still counts
        // as a list of one.
        Intake::normaliseDocuments($request);

        /*
         * The draft this filing completes, found before the rules run.
         *
         * A photo or scan already sitting on that row is the answer: the
         * wizard does not re-send files it has already kept, and demanding
         * them again is the form showing the picture and calling it missing.
         */
        $draft = $this->draftBeing($user, $request->all());

        $data = $request->validate(Intake::rules(draft: $draft), Intake::messages());

        $addOnParent = null;
        if (Intake::isAddOnRequest($draft)) {
            $resolved = $this->addOnParentForFiling($request, $user, $data, $draft);
            if ($resolved instanceof JsonResponse) {
                return $resolved;
            }
            $addOnParent = $resolved;
            if ($addOnParent === null) {
                $data['allowUnmatchedParent'] = true;
            }
        }

        /*
         * The same submission landing twice is not a new application.
         *
         * A gateway timeout shows the reader "Could not file this
         * application" while the insert commits behind it; their retry
         * carries the key the wizard minted at open, so it finds the row
         * the first attempt created and returns it as the success the
         * reader never saw. GLO26-00002 exists because this check did not.
         *
         * A DRAFT wearing that key is not a success. Autosave writes the
         * key onto the unfinished row, so Save used to find it, return it
         * still at Draft, and never file. Completing it is what this
         * request is for; a retry after filing is the 200 below.
         */
        $key = trim((string) ($data['submissionId'] ?? ''));
        if ($key !== '') {
            $landed = CipApplication::query()
                ->where('submission_key', $key)
                ->where('created_by', $user->id)
                ->with(['people.documents'])
                ->first();
            if ($landed && $landed->status !== Status::DRAFT) {
                return response()->json([
                    'application' => $this->record($landed, $user),
                ], 200);
            }
            if ($landed && $landed->status === Status::DRAFT) {
                $draft = $landed;
            }
        }

        // A provider this account may not file under is not offered and not
        // accepted, the same list the form was drawn from decides.
        $provider = $addOnParent?->provider
            ?? Intake::providersFor($user)->firstWhere('uuid', $data['providerId'] ?? '');
        abort_unless($provider, 422, 'Choose a service provider you can file under.');

        /*
         * The same person filed twice on purpose is an administrator's call.
         *
         * A retry replays a key and never reaches here; matching on the
         * applicant catches the filing that is genuinely a second one. An
         * administrator is shown what it repeats and must say "file it
         * anyway"; everyone else is stopped and told who can.
         */
        if ($duplicate = Intake::duplicateOf($data, $draft)) {
            $applicant = CipPerson::upperName(trim($data['firstName'].' '.$data['lastName']))
                ?: trim($data['firstName'].' '.$data['lastName']);
            if (! Role::isAdmin($user)) {
                abort(422, sprintf(
                    'An application for %s is already on file (%s). An administrator has to approve a duplicate.',
                    $applicant,
                    $duplicate->internal_number,
                ));
            }
            if (! $request->boolean('allowDuplicate')) {
                return response()->json([
                    'duplicate' => [
                        'id' => $duplicate->uuid,
                        'internalNumber' => $duplicate->internal_number,
                        'name' => $applicant,
                    ],
                ], 409);
            }
        }

        /*
         * The draft is completed rather than duplicated: the full rules have
         * just passed, Intake::fileDraft writes the answers and moves the
         * row out of Draft the same way a first-sitting filing lands — New
         * Applications, or Post-Approval when that is the lane. Driving
         * every draft onto NEW was a 500 for a post-approval form: that
         * status is not one the lane may wear.
         */
        if ($draft) {
            try {
                // Under the firm this form names, not whichever one the
                // first autosave happened to open the draft under. The firm
                // the READER chose, never one inherited from an Add-On's
                // parent: that reaches the draft through the link itself.
                $application = Intake::fileDraft(
                    $draft,
                    $user,
                    $data,
                    Intake::providersFor($user)->firstWhere('uuid', $data['providerId'] ?? ''),
                );
            } catch (\InvalidArgumentException $e) {
                abort(422, $e->getMessage());
            }

            Live::staff(Live::CIP);

            return response()->json([
                'application' => $this->record($application, $user),
            ], 201);
        }

        try {
            $application = Intake::create($provider, $user, $data);
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        } catch (UniqueConstraintViolationException $e) {
            // Two lands of the same submission racing: the index picked the
            // winner, hand the loser the winner's row.
            $landed = $key !== '' ? CipApplication::query()
                ->where('submission_key', $key)
                ->where('created_by', $user->id)
                ->first() : null;
            if ($landed === null) {
                throw $e;
            }

            return response()->json([
                'application' => $this->record($landed, $user),
            ], 200);
        }

        Live::staff(Live::CIP);

        return response()->json([
            'application' => $this->record($application, $user),
        ], 201);
    }

    /**
     * The draft row this filing is completing, if there is one.
     *
     * Matched on the reader and the phase, the same pair the autosave keys
     * on, so the row being filed is the row that has been typed into. A
     * filing that arrives with no draft behind it — the API, or a form whose
     * autosave never reached the server — creates its application the
     * ordinary way.
     */
    private function draftBeing(User $user, array $data): ?CipApplication
    {
        // A draft opened from the table names itself, so the filing lands on
        // that row rather than on this reader's newest draft of the phase.
        $uuid = trim((string) ($data['draftId'] ?? ''));
        if ($uuid !== '') {
            // Within reach, not only the reader's own: a colleague may
            // complete a draft somebody else started (see the draft
            // controller's mine()).
            return ApplicationScope::query($user)
                ->where('uuid', $uuid)
                ->where('status', Status::DRAFT)
                ->with(['people.documents'])
                ->first();
        }

        /*
         * A new form names the row with the key the wizard minted at open,
         * because it never learned the uuid the first autosave created.
         * That lookup has to happen HERE, before the rules run: finding the
         * draft after validation is too late, the photo already on it is
         * still demanded as missing.
         */
        $key = trim((string) ($data['submissionId'] ?? ''));
        if ($key !== '') {
            /*
             * No match is a new filing. Falling through to the newest draft
             * of the phase filed this form onto somebody else's unfinished
             * application: their photo and documents stayed, and the Unit
             * number typed here never became this application's.
             */
            return CipApplication::query()
                ->where('submission_key', $key)
                ->where('status', Status::DRAFT)
                ->where('created_by', $user->id)
                ->with(['people.documents'])
                ->first();
        }

        $phase = ! empty($data['phase']) && Phase::isValid($data['phase'])
            ? $data['phase']
            : Phase::PRE_APPROVAL;

        return CipApplication::query()
            ->where('status', Status::DRAFT)
            ->where('created_by', $user->id)
            ->where('phase', $phase)
            ->with(['people.documents'])
            ->latest('id')
            ->first();
    }

    /**
     * The granted parent this Add-On names.
     *
     * A CIP number the portal has never seen is not a mistake to refuse: the
     * reader is asked, and if they go ahead the filing keeps the number they
     * typed with no parent row behind it. A number that IS on file and fails
     * for another reason — not granted, the wrong certificate, another
     * Add-On — is still refused. One open Add-On per parent: the draft being
     * filed is that profile, so it is ignored rather than blocking itself.
     *
     * @param  array<string, mixed>  $data
     * @return CipApplication|JsonResponse|null  null means file with no parent link
     */
    private function addOnParentForFiling(Request $request, User $user, array $data, ?CipApplication $draft): CipApplication|JsonResponse|null
    {
        $cip = (string) ($data['parentCipNumber'] ?? '');
        $cor = (string) ($data['parentCorNumber'] ?? '');
        $result = AddOn::lookup($user, $cip, $cor);

        if (! ($result['ok'] ?? false)) {
            if (($result['reason'] ?? '') === 'not_found') {
                if (! $request->boolean('allowUnmatchedParent')) {
                    return response()->json([
                        'unmatchedParent' => [
                            'cipNumber' => trim($cip),
                        ],
                    ], 409);
                }

                return null;
            }

            abort(422, $result['error'] ?? 'The parent application could not be found.');
        }

        $parent = AddOn::findParent($user, $cip, $cor);
        abort_unless($parent, 422, 'The parent application could not be found.');

        if ($why = AddOn::nameMismatch($parent, $data['parentApplicantName'] ?? null)) {
            abort(422, $why);
        }

        if (AddOn::hasOpenAddOn($parent, $draft?->id)) {
            abort(422, 'An Add-On application is already in progress for this file. Finish or close it before starting another.');
        }

        return $parent;
    }

    /**
     * Everything that has changed since the caller last asked.
     *
     * The pull half of working offline (docs/offline-plan.md, phase 2). A
     * device that has been on a plane comes back, replays what it queued, and
     * then asks this for whatever moved while it was away, so the cached
     * copy on the desktop is brought up to date without re-downloading eleven
     * thousand records.
     *
     * THE CURSOR IS A PAIR, AND HAS TO BE
     *
     * `updated_at` alone cannot page: two applications saved in the same
     * second straddling a page boundary means either one is served twice or
     * one is never served at all, and the second is a record that stays
     * silently wrong on somebody's laptop. So the cursor is the timestamp AND
     * the id, and the next page is "later than that timestamp, or the same
     * timestamp with a higher id".
     *
     * NO CURSOR MEANS EVERYTHING
     *
     * A first run has nothing to catch up from, so it walks the whole set a
     * page at a time, the same loop, no separate download path to keep in
     * step with this one.
     */
    public function sync(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canReach($user), 404);

        $since = $this->cursorTime($request->query('since'));
        $after = (int) $request->query('after', 0);

        /*
         * Everything {@see record()} reads, loaded once for the page.
         *
         * It builds every row of this answer, so a relation it has to fetch
         * for itself is not one query, it is fifty. The officer names both
         * photo columns because photoUrl() falls back from one to the other,
         * and a column that was never selected reads as no photo at all.
         */
        $query = ApplicationScope::query($user, CipApplication::withTrashed())
            ->with(array_merge([
                'provider',
                'provider.company:id,logo_url',
                'client',
                'assignedOfficer:id,name,email,avatar_url,provider_avatar_url',
                'people.documents.file',
                // Person edits are open in both lanes, so every record carries
                // its pending corrections — asked per row, that was a query an
                // application.
                'pendingPersonChanges.requester:id,name',
                'pendingPersonChanges.person:id,uuid,first_name,last_name',
                'corrections.requester:id,name',
                'corrections.receiver:id,name',
                'corrections.file:id,uuid,name',
                'corrections.person:id,uuid',
            ], self::assigneeRelations()));

        if ($since !== null) {
            /*
             * `>=` on the id tie-break: the row the cursor ended on comes
             * again while its timestamp equals the cursor's, because it can
             * change AGAIN inside that instant and strictly-greater would
             * skip the second change for ever. One re-delivered record per
             * walk, absorbed by the upsert, same rule as the files cursor.
             */
            $query->where(function (Builder $q) use ($since, $after) {
                $q->where('updated_at', '>', $since)
                    ->orWhere(fn (Builder $same) => $same
                        ->where('updated_at', '=', $since)
                        ->where('id', '>=', $after));
            });
        }

        $page = $query
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(self::SYNC_PAGE)
            ->get();

        $last = $page->last();

        $live = $page->reject->trashed()->values();
        $presenter = self::presenterFor($user, $live);
        $attention = Attention::forClients($user, $live->pluck('client_id')->filter()->all());
        Review::primeTally($live);
        // A page of records, not one file: each person's next step is
        // offered without counting their documents, and the write judges,
        // the way a table row works. Counting here was a query per file.
        $this->manyRecords = true;

        return response()->json([
            'applications' => $page->map(function ($application) use ($user, $presenter, $attention) {
                if ($application->trashed()) {
                    /*
                     * A tombstone, the same contract as clients and files.
                     *
                     * The listing never shows a deleted filing, but the
                     * replica still holds the copy it caught up last time,
                     * and an absence in this page is not an instruction to
                     * drop it. Naming the gone row is what lets another
                     * device take it off the caseload.
                     */
                    return [
                        'id' => $application->uuid,
                        'clientUid' => $application->client?->uid,
                        'deleted' => true,
                        'deletedAt' => $application->deleted_at?->toIso8601String(),
                    ];
                }

                return $this->record($application, $user, $presenter, $attention);
            })->all(),
            /*
             * Where to carry on from. The caller stores this and hands it back
             * next time; it is deliberately opaque prose-free data rather than
             * a page number, because a page number means something different
             * the moment a row is written.
             */
            'cursor' => [
                'since' => $last ? $last->updated_at?->toIso8601String() : $request->query('since'),
                'after' => $last ? $last->id : $after,
            ],
            // A full page probably is not the end of the set. Saying so is
            // cheaper than a count over a scoped query that may be large.
            'more' => $page->count() === self::SYNC_PAGE,
        ]);
    }

    /**
     * A cursor timestamp, or null.
     *
     * An unparseable `since` is treated as no cursor at all rather than as an
     * error: the worst case is one device re-reading a page it already has,
     * and the alternative is a client that can never recover from a corrupt
     * value it stored itself.
     */
    private function cursorTime(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A short named slice for the right sidebar.
     *
     * Its own endpoint rather than `index` with a small perPage, because the
     * table's row is expensive in ways a fifteen-line preview never uses: the
     * listing eager-loads every family member's document slots and file rows
     * for the post-approval lanes, then computes the available transitions,
     * overrides, locked statuses and stage statuses per line. The sidebar
     * paints a face, a name, a number and a status pill. Four columns and two
     * light relations answer that, so opening any portal page costs one cheap
     * query instead of the whole caseload's paperwork.
     *
     * Scope is narrower here than on the table on purpose. {@see ApplicationScope}
     * hands an officer the firm's whole book — assignment fills their queue,
     * it does not hide a colleague's file — and section 8 keeps it that way.
     * A sidebar is not the book: it is the reader's own work, so everyone but
     * an administrator sees only the files they hold. The "mine" predicate is
     * the dashboard's, {@see Buckets} — the live assignment is the authority
     * and the denormalised column is matched too, so a queue and this list
     * never disagree about who holds a file.
     */
    public function preview(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canReach($user), 404);

        $limit = max(1, min(self::PREVIEW_MAX, (int) $request->query('limit', self::PREVIEW_MAX)));

        $query = ApplicationScope::query($user)
            ->with([
                // The main applicant only, the way the table picks it: the
                // face and the name on the row are theirs, and the rest of
                // the family is a question the sidebar never asks.
                'people' => fn ($q) => $q->where('role', CipPerson::ROLE_MAIN_APPLICANT),
                'client:id,uid,name,photo_url,user_id',
                'client.user:id,avatar_url,provider_avatar_url',
            ]);

        /*
         * Everyone but an administrator sees their own files only. Written as
         * the dashboard writes it: the cache column or a live assignment row,
         * because a file handed over this morning is held by whoever holds it
         * now, not by whoever the listing column still names.
         */
        if (! Role::isAdmin($user)) {
            $query->where(function (Builder $q) use ($user) {
                $q->where('cip_applications.assigned_officer_id', $user->id)
                    ->orWhereHas(
                        'assignments',
                        fn (Builder $a) => $a->live()->where('user_id', $user->id),
                    );
            });
        }

        /*
         * Newest movement first: a file whose status changed today is what the
         * reader came back for, and `updated_at` is what every write touches.
         * Ordered on the id as well so a page of rows saved in one migration
         * has a stable order instead of shuffling between requests.
         */
        $applications = $query
            ->orderByDesc('cip_applications.updated_at')
            ->orderByDesc('cip_applications.id')
            ->limit($limit)
            ->get();

        return response()->json([
            'applications' => $applications->map(function (CipApplication $application) {
                $main = $application->people->first();
                $client = $application->client;

                return [
                    'id' => $application->uuid,
                    'clientUid' => $client?->uid,
                    'number' => $application->displayNumber(),
                    'applicantName' => CipPerson::upperName(
                        $main
                            ? trim(($main->first_name ?? '').' '.($main->last_name ?? ''))
                            : (string) ($client?->name ?? '')
                    ) ?: '-',
                    'status' => $application->status,
                    'statusLabel' => Status::label($application->status),
                    'statusTone' => Status::tone($application->status),
                    'photo' => $this->listingPhoto($main, $client),
                ];
            })->all(),
        ]);
    }

    /**
     * The main application table (section 8).
     *
     * Its own endpoint rather than a widening of the client directory, for two
     * reasons. The directory answers with every client the reader may see —
     * eleven thousand of them, and pages in the browser; hanging an
     * application, its provider, its officer and a head-count off each of
     * those rows is the shape that put the container out of memory once
     * already. And the table lists applications, not clients: a client with no
     * application does not belong in it, and a client with two would appear
     * once.
     *
     * Paged on the server, and every column is either a column of the row or
     * an eager-loaded relation, no per-row query. Family size in particular
     * is `withCount`, because section 8 puts it on every line and `people()->count()`
     * would be one query per application to answer it.
     */
    /** Applications with something this reader has not read yet. The menu badge. */
    public function unread(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canReach($user), 404);

        return response()->json([
            'count' => Attention::unreadApplicationCount($user),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canReach($user), 404);

        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'max:32'],
            /*
             * The three the filter menu offers, each a comma-separated list.
             *
             * Lists rather than single values because the menu is checkboxes:
             * ticking New and Delayed asks for either, and a parameter that
             * could only carry one would have made the second tick silently
             * replace the first. Comma-separated rather than repeated keys so
             * the whole filter still fits in a link somebody can paste.
             *
             * The lengths are bounded because these arrive in a URL: `max:400`
             * is comfortably more than every bucket, officer and provider a
             * reader could tick at once, and small enough that a hand-typed
             * address cannot turn into a thousand-term WHERE IN.
             */
            'bucket' => ['nullable', 'string', 'max:400'],
            'assignee' => ['nullable', 'string', 'max:400'],
            'provider' => ['nullable', 'string', 'max:400'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:200'],
            /*
             * Which column, and which way.
             *
             * Applied on the server so page two of a sorted table is the next
             * fifty of the same order, not a reorder of whichever fifty this
             * page happened to hold. Unknown values are dropped in
             * {@see applyListSort()} rather than validated out, so a bookmark
             * with a typo still opens the worklist.
             */
            'sort' => ['nullable', 'string', 'max:32'],
            'dir' => ['nullable', 'string', 'max:4'],
            /*
             * Unread messages first, ahead of the column order.
             *
             * A checkbox on the table, not a filter: the other rows stay,
             * under the ones that still have mail. Applied here so page two
             * continues that order instead of re-sorting whichever fifty it holds.
             */
            'unread' => ['nullable', 'boolean'],
            // "Only My Applications": the files this reader is assigned to.
            'mine' => ['nullable', 'boolean'],
            'phase' => ['nullable', 'string', 'max:24'],
            /*
             * Add-On tab only: which of the five search options the box is
             * using. Unknown values fall through to every option rather than
             * 422, the same as a mistyped sort.
             */
            'searchBy' => ['nullable', 'string', 'max:32'],
            /*
             * Whether to measure the filter menu and the tab badges too.
             *
             * Those counts are taken over the reader's whole slice (see
             * {@see Facets}), so they cost a handful of grouped counts over
             * every row the reader may see — and they cannot change because
             * somebody clicked a column header or turned a page. The table
             * asks for them on their own, after the rows are on screen, and
             * keeps them. Deliberately NOT cached server-side: Facets explains
             * why an officer must see their own count move.
             */
            'facets' => ['nullable', 'boolean'],
            /*
             * False asks for the menu and the badges only.
             *
             * The table does not wait on them. Counting the whole book inside
             * the request that paints the rows held the skeleton up until
             * that count finished, and a live update in that wait discarded
             * the answer and asked again, so a busy firm never saw a row.
             */
            'rows' => ['nullable', 'boolean'],
        ]);

        $perPage = (int) ($data['perPage'] ?? self::LIST_PAGE);
        // Absent means yes: a caller that has not been taught to ask still
        // gets the whole answer rather than a table with no filter menu.
        // boolean() rather than a cast: the query string sends "0", and
        // (bool) "0" is true, which is how a request that asked to skip the
        // counts used to run them anyway.
        $withFacets = $request->boolean('facets', true);

        if (! $request->boolean('rows', true)) {
            return response()->json([
                'assignees' => Facets::assignees($user),
                'providers' => Facets::providers($user),
                'phaseCounts' => $this->phaseCounts($user),
            ]);
        }
        /*
         * Whether this page can contain a post-approval file, which is what
         * decides whether the family has to be loaded with it.
         *
         * Not "was post_approval asked for": familyMembersForRow() reads each
         * application's OWN phase, so All Applications, Closed and Appeals all
         * draw family rows for whatever post-approval files they contain. Read
         * as the filter, the eager load was skipped for exactly those pages
         * and every member walked to the database on its own - 118 document
         * reads and 58 file reads to draw 68 rows, against 24 queries for the
         * same rows under the post_approval filter. Only a lane that cannot
         * hold one can skip it.
         */
        $lane = $data['phase'] ?? '';
        $postApprovalList = ! in_array($lane, [Phase::PRE_APPROVAL, Phase::ADD_ON], true);

        $query = ApplicationScope::query($user)
            ->with([
                'provider:id,uuid,name,code,company_id',
                'provider.company:id,logo_url',
                'client:id,uid,name,email,phone,photo_url,initial,initial_color,user_id',
                'client.user:id,avatar_url,provider_avatar_url',
                'corrections.requester:id,name',
                'corrections.receiver:id,name',
                'corrections.file:id,uuid,name',
                'corrections.person:id,uuid',
                // Live only, with their people: the column names who holds the
                // file now, and an ended assignment is somebody who has
                // stopped. Eager, because this is fifty rows.
                'assignments' => fn ($q) => $q->live()->with('user:id,name,email,job_title,account_type,avatar_url,provider_avatar_url'),
                /*
                 * Who is on this applicant.
                 *
                 * The client's live assignments, with their people. Ended and
                 * not-yet-started ones are excluded here rather than filtered
                 * after: an assignment that has run out is not a lighter shade
                 * of assigned, it is somebody who has stopped working on this
                 * client, and section 8's column asks who is.
                 */
                'client.assignments' => fn ($q) => $q->live()
                    ->with('user:id,name,email,job_title,account_type,avatar_url,provider_avatar_url')
                    ->orderByDesc('is_primary'),
                /*
                 * Pre-approval lists need only the main applicant's name.
                 * Post-approval lists need the whole family so each member can
                 * show their own document progress in an expandable row.
                 */
                /*
                 * The people only. What an expandable row reads off their
                 * documents is loaded for the page afterwards, by
                 * loadFamilyDocuments(), and only for the files that draw one.
                 */
                /*
                 * The name on the row is the main applicant. A family is drawn
                 * only for a post-approval file, so a pre-approval row on All
                 * Applications does not need its dependents. Loading every
                 * person on every file was the page that opened the table.
                 */
                'people' => function ($q) use ($postApprovalList) {
                    $q->orderBy('id');

                    if (! $postApprovalList) {
                        $q->where('role', CipPerson::ROLE_MAIN_APPLICANT);

                        return;
                    }

                    $q->where(function ($people) {
                        $people->where('role', CipPerson::ROLE_MAIN_APPLICANT)
                            ->orWhereExists(function ($sub) {
                                $sub->selectRaw('1')
                                    ->from('cip_applications as family_apps')
                                    ->whereColumn('family_apps.id', 'cip_people.application_id')
                                    ->where('family_apps.phase', Phase::POST_APPROVAL)
                                    ->whereNull('family_apps.deleted_at');
                            });
                    });
                },
                'parent.people' => fn ($q) => $q->where('role', CipPerson::ROLE_MAIN_APPLICANT),
                'parent.client:id,name',
                'parent.provider:id,uuid,name,code',
            ])
            ->withCount('people');

        if (! empty($data['status']) && Status::isValid($data['status'])) {
            $query->where('status', $data['status']);
        }

        if (! empty($data['phase'])) {
            if ($data['phase'] === 'closed') {
                // The archive tab: finished files, whatever lane closed them, and
                // a withdrawn file is finished too.
                $query->whereIn('status', [Status::CLOSED, Status::WITHDRAWN]);
            } elseif ($data['phase'] === 'appeal') {
                /*
                 * Not a lane either. An appeal runs after a decision and from
                 * either phase, so a file being appealed is still pre- or
                 * post-approval in the column; what makes it an appeal is the
                 * status it is standing on.
                 */
                $query->whereIn('status', Status::APPEAL_LANE);
            } elseif ($data['phase'] === 'pending_correction') {
                // A file keeps its place in the lane. This tab is every file
                // with a correction still open, whichever lane it stands in.
                $query->whereHas('corrections', fn ($q) => $q->whereNull('received_at'));
            } elseif (Phase::isValid($data['phase'])) {
                $query->where('phase', $data['phase']);

                /*
                 * Lane tabs are work in flight. Closed, Withdrawn and Appeals
                 * are tabs of their own, so a file standing on one of them is not
                 * also a row of the lane it was filed in. phaseCounts() uses
                 * the same cut.
                 */
                $query->whereNotIn('status', [Status::CLOSED, Status::WITHDRAWN])
                    ->whereNotIn('status', Status::APPEAL_LANE);
            }
        }

        /*
         * A chip opening the table it counted.
         *
         * Applied by the SAME definition that measured the count, so the
         * number on the chip and the rows behind it cannot disagree, which
         * they would the moment this re-expressed a bucket as a status filter,
         * because four of them are a person as well as a status.
         *
         * A bucket that is not on this reader's dashboard was never offered to
         * them, so it answers 404 rather than an empty table: an empty table
         * says "none of these", and the truth is "not yours to ask".
         */
        $buckets = self::list($data['bucket'] ?? null);

        if ($buckets !== []) {
            $chosen = [];

            foreach ($buckets as $key) {
                $bucket = Buckets::find(
                    $user,
                    $key,
                    Phase::isValid($data['phase'] ?? '') ? $data['phase'] : null,
                );
                abort_unless($bucket, 404);
                $chosen[] = $bucket;
            }

            /*
             * Several buckets are an OR, one bucket is what it always was.
             *
             * Kept as two paths rather than collapsed into one, because
             * Buckets::apply is the single definition each count was measured
             * through, including the officer queues, which are a person as
             * well as a status. Re-expressing a set of them as one status list
             * here would be a second definition, and the first time the two
             * drifted the menu would promise rows the table could not produce.
             */
            if (count($chosen) === 1) {
                Buckets::apply($query, $chosen[0], $user);
            } else {
                $query->where(function ($q) use ($chosen, $user) {
                    foreach ($chosen as $bucket) {
                        $q->orWhere(fn ($inner) => Buckets::apply($inner, $bucket, $user));
                    }
                });
            }
        }

        /*
         * The other two narrow within the scope, never around it.
         *
         * An officer or a provider this reader cannot see simply matches
         * nothing, which is the same answer they would get for one that does
         * not exist, the listing is already scoped, so an id from outside it
         * can no more be filtered *to* than it can be read. That is the
         * portal's convention working by construction rather than by a check.
         */
        Facets::applyAssignees($query, self::list($data['assignee'] ?? null));
        Facets::applyProviders($query, self::list($data['provider'] ?? null));
        if ($request->boolean('mine')) {
            Facets::applyMine($query, (int) $user->id);
        }

        $this->applyListSearch(
            $query,
            trim($data['q'] ?? ''),
            $data['phase'] ?? null,
            $data['searchBy'] ?? null,
        );
        if ($request->boolean('unread')) {
            Attention::orderUnreadMessagesFirst($query, $user);
        }

        $this->applyListSort($query, $data['sort'] ?? null, $data['dir'] ?? null);

        $page = $query->paginate($perPage, ['*'], 'page', $data['page'] ?? 1);

        $this->loadFamilyDocuments($page->items());

        // Measured for the whole page at once, then handed to each row: the
        // dot on an applicant's face costs one query per table draw, not one
        // per applicant.
        $attention = Attention::forClients(
            $user,
            collect($page->items())->map(fn ($a) => $a->client_id)->filter()->all()
        );

        /*
         * Every checklist on the page in one grouped query.
         *
         * The status picker asks whether Apply for COR is allowed, which is a
         * question about this file's documents. Unprimed that is one COUNT per
         * row — invisible on the seed data and a hundred and fifty round trips
         * on a full page against a remote database.
         */
        Review::primeTally($page->items());

        return response()->json([
            'applications' => collect($page->items())->map(fn ($a) => $this->row($a, $user, $attention))->all(),
            'page' => $page->currentPage(),
            'lastPage' => $page->lastPage(),
            'perPage' => $page->perPage(),
            'total' => $page->total(),
            'statuses' => collect(Status::listed())->map(fn (string $s) => [
                'value' => $s,
                'label' => Status::label($s),
                'tone' => Status::tone($s),
                // Which lane owns this status, so the picker can group by it
                // rather than keeping a second copy of the rule in JS. Null
                // for the ones both lanes share.
                'lane' => Status::laneOf($s),
            ])->all(),
            'personStatuses' => PersonStatus::listed(),
            /*
             * What the filter menu can offer, and how much sits behind each.
             *
             * Sent with the listing rather than fetched separately because the
             * menu is opened from this table and nowhere else, and a second
             * round trip would mean the reader could open it before it had
             * anything to show. Measured over the whole slice rather than this
             * page, see {@see Facets}.
             */
            ...($withFacets ? [
                'assignees' => Facets::assignees($user),
                'providers' => Facets::providers($user),
                'phaseCounts' => $this->phaseCounts($user),
            ] : []),
        ]);
    }

    /**
     * How many applications sit in each workflow lane for this reader.
     *
     * Measured over the whole scoped set, not the current page or phase filter,
     * so tab badges stay honest while the table narrows.
     *
     * @return array{all: int, pre_approval: int, post_approval: int, add_on: int, closed: int, appeal: int, pending_correction: int}
     */
    private function phaseCounts(User $user): array
    {
        /*
         * One grouped read, and each application lands in exactly one tab.
         *
         * Closed and Appeals are not lanes: a closed file keeps the phase it
         * was filed in, and an appeal does too. Counting those rows inside
         * their phase AND on their own tab is why All could not be reconciled
         * with the other badges, and why a lane badge could name rows the
         * lane did not show (a closed Add-On stayed in the Add-On total after
         * the tab had moved it to Closed).
         *
         * All is the sum of those exclusive buckets, which is also the number
         * of applications this reader may see. The lane queries above use the
         * same cut, so a badge and the table behind it count the same rows.
         */
        $rows = ApplicationScope::query($user)
            ->selectRaw('phase, status, COUNT(*) as aggregate')
            ->groupBy('phase', 'status')
            ->get();

        $pre = 0;
        $post = 0;
        $addon = 0;
        $closed = 0;
        $appeal = 0;

        foreach ($rows as $row) {
            $n = (int) $row->aggregate;
            $status = (string) $row->status;

            if (in_array($status, [Status::CLOSED, Status::WITHDRAWN], true)) {
                $closed += $n;

                continue;
            }

            if (in_array($status, Status::APPEAL_LANE, true)) {
                $appeal += $n;

                continue;
            }

            match ((string) $row->phase) {
                Phase::POST_APPROVAL => $post += $n,
                Phase::ADD_ON => $addon += $n,
                default => $pre += $n,
            };
        }

        $pending = (int) ApplicationScope::query($user)
            ->whereHas('corrections', fn ($q) => $q->whereNull('received_at'))
            ->count();

        return [
            'all' => $pre + $post + $addon + $closed + $appeal,
            'pre_approval' => $pre,
            'post_approval' => $post,
            'add_on' => $addon,
            'closed' => $closed,
            'appeal' => $appeal,
            'pending_correction' => $pending,
        ];
    }

    /**
     * One comma-separated filter parameter as a list of values.
     *
     * Blanks are dropped rather than passed on: "a,,b" is what a browser sends
     * when the last tick is cleared without rebuilding the string, and an
     * empty term would otherwise become a filter matching nothing at all.
     *
     * @return list<string>
     */
    private static function list(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('trim', explode(',', $raw)),
            fn (string $value) => $value !== '',
        )));
    }

    /**
     * Section 7's search, on the table it lists: number, applicant, or provider.
     *
     * The numbers are matched from the start, a number is typed to find one
     * record, while a name is matched anywhere, because people search on a
     * surname as readily as a first name. A provider code is matched exactly:
     * it is three or four characters, and matching it anywhere would have
     * every code hit half the table.
     */
    private function applyListSearch($query, string $term, ?string $phase = null, ?string $searchBy = null): void
    {
        if ($term === '') {
            return;
        }

        $prefix = mb_strtolower(addcslashes($term, '\\%_')).'%';
        $anywhere = '%'.mb_strtolower(addcslashes($term, '\\%_')).'%';
        $code = mb_strtolower(trim($term));
        $addon = $phase === Phase::ADD_ON;
        $field = $addon && in_array($searchBy, self::ADDON_SEARCH, true) ? $searchBy : null;

        $query->where(function (Builder $q) use ($prefix, $anywhere, $code, $addon, $field, $term) {
            if ($addon) {
                $this->applyAddOnListSearch($q, $field, $prefix, $anywhere, $term);

                return;
            }

            $q->whereRaw('LOWER(cip_applications.internal_number) LIKE ?', [$prefix])
                ->orWhereRaw('LOWER(cip_applications.cip_number) LIKE ?', [$prefix])
                // A number the file wore before it changed firm: still what
                // every letter and invoice sent before the move calls it.
                ->orWhereIn('cip_applications.id', Applications::previouslyNumbered($term))
                ->orWhereHas('client', fn (Builder $c) => $c
                    ->whereRaw('LOWER(clients.name) LIKE ?', [$anywhere]))
                ->orWhereHas('people', fn (Builder $p) => $p
                    ->whereRaw("LOWER(first_name || ' ' || last_name) LIKE ?", [$anywhere]))
                ->orWhereHas('provider', fn (Builder $v) => $v
                    ->whereRaw('LOWER(cip_providers.name) LIKE ?', [$anywhere])
                    ->orWhereRaw('LOWER(cip_providers.code) = ?', [$code]));
        });
    }

    /**
     * Add-On tab search: the five options the brief names, and only those.
     *
     * Parent CIP, COR and main-applicant name are the granted file this
     * Add-On hangs off, not columns on the Add-On row itself.
     */
    private function applyAddOnListSearch(Builder $query, ?string $field, string $prefix, string $anywhere, string $term = ''): void
    {
        foreach ($field ? [$field] : self::ADDON_SEARCH as $which) {
            $query->orWhere(function (Builder $q) use ($which, $prefix, $anywhere, $term) {
                $this->constrainAddOnSearchField($q, $which, $prefix, $anywhere, $term);
            });
        }
    }

    private function constrainAddOnSearchField(Builder $query, string $field, string $prefix, string $anywhere, string $term = ''): void
    {
        $role = CipPerson::ROLE_MAIN_APPLICANT;

        match ($field) {
            // Its reference now, or the one it wore before it changed firm.
            'addon_number' => $query->where(fn (Builder $q) => $q
                ->whereRaw('LOWER(cip_applications.internal_number) LIKE ?', [$prefix])
                ->when(trim($term) !== '', fn (Builder $w) => $w->orWhereIn(
                    'cip_applications.id',
                    Applications::previouslyNumbered($term),
                ))),
            'cip_number' => $query->whereRaw(
                'EXISTS (SELECT 1 FROM cip_applications AS parents WHERE parents.id = cip_applications.parent_application_id AND parents.deleted_at IS NULL AND LOWER(parents.cip_number) LIKE ?)',
                [$prefix]
            ),
            'cor_number' => $query->whereRaw(
                'EXISTS (SELECT 1 FROM cip_applications AS parents WHERE parents.id = cip_applications.parent_application_id AND parents.deleted_at IS NULL AND LOWER(parents.cor_number) LIKE ?)',
                [$prefix]
            ),
            'main_applicant' => $query->where(function (Builder $q) use ($anywhere, $role) {
                $q->whereRaw(
                    "EXISTS (SELECT 1 FROM cip_people WHERE cip_people.application_id = cip_applications.parent_application_id AND cip_people.role = ? AND cip_people.deleted_at IS NULL AND LOWER(first_name || ' ' || last_name) LIKE ?)",
                    [$role, $anywhere]
                )->orWhereRaw(
                    'EXISTS (SELECT 1 FROM cip_applications AS parents INNER JOIN clients ON clients.id = parents.client_id AND clients.deleted_at IS NULL WHERE parents.id = cip_applications.parent_application_id AND parents.deleted_at IS NULL AND LOWER(clients.name) LIKE ?)',
                    [$anywhere]
                );
            }),
            'addon_applicant' => $query->where(function (Builder $q) use ($anywhere, $role) {
                $q->whereHas('client', fn (Builder $c) => $c
                    ->whereRaw('LOWER(clients.name) LIKE ?', [$anywhere]))
                    ->orWhereHas('people', fn (Builder $p) => $p
                        ->where('role', $role)
                        ->whereRaw("LOWER(first_name || ' ' || last_name) LIKE ?", [$anywhere]));
            }),
            default => null,
        };
    }

    /**
     * Order the listing the way a column header asked.
     *
     * Subqueries rather than joins: a person or assignment join would multiply
     * rows, and a page of fifty would silently skip applications. No sort
     * stays newest-first, the table is a worklist, and the application filed
     * this morning is the one somebody is looking for.
     */
    private function applyListSort(Builder $query, ?string $sort, ?string $dir): void
    {
        if ($sort === null || $sort === '' || ! in_array($sort, self::LIST_SORTS, true)) {
            $query->orderByDesc('cip_applications.id');

            return;
        }

        $dir = strtolower((string) $dir) === 'asc' ? 'asc' : 'desc';

        match ($sort) {
            'number' => $this->orderByNullable(
                $query,
                'LOWER(COALESCE(cip_applications.cip_number, cip_applications.internal_number))',
                $dir,
            ),
            'cip' => $this->orderByNullable($query, $this->parentColumnSql('cip_number'), $dir),
            'cor' => $this->orderByNullable($query, $this->parentColumnSql('cor_number'), $dir),
            'main_applicant' => $this->orderByNullable($query, $this->parentApplicantNameSql(), $dir),
            'applicant' => $this->orderByNullable($query, $this->mainApplicantNameSql(), $dir),
            'relationship' => $this->orderByNullable($query, $this->addOnRelationshipSql(), $dir),
            // When the application entered the portal. Not submitted_at,
            // which is the day an administrator recorded the Unit's receipt.
            'filed' => $this->orderByNullable($query, 'cip_applications.created_at', $dir),
            'submitted' => $this->orderByNullable($query, 'cip_applications.submitted_at', $dir),
            'provider' => $this->orderByNullable(
                $query,
                '(SELECT LOWER(name) FROM cip_providers WHERE cip_providers.id = cip_applications.provider_id AND cip_providers.deleted_at IS NULL LIMIT 1)',
                $dir,
            ),
            'contact' => $this->orderByNullable(
                $query,
                '(SELECT LOWER(name) FROM clients WHERE clients.id = cip_applications.client_id AND clients.deleted_at IS NULL LIMIT 1)',
                $dir,
            ),
            'email' => $this->orderByNullable(
                $query,
                '(SELECT LOWER(email) FROM clients WHERE clients.id = cip_applications.client_id AND clients.deleted_at IS NULL LIMIT 1)',
                $dir,
            ),
            'investment' => $query->orderByRaw($this->investmentOrderSql().' '.$dir),
            'family' => $query->orderByRaw('people_count '.$dir),
            'status' => $query->orderByRaw($this->statusOrderSql().' '.$dir),
            'assigned' => $this->orderByNullable($query, $this->assignedNameSql(), $dir, $this->assignedNameBindings()),
            default => $query->orderByDesc('cip_applications.id'),
        };

        // Equals keep newest-first so paging a column of identical names does
        // not reshuffle them between requests.
        $query->orderByDesc('cip_applications.id');
    }

    /** Empty cells trail the named ones, in either direction. */
    private function orderByNullable(Builder $query, string $sql, string $dir, array $bindings = []): void
    {
        $query->orderByRaw('('.$sql.') IS NULL', $bindings)
            ->orderByRaw($sql.' '.$dir, $bindings);
    }

    private function mainApplicantNameSql(): string
    {
        return "(SELECT LOWER(first_name || ' ' || last_name) FROM cip_people WHERE cip_people.application_id = cip_applications.id AND cip_people.role = ".self::sqlString(CipPerson::ROLE_MAIN_APPLICANT).' AND cip_people.deleted_at IS NULL LIMIT 1)';
    }

    /*
     * Sorted the way the column is READ: the linked parent's number when one
     * resolved, otherwise what the agent typed. The row shows the typed answer
     * when no file matched, and sorting off the join alone ranked every one of
     * those as blank — the column and its own sort disagreeing.
     */
    private function parentColumnSql(string $column): string
    {
        $column = in_array($column, ['cip_number', 'cor_number'], true) ? $column : 'cip_number';
        $typed = $column === 'cor_number' ? 'parent_cor_number' : 'parent_cip_number';

        return 'COALESCE('
            .'(SELECT LOWER('.$column.') FROM cip_applications AS parents WHERE parents.id = cip_applications.parent_application_id AND parents.deleted_at IS NULL LIMIT 1), '
            .'LOWER(cip_applications.'.$typed.'))';
    }

    private function parentApplicantNameSql(): string
    {
        return 'COALESCE('
            ."(SELECT LOWER(first_name || ' ' || last_name) FROM cip_people WHERE cip_people.application_id = cip_applications.parent_application_id AND cip_people.role = ".self::sqlString(CipPerson::ROLE_MAIN_APPLICANT).' AND cip_people.deleted_at IS NULL LIMIT 1), '
            .'LOWER(cip_applications.parent_applicant_name))';
    }

    private function addOnRelationshipSql(): string
    {
        return '(SELECT LOWER(relationship) FROM cip_people WHERE cip_people.application_id = cip_applications.id AND cip_people.role = '.self::sqlString(CipPerson::ROLE_MAIN_APPLICANT).' AND cip_people.deleted_at IS NULL LIMIT 1)';
    }

    /**
     * The first live assignee's name, the same person the column leads with.
     *
     * Live window copied from {@see ClientAssignment::scopeLive()} rather than
     * joined, so a client with two officers does not become two rows.
     */
    private function assignedNameSql(): string
    {
        return '(SELECT LOWER(users.name) FROM client_assignments INNER JOIN users ON users.id = client_assignments.user_id AND users.deleted_at IS NULL WHERE client_assignments.client_id = cip_applications.client_id AND client_assignments.status = ? AND (client_assignments.starts_at IS NULL OR client_assignments.starts_at <= ?) AND (client_assignments.ends_at IS NULL OR client_assignments.ends_at > ?) ORDER BY client_assignments.is_primary DESC, client_assignments.id ASC LIMIT 1)';
    }

    /** @return list<mixed> */
    private function assignedNameBindings(): array
    {
        $now = now();

        return [ClientAssignment::STATUS_ACTIVE, $now, $now];
    }

    /** Lifecycle order, so Status sorts as the chips read rather than A–Z. */
    private function statusOrderSql(): string
    {
        $whens = [];
        foreach (Status::listed() as $i => $status) {
            $whens[$status] = $i;
        }
        $whens[Status::DRAFT] = $whens[Status::NEW] ?? 0;

        return self::sqlCase('cip_applications.status', $whens);
    }

    /** The form's own option order, not the stored code alphabetically. */
    private function investmentOrderSql(): string
    {
        $whens = [];
        foreach (array_keys(InvestmentType::ALL) as $i => $value) {
            $whens[$value] = $i;
        }

        return self::sqlCase('cip_applications.investment_type', $whens);
    }

    /** @param  array<string, int>  $whens */
    private static function sqlCase(string $column, array $whens): string
    {
        $sql = 'CASE '.$column;
        foreach ($whens as $value => $index) {
            $sql .= ' WHEN '.self::sqlString((string) $value).' THEN '.(int) $index;
        }

        return $sql.' ELSE '.count($whens).' END';
    }

    private static function sqlString(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    /**
     * One row of section 8, and only what section 8 asks for.
     *
     * Deliberately not {@see record()}: that is the whole application with
     * every person and their checklists, which is the right answer for a
     * profile and a hundred times too much for a table of fifty lines.
     */
    /**
     * @param  array<int, array{comments: int, mentionsMe: bool, messages: int}>  $attention
     */
    private function row($application, User $viewer, array $attention = []): array
    {
        $main = $application->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT)
            ?? $application->people->first();
        $client = $application->client;

        return [
            'id' => $application->uuid,
            'clientUid' => $client?->uid,
            // Null unless something on this client's file is waiting for this
            // reader — see Cip\Attention. Absent means "draw nothing".
            'attention' => $client ? ($attention[$client->id] ?? null) : null,
            'number' => $application->displayNumber(),
            'internalNumber' => $application->internal_number,
            'cipNumber' => $application->cip_number,
            // Not a column section 8 draws: it is how the status picker tells a first
            // submission from a file going back to the Unit with its query
            // answered, and asks for the CIP number and the day only for the
            // first. Read off the row, so it costs nothing.
            'submittedAt' => $application->submitted_at?->toDateString(),
            'submittedBy' => $application->submitted_by,
            // When this application entered the portal. created_at is written
            // once and is not moved when status or the Unit submission date
            // changes. A draft has not been filed yet.
            'filedAt' => $application->status === Status::DRAFT
                ? null
                : $application->created_at?->toIso8601String(),
            // The face on the row: the person's passport portrait first
            // (Add-On applicants keep theirs on the CipPerson), then the hub
            // client's copy, then a portal login avatar when that is all there is.
            'photo' => $this->listingPhoto($main, $client),
            'applicantName' => CipPerson::upperName(
                $main
                    ? trim(($main->first_name ?? '').' '.($main->last_name ?? ''))
                    : (string) ($client?->name ?? '')
            ) ?: '-',
            'provider' => $application->provider?->name,
            'providerLogo' => $application->provider?->company?->logo_url,
            /*
             * Who to contact about this application.
             *
             * The client record's own contact, which for a provider-referred
             * application is the person the firm deals with there and for a
             * private client is the applicant. Not `unit_contact`, that is
             * the government's officer, a different question that section 8 does not
             * ask on this row.
             */
            'contactPerson' => CipPerson::upperName($client?->name),
            'contactEmail' => $client?->contactEmail(),
            'investmentType' => InvestmentType::display(
                $application->investment_type,
                $application->investment_type_other,
            ),
            // "1 Main Applicant + 1 Sponsor + 4 Dependents = F6" (section 8).
            'familySize' => (int) $application->people_count,
            'familyLabel' => 'F'.max(1, (int) $application->people_count),
            'status' => $application->status,
            'statusLabel' => Status::label($application->status),
            'statusTone' => Status::tone($application->status),
            'locked' => $application->isLocked(),
            'corLocked' => $application->isCorLocked(),
            ...Stages::into($application, $viewer),
            'phase' => $application->phase ?? Phase::PRE_APPROVAL,
            'phaseLabel' => Phase::label($application->phase ?? Phase::PRE_APPROVAL),
            'isClientProfile' => $application->isClientProfile(),
            'corNumber' => $application->cor_number,
            'relationship' => $application->isAddOn() ? ($main?->relationship) : null,
            'relationshipLabel' => $application->isAddOn()
                ? (AddOn::relationshipLabel($main?->relationship) ?: null)
                : null,
            ...AddOn::payload($application),
            ...Corrections::payload($application, $viewer),
            'availableTransitions' => $this->transitions($application, $viewer, forListing: true),
            'availableOverrides' => $this->overrides($application, $viewer, forListing: true),
            'lockedStatuses' => $this->lockedStatuses($application, $viewer, forListing: true),
            'canDelete' => CipAccess::canDelete($viewer, $application),
            'canRequestDeletion' => CipAccess::canRequestDeletion($viewer, $application),
            'deletionRequest' => $this->deletionRequest($application, $viewer),
            'canTransferProvider' => CipAccess::canTransferProvider($viewer),
            'providerId' => $application->provider?->uuid,
            'providerCode' => $application->provider?->code,
            'stageStatuses' => $this->statusChoices(Engine::stageStatuses($application, $viewer)),
            'assignedTo' => $this->assignees($application),
            'familyMembers' => $this->familyMembersForRow($application, $viewer),
            'sortKeys' => $this->sortKeys($application, $main, $client),
        ];
    }

    /**
     * What each sortable column orders this row by.
     *
     * A lane that fits in one page is sorted by the browser, so a header
     * click costs no round trip - but it has to sort the way the server does,
     * and the server's ordering is {@see applyListSort()}. These keys are that
     * ordering written out per row: lower-cased text where the SQL lower-cases,
     * the lifecycle index for status and the form's option index for the
     * investment type where the SQL uses a CASE, and null where the column has
     * nothing, which the browser puts last exactly as {@see orderByNullable()}
     * does. Everything here is read off relations the listing already loaded;
     * no query runs.
     *
     * @return array<string, string|int|null>
     */
    private function sortKeys($application, ?CipPerson $main, $client): array
    {
        $lower = fn ($value) => $value === null ? null : mb_strtolower((string) $value);

        $statusOrder = array_flip(Status::listed());
        $statusOrder[Status::DRAFT] = $statusOrder[Status::NEW] ?? 0;
        $investmentOrder = array_flip(array_keys(InvestmentType::ALL));

        // The same person the Assigned column leads with: the client's first
        // live assignment, primary first, and only the client's - the SQL
        // this mirrors reads client_assignments alone.
        $assigned = $client?->relationLoaded('assignments')
            ? $client->assignments->first(fn ($a) => $a->user !== null)?->user?->name
            : null;

        $parent = $application->relationLoaded('parent') ? $application->parent : null;
        $parentMain = $parent?->relationLoaded('people')
            ? $parent->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT)
            : null;

        return [
            'number' => $lower($application->cip_number ?? $application->internal_number),
            'applicant' => $main ? $lower($main->first_name.' '.$main->last_name) : null,
            'filed' => $application->status === Status::DRAFT
                ? null
                : $application->created_at?->toIso8601String(),
            'submitted' => $application->submitted_at?->toDateString(),
            'provider' => $lower($application->provider?->name),
            'contact' => $lower($client?->name),
            'email' => $lower($client?->email),
            'investment' => $investmentOrder[$application->investment_type] ?? count($investmentOrder),
            'family' => (int) $application->people_count,
            'status' => $statusOrder[$application->status] ?? count(Status::listed()),
            'assigned' => $lower($assigned),
            'cip' => $lower($parent?->cip_number ?? $application->parent_cip_number),
            'cor' => $lower($parent?->cor_number ?? $application->parent_cor_number),
            'main_applicant' => $lower(
                $parentMain ? $parentMain->first_name.' '.$parentMain->last_name : $application->parent_applicant_name,
            ),
            'relationship' => $lower($main?->relationship),
        ];
    }

    /**
     * What the expandable family rows on this page read, and nothing more.
     *
     * A family row is drawn for a post-approval file and for no other, and
     * it reads three things off a person's documents: which slots there are,
     * which are filled, and the file behind the passport photo.
     *
     * The listing used to eager-load `people.documents.file` for the whole
     * page instead: every document of every person on every application, and
     * a full `files` row behind each. On All Applications, the tab the page
     * opens on, that was some sixteen thousand documents and eleven thousand
     * files to draw eighty-five lines, most of them for pre-approval files
     * whose rows do not expand at all. It was twenty times the cost of the
     * Pre-Approval tab for the same table, and it is why the table sat on its
     * skeleton.
     *
     * So: the slots as five narrow columns, for the people who are drawn, and
     * the one file each of them can show. Still a fixed number of queries
     * whatever the page holds.
     *
     * @param  array<int, CipApplication>  $applications
     */
    private function loadFamilyDocuments(array $applications): void
    {
        $people = collect($applications)
            ->filter(fn ($application) => $application->relationLoaded('people')
                && ($application->phase ?? Phase::PRE_APPROVAL) === Phase::POST_APPROVAL)
            ->flatMap(fn ($application) => $application->people);

        if ($people->isEmpty()) {
            return;
        }

        $slots = CipDocument::query()
            ->whereIn('person_id', $people->pluck('id'))
            ->orderBy('id')
            ->get(['id', 'person_id', 'requirement_id', 'type', 'file_id'])
            ->groupBy('person_id');

        $photoFileIds = $slots->flatten(1)
            ->where('type', DocumentTypes::PASSPORT_PHOTO)
            ->pluck('file_id')
            ->filter()
            ->unique();

        // Trashed too, as the slot's own relation reads it.
        $photos = $photoFileIds->isEmpty()
            ? collect()
            : FileItem::withTrashed()->whereIn('id', $photoFileIds)->get()->keyBy('id');

        foreach ($people as $person) {
            $own = $slots->get($person->id) ?? (new CipDocument)->newCollection();

            foreach ($own as $slot) {
                if ($slot->type === DocumentTypes::PASSPORT_PHOTO) {
                    $slot->setRelation('file', $slot->file_id ? $photos->get($slot->file_id) : null);
                }
            }

            $person->setRelation('documents', $own);
        }
    }

    /**
     * Post-approval family members for an expandable table row.
     *
     * Each person carries their own checklist status (derived from document
     * slots until dedicated post-approval statuses are defined), plus photo
     * and document progress for the expandable row.
     *
     * @return list<array{id:string,role:string,label:string,name:string,profileTab:string,photo:?string,passportPhotoUrl:?string,status:string,statusLabel:string,statusTone:string,docFiled:int,docTotal:int,docPending:int}>
     */
    private function familyMembersForRow(CipApplication $application, User $viewer): array
    {
        if (($application->phase ?? Phase::PRE_APPROVAL) !== Phase::POST_APPROVAL) {
            return [];
        }

        $phase = Phase::POST_APPROVAL;
        $roles = [
            CipPerson::ROLE_MAIN_APPLICANT => 0,
            CipPerson::ROLE_SPONSOR => 1,
            CipPerson::ROLE_DEPENDENT => 2,
        ];

        return $application->people
            ->sortBy(fn (CipPerson $person) => [
                $roles[$person->role] ?? 3,
                $person->dependent_ordinal ?? 0,
                $person->id,
            ])
            ->values()
            ->map(function (CipPerson $person) use ($phase, $viewer, $application) {
                $person->setRelation('application', $application);
                $progress = $this->documentProgress($person, $phase);

                $photoFile = $person->documents
                    ->firstWhere('type', DocumentTypes::PASSPORT_PHOTO)?->file;

                return [
                    'id' => $person->uuid,
                    'role' => $person->role,
                    'label' => Dependents::label($person),
                    'ageBracketLabel' => ApplicantType::ageBracketLabel($person),
                    'name' => $person->fullName(),
                    'profileTab' => $this->profileTabForPerson($person),
                    ...$this->personPhotoUrls($person, $photoFile),
                    // A table row has not counted this person's documents,
                    // so a submission step is offered and the write judges.
                    ...PersonStatus::present($person, $application, $viewer, forListing: true),
                    ...$progress,
                ];
            })
            ->all();
    }

    /** @return Collection<int, CipDocument> */
    private function documentsForPhase(CipPerson $person, string $phase)
    {
        $allowed = Requirements::forPhase(ApplicantType::for($person), $phase, $person->application, $person)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $docs = $person->relationLoaded('documents')
            ? $person->documents
            : $person->documents()->get();

        return $docs->filter(function ($slot) use ($allowed) {
            if ($slot->requirement_id === null) {
                return true;
            }

            return in_array((int) $slot->requirement_id, $allowed, true);
        });
    }

    /** @return array{docFiled:int,docTotal:int,docPending:int} */
    private function documentProgress(CipPerson $person, string $phase): array
    {
        $docs = $this->documentsForPhase($person, $phase);
        $total = $docs->count();
        $filed = $docs->filter(fn ($slot) => $slot->file_id !== null)->count();

        return [
            'docFiled' => $filed,
            'docTotal' => $total,
            'docPending' => max(0, $total - $filed),
        ];
    }

    private function profileTabForPerson(CipPerson $person): string
    {
        return match ($person->role) {
            CipPerson::ROLE_MAIN_APPLICANT => 'applicant',
            CipPerson::ROLE_SPONSOR => 'sponsor',
            default => 'dependents',
        };
    }

    /**
     * The next moves this reader may drive, what a status chip offers.
     *
     * The engine's list, not a second reading of the map, so a choice the
     * chip draws is one the status endpoint would accept.
     *
     * @return list<array{value:string,label:string,tone:string}>
     */
    private function transitions($application, User $viewer, bool $forListing = false): array
    {
        return collect(Engine::availableTransitions($application, $viewer, $forListing))
            ->map(fn (string $status) => [
                'value' => $status,
                'label' => Status::label($status),
                'tone' => Status::tone($status),
            ])->values()->all();
    }

    /**
     * Administrator-only jumps off the lifecycle map, each marked forward
     * (a step ahead, confirmed like any move) or not (an override).
     *
     * @return list<array{value:string,label:string,tone:string,forward:bool}>
     */
    private function overrides($application, User $viewer, bool $forListing = false): array
    {
        return Engine::overrideChoices($application, $viewer, $forListing);
    }

    /**
     * The same jumps, shown locked, for a reader who may not set them.
     * Empty for administrators and CRO / Reviewing officers, who get these
     * as {@see overrides()} instead.
     *
     * @return list<array{value:string,label:string,tone:string}>
     */
    private function lockedStatuses($application, User $viewer, bool $forListing = false): array
    {
        return $this->statusChoices(Engine::lockedStatuses($application, $viewer, $forListing));
    }

    /**
     * @param  list<string>  $statuses
     * @return list<array{value:string,label:string,tone:string}>
     */
    private function statusChoices(array $statuses): array
    {
        return collect($statuses)
            ->map(fn (string $status) => [
                'value' => $status,
                'label' => Status::label($status),
                'tone' => Status::tone($status),
            ])->values()->all();
    }

    /**
     * Who section 8's "Assigned To" column names.
     *
     * Two sources, and the order matters. An application will carry its own
     * officer once the review workflow assigns one (phase 6); until then the
     * honest answer is the staff assigned to the CLIENT, which the hub has
     * recorded all along and which is who actually picks up the phone about
     * this applicant today. Showing "Unassigned" over a client with three
     * named people on them would be the table calling the firm's own records
     * a blank.
     *
     * A list rather than a name: a client can have a case officer and a
     * reviewer, and picking one of them to display would be the column
     * quietly choosing whose work counts.
     *
     * `roles` is who they are (job title, else account type), not the CIP
     * job they were handed the file as. That job is reviewing officer for
     * almost everyone, and the hover card would otherwise name every
     * colleague the same.
     *
     * @return list<array{name:string|null,first:string|null,email:string|null,avatar:string|null,userId:int,roles:list<string>}>
     */
    private function assignees($application): array
    {
        /*
         * Who is on this client, which is the same list the profile's Assigned
         * tab shows and edits.
         *
         * One record, deliberately. The tab and this column used to read
         * different tables, so staff put on from one place were invisible in
         * the other, and assigning somebody the column already named (because
         * they were on the client) changed the database and nothing on screen.
         * They are now the same rows: assign in either place and both follow.
         *
         * Live only. An assignment that has ended is not a lighter shade of
         * assigned, that person has stopped working on this, and section 8's column
         * asks who is.
         */
        $person = fn ($a) => [
            'name' => $a->user->name,
            'first' => Str::of($a->user->name)->trim()->explode(' ')->first(),
            'email' => $a->user->email,
            'avatar' => $a->user->photoUrl(),
            'userId' => $a->user_id,
            'roles' => array_values(array_filter([$a->user->roleName()])),
        ];

        if ($application->client !== null) {
            $fromClient = collect($application->client->assignments)
                ->filter(fn ($a) => $a->user !== null)
                ->map($person)
                ->values()
                ->all();

            if ($fromClient !== []) {
                return $fromClient;
            }
        }

        /*
         * No client record at all, nothing to share a list with.
         *
         * The application's own assignments answer instead. This cannot bring
         * back the bug the merge fixed: that came from a client's staff
         * standing in for officers on the file, and here there is no client
         * for anybody to stand in from.
         */
        return $application->assignments
            ->filter(fn ($a) => $a->user !== null)
            ->map($person)
            ->values()
            ->all();
    }

    /** One application, if this reader may see it. */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $application = ApplicationScope::findOrFail($request->user(), $uuid);

        if ($application->folder_id === null) {
            Tree::provision($application, $request->user());
        } else {
            Tree::provisionAdditionalDrawers($application, $request->user());
            if (($application->phase ?? '') === Phase::ADD_ON) {
                Tree::provisionAddOnDrawers($application, $request->user());
            }
        }
        if (($application->phase ?? Phase::PRE_APPROVAL) === Phase::POST_APPROVAL) {
            Tree::provisionPostApproval($application, $request->user());
        }
        $application->refresh();

        /*
         * A draft minted the hub as "Application {number}" before the
         * applicant had a name. Opening the file is when the profile draws
         * that name, so this is the moment to follow the person.
         */
        Tree::syncClientName($application);

        /*
         * The checklist is settled on the read that opens ONE file, so the
         * detail tabs always show the templates as they stand, however a
         * template arrived, a seeder and an import included. Materialise is
         * idempotent and writes nothing when nothing changed, so this read
         * stays a read on every open-and-look. Deliberately NOT done on
         * sync() or index(): those serve fifty applications a page, and when
         * the templates HAVE moved, a per-row write there would touch every
         * application on the page, and the sync cursor answers "which
         * applications moved since?" from exactly that timestamp.
         */
        Requirements::materialiseApplication($application);
        // And the people on it stand where the file and their documents put
        // them. Like the line above this writes only when the answer has
        // changed, so a requirement an administrator added since the last
        // open cannot leave a person, or an unconfirmed Apply for COR, on a
        // status the checklist no longer supports.
        Settlement::afterChecklistChange($application);
        DocumentSlots::placeHomelessFiles($application, $request->user());
        $application->unsetRelation('people');

        return response()->json([
            'application' => $this->record($application, $request->user()),
        ]);
    }

    /**
     * Take an application off the caseload.
     *
     * Draft or filed, the file is soft-deleted so it can be restored from
     * the recycle bin. The client it was for is left standing — deleting an
     * application is not deleting the person.
     *
     * Already gone is success, not 404. A second click, a retry after the
     * first write landed, and a live echo that refetches while the first
     * request is still open must not toast an error for a file the table
     * already dropped.
     */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $application = $this->removalTarget($request, $uuid);

        if ($application->trashed()) {
            return response()->json(['status' => 'ok']);
        }

        // Deleting a file somebody asked to have deleted is the yes.
        $requester = $application->deletion_requested_at !== null ? $application->deletionRequester : null;

        Removal::delete($application, $request->user());

        if ($requester !== null) {
            Notices::deletionDecided($application, $requester, $request->user(), true);
        }

        return response()->json(['status' => 'ok']);
    }

    /** Put a file back on the caseload from the recycle bin. */
    public function restore(Request $request, string $uuid): JsonResponse
    {
        $application = $this->removalTarget($request, $uuid);

        if ($application->trashed()) {
            Removal::restore($application, $request->user());
        }

        return response()->json(['status' => 'ok']);
    }

    /** Erase a numbered file that is already in the recycle bin. */
    public function purge(Request $request, string $uuid): JsonResponse
    {
        $application = $this->removalTarget($request, $uuid);
        abort_unless($application->trashed(), 404);

        Removal::purge($application, $request->user());

        return response()->json(['status' => 'ok']);
    }

    /** An application this reader may take off the caseload, including trashed. */
    private function removalTarget(Request $request, string $uuid): CipApplication
    {
        $user = $request->user();
        abort_unless(CipAccess::canCreate($user), 404);

        $application = CipApplication::withTrashed()->where('uuid', $uuid)->first();
        abort_unless($application, 404);

        $inScope = ApplicationScope::query($user, CipApplication::withTrashed())
            ->whereKey($application->id)
            ->exists();
        $ownDraft = $application->status === Status::DRAFT
            && (int) $application->created_by === (int) $user->id;
        abort_unless($inScope || $ownDraft, 404);
        abort_unless(CipAccess::canDelete($user, $application), 404);

        return $application;
    }

    /**
     * The open request to delete this file, if there is one: who asked, when,
     * why, and whether the reader is the one who asked (they may withdraw).
     * Null when nobody has asked, which is nearly every row.
     */
    private function deletionRequest(CipApplication $application, User $viewer): ?array
    {
        if ($application->deletion_requested_at === null) {
            return null;
        }

        return [
            'requestedAt' => $application->deletion_requested_at->toIso8601String(),
            'requestedBy' => $application->deletionRequester?->name,
            'reason' => $application->deletion_request_reason,
            'mine' => (int) $application->deletion_requested_by === (int) $viewer->id,
        ];
    }

    /** The application record shape, for controllers that update and re-read. */
    public function showRecord(CipApplication $application, User $user): array
    {
        Requirements::materialiseApplication($application);
        // And the people on it stand where the file and their documents put
        // them. Like the line above this writes only when the answer has
        // changed, so a requirement an administrator added since the last
        // open cannot leave a person, or an unconfirmed Apply for COR, on a
        // status the checklist no longer supports.
        Settlement::afterChecklistChange($application);
        $application->unsetRelation('people');

        return $this->record($application->fresh(), $user);
    }

    /**
     * The application a client's profile is showing.
     *
     * Answered as null rather than 404 when there is none: a client can exist
     * without one, imported, or created by hand, and the profile asking
     * "which application is this person's" deserves "none yet" rather than an
     * error it has to special-case.
     */
    public function forClient(Request $request, string $uid): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canReach($user), 404);

        /*
         * Scoped on the application, not the client.
         *
         * ClientScope answers "may you see this client", which is about hub
         * assignments and would refuse an officer looking at an application
         * they are perfectly entitled to work on. What governs here is CIP
         * reach, and ApplicationScope is what holds it, an application this
         * reader may not see comes back as none, which is what they would be
         * told anyway.
         */
        /*
         * Resolved THROUGH the scope, not beside it.
         *
         * Looking the client up first and scoping only the application told a
         * reader two different things: a uid nobody holds answered 404, and a
         * uid held by somebody they may not see answered 200 with null. That
         * difference is enumerable, and client uids are name slugs, so any
         * account that passes canReach, a contact at a rival firm included,
         * could have walked a list of names and learned which of them are the
         * firm's clients.
         *
         * One query, one answer: no application in your slice for that uid
         * reads the same whether the person exists or not.
         */
        $application = ApplicationScope::query($user)
            ->whereHas('client', fn ($q) => $q->where('uid', $uid))
            ->latest('id')
            ->first();

        // The client profile is the other detail read, settled here for the
        // same reason show() settles it, and kept off the fifty-row pages for
        // the same reason too.
        if ($application) {
            if ($application->folder_id === null) {
                Tree::provision($application, $user);
            } else {
                Tree::provisionAdditionalDrawers($application, $user);
                if (($application->phase ?? '') === Phase::ADD_ON) {
                    Tree::provisionAddOnDrawers($application, $user);
                }
            }
            if (($application->phase ?? Phase::PRE_APPROVAL) === Phase::POST_APPROVAL) {
                Tree::provisionPostApproval($application, $user);
            }
            $application->refresh();
            Tree::syncClientName($application);
            Requirements::materialiseApplication($application);
            Settlement::afterChecklistChange($application);
            DocumentSlots::placeHomelessFiles($application, $user);
            $application->unsetRelation('people');
        }

        /*
         * The hub record rides with the application.
         *
         * Opening a row from CIP Applications still asks the profile endpoint
         * (`/portal/clients/{uid}`), which is staff-only, ClientScope, so a
         * provider contact who can already see the filing got "Couldn't load
         * this client" on every click. The application they may see is enough
         * to name the person, and this is the one read that already answers
         * that question for them.
         */
        $client = $application?->client;
        if ($client) {
            $client->loadMissing(['folder', 'companyRecord', 'referredByCompany']);
        }

        return response()->json([
            'application' => $application ? $this->record($application, $user) : null,
            'client' => $client?->toRecord(),
        ]);
    }

    /**
     * Change one.
     *
     * The same body the form posts to create, because it is the same form —
     * see Intake::update for what happens to the people already on it.
     */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);

        /*
         * A draft is filed, not edited.
         *
         * The wizard's Add on a reopened draft must leave Draft for New
         * Applications (or Post-Approval). Posting here used to run the
         * edit path, which writes answers and returns 200 while status
         * stays Draft — the form looked filed, the table still said Draft.
         */
        if ($application->status === Status::DRAFT) {
            return $this->fileDraftRequest($request, $application);
        }

        abort_unless(CipAccess::canEditApplication($user, $application), 404);
        /*
         * The freeze is the original scans. Details can still be corrected;
         * a replacement file in this body is the one thing that must not
         * land, and Additional Documents is the drawer for anything new.
         */
        abort_if(
            $application->isLocked() && count($request->allFiles()) > 0,
            422,
            Confirmation::LOCKED_MESSAGE,
        );

        Intake::normaliseDocuments($request);
        $application->loadMissing('people.documents');
        $data = $request->validate(Intake::rules(editing: true, draft: $application), Intake::messages());

        /*
         * The firm, judged before anything is written: a form that names a
         * provider this reader may not move the file to is refused whole,
         * not saved and then refused. The firm's own application number is
         * not a field at all; it is generated, and the transfer below mints
         * it again under the new firm's code.
         */
        $application->loadMissing('provider');
        $toProvider = $this->providerChange($user, $application, $data);

        try {
            $application = Intake::update($application, $user, $data);
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        $moved = [];
        /*
         * An Add-On re-linked to another firm's main application has already
         * gone to that firm with the edit. Asking for the same firm again
         * would answer "already holds it" for a save that has landed.
         */
        if ($toProvider !== null
            && (int) CipApplication::query()->whereKey($application->id)->value('provider_id') !== (int) $toProvider->id) {
            $moved = ProviderTransfer::transfer($application, $toProvider, $user, confirmed: true);
            $application = collect($moved)->firstWhere('id', $application->id) ?? $application->fresh();
        }

        /*
         * An administrator saving an edit may tell the file's service
         * provider and assigned staff. Only when they ticked it: an edit is
         * usually the firm tidying its own record.
         */
        if ($request->boolean('notify') && CipAccess::skipsRequirements($user)) {
            $note = $request->input('notifyNote');
            Notices::edited($application->fresh(), $user, is_string($note) ? mb_substr($note, 0, 2000) : null);
        }

        Live::staff(Live::CIP);

        return response()->json([
            'application' => $this->record($application->fresh(), $user),
            /*
             * Every file the change of firm moved, the Add-Ons that went
             * with it included, each with the firm and number it has now.
             * The table the reader returns to is corrected from this at
             * once; the application above only describes the one edited.
             */
            'moved' => collect($moved)->map(fn (CipApplication $app) => [
                'id' => $app->uuid,
                'clientUid' => $app->client?->uid,
                'number' => $app->displayNumber(),
                'internalNumber' => $app->internal_number,
                'provider' => $app->provider?->name,
                'providerId' => $app->provider?->uuid,
                'providerCode' => $app->provider?->code,
            ])->values()->all(),
        ]);
    }

    /**
     * The service provider the edit form asks to move this file to, or
     * nothing when it names the firm already holding it.
     *
     * Administrators only, the same rule as the Transfer dialog. Judged
     * here rather than in Intake so a reader without the right is told so
     * before their other corrections are written.
     *
     * @param  array<string, mixed>  $data
     */
    private function providerChange(User $user, CipApplication $application, array $data): ?CipProvider
    {
        $uuid = trim((string) ($data['providerId'] ?? ''));
        if ($uuid === '' || $uuid === (string) $application->provider?->uuid) {
            return null;
        }

        abort_unless(
            CipAccess::canTransferProvider($user),
            422,
            'Only an administrator can change the service provider.',
        );

        $provider = CipProvider::query()->where('uuid', $uuid)->first();
        abort_unless($provider, 422, 'Choose a service provider on the register.');
        // Refused here, before the other corrections are written, rather
        // than by the transfer after they have been.
        abort_unless($provider->active, 422, 'That service provider is not active.');

        return $provider;
    }

    /**
     * Complete a draft that arrived on the edit URL.
     *
     * Same landing as {@see store()} when it finds the draft: full filing
     * rules, then {@see Intake::fileDraft()} so status leaves Draft.
     */
    private function fileDraftRequest(Request $request, CipApplication $draft): JsonResponse
    {
        $user = $request->user();
        // Anyone who may file and may reach the row completes it: a draft is
        // the firm's, not a private note of whoever opened the form first.
        abort_unless(CipAccess::canCreate($user), 404);

        Intake::normaliseDocuments($request);
        $draft->loadMissing('people.documents');
        $data = $request->validate(Intake::rules(draft: $draft), Intake::messages());

        if (Intake::isAddOnRequest($draft)) {
            $resolved = $this->addOnParentForFiling($request, $user, $data, $draft);
            if ($resolved instanceof JsonResponse) {
                return $resolved;
            }
            if ($resolved === null) {
                $data['allowUnmatchedParent'] = true;
            }
        }

        // The firm the form names, when it is one this reader may file
        // under. Anything else leaves the draft where it is.
        $provider = Intake::providersFor($user)->firstWhere('uuid', $data['providerId'] ?? '');

        try {
            $application = Intake::fileDraft($draft, $user, $data, $provider);
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        Live::staff(Live::CIP);

        return response()->json([
            'application' => $this->record($application, $user),
        ], 201);
    }

    /**
     * Move a granted pre-approval application into the post-approval lane.
     *
     * Provisions the post-approval folder tree and materialises the post-approval
     * checklist without duplicating files that carry forward.
     */
    public function enterPostApproval(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        abort_unless(CipAccess::canChangeApplicationStatus($user), 403);
        StatusAttachment::accept($request);

        $application = PostApproval::enter($application, $user);
        StatusAttachment::storeIfPresent($request, $application, $user);

        Live::staff(Live::CIP);

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * The Unit has it: record the date (and, on a family file, the CIP number).
     *
     * On a pre-approval filing the number is the point. Every surface renders
     * `displayNumber()`, so writing it here is what flips dashboards, reports,
     * status screens, email subjects and search off the internal number in one
     * move. An Add-On records the CIP number the Unit issued the Add-On
     * itself, never the parent's, along with the day, who sent it, and the
     * Add-On type (section 15).
     *
     * The capability is not checked here on purpose. Submission is a status
     * change and {@see Engine} owns those, it refuses the edge from anywhere
     * but Ready to submit, and refuses the actor without `cip.compliance`.
     * A second check in the controller would be a second place to get it wrong.
     */
    public function submit(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            // An administrator may record the submission now and the Unit's
            // number later (CipAccess::skipsRequirements); everyone else
            // records both together.
            'cipNumber' => [
                CipAccess::skipsRequirements($user) ? 'nullable' : 'required',
                'string',
                'max:'.Submission::MAX_LENGTH,
            ],
            // Recorded, not assumed: staff enter a submission after the fact
            // as often as on the day, and defaulting silently to today would
            // put the wrong date on an audit trail.
            'submittedAt' => ['required', 'date'],
            'override' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'acknowledge' => ['nullable', 'boolean'],
        ], [
            'cipNumber.required' => $application->isAddOn()
                ? 'Enter the CIP application number the Unit issued this Add-On.'
                : 'Enter the CIP application number from the Unit.',
            'submittedAt.required' => 'Enter the submission date.',
        ]);

        try {
            $application = Submission::record(
                $application,
                $user,
                $data['cipNumber'] ?? null,
                Carbon::parse($data['submittedAt']),
                $request->boolean('override'),
                trim($data['note'] ?? ''),
                $request->boolean('acknowledge'),
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staff(Live::CIP);

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /** Fix a CIP number that was typed wrong. The status does not move. */
    public function correctNumber(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);

        $data = $request->validate([
            'cipNumber' => ['required', 'string', 'max:'.Submission::MAX_LENGTH],
        ]);

        $application = Submission::correct($application, $user, $data['cipNumber']);

        Live::staff(Live::CIP);

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * Fix a milestone date recorded wrong. The status does not move.
     *
     * Section 4d's Timeline card is the only place these six days are all visible at
     * once, so it is the place a wrong one gets noticed — and, until this,
     * the place nothing could be done about it. The rules are
     * {@see Milestones::correct()}'s, including the one that matters most:
     * only a day already recorded can be corrected, so this cannot be used to
     * reach a step the lifecycle has not driven.
     *
     * The capability is not checked here: Milestones reads it off the same
     * table that names the column, so the verb that writes a date and the
     * correction that fixes it can never be open to different people.
     */
    public function correctMilestone(Request $request, string $uuid, string $key): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);

        $data = $request->validate([
            'date' => ['required', 'date'],
        ], [
            'date.required' => 'Enter the corrected date.',
        ]);

        try {
            $application = Milestones::correct($application, $user, $key, Carbon::parse($data['date']));
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        Live::staff(Live::CIP);

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * The filed passport photo at the resolution it was filed in.
     *
     * Scoped through the application, not the person: whoever may read the
     * application may see who it is for, and nobody else may, a uuid in the
     * URL is not an argument for showing someone's face.
     */
    public function passportPhoto(Request $request, string $uuid)
    {
        $person = CipPerson::query()->where('uuid', $uuid)->firstOrFail();
        ApplicationScope::findOrFail($request->user(), $person->application->uuid);

        $photo = PassportPhoto::read($person);
        abort_unless($photo, 404);

        $extension = ['image/png' => 'png', 'image/webp' => 'webp'][$photo['mime']] ?? 'jpg';
        $name = $person->fullName().' - '.DocumentTypes::label(DocumentTypes::PASSPORT_PHOTO).'.'.$extension;

        return response($photo['body'], 200, [
            'Content-Type' => $photo['mime'],
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_INLINE,
                $name,
                Str::ascii($name) ?: 'passport-photo.'.$extension,
            ),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * @return array{fileId:string,fileName:string}|null
     */
    private function decisionLetter(CipApplication $application): ?array
    {
        if ($application->decision_letter_file_id === null) {
            return null;
        }

        $file = $application->relationLoaded('decisionLetterFile')
            ? $application->decisionLetterFile
            : $application->decisionLetterFile()->first();

        return $file ? ['fileId' => $file->uuid, 'fileName' => $file->name] : null;
    }

    /**
     * @param  ?array<int, array{comments: int, mentionsMe: bool, messages: int}>  $attention
     *                                                                                         Primed by the caller when it is drawing more than one
     *                                                                                         application; measured here for a single record.
     */
    private function record($application, User $viewer, ?Presenter $presenter = null, ?array $attention = null): array
    {
        // The slots' files as well as the slots: the checklist only needs to
        // know a slot is answered, but the passport photo is opened from here.
        $application->loadMissing(array_merge([
            'provider', 'client', 'assignedOfficer',
            'people.documents.file', 'people.documents.requirement',
            // Trashed too: Package reads a file's folder that way, and the
            // lock on a slot is asked of every line of the checklist.
            'people.documents.file.folder' => fn ($q) => $q->withTrashed(),
            'parent.provider', 'parent.client',
            'parent.people' => fn ($q) => $q->where('role', CipPerson::ROLE_MAIN_APPLICANT),
        ], self::assigneeRelations()));

        /*
         * What each slot already is, said to it rather than left to be found.
         *
         * Whether a line may still be uploaded to is a question about the
         * package ({@see Package::locksDocument()}), and it answers from the
         * slot's application, its requirement, and the file's own slot. None
         * of those was loaded the way it looks for them, so every filed
         * document went back to the database four times: its folder, its slot
         * by file, that slot's application, that slot's requirement. A file
         * of a hundred papers was four hundred queries to draw one page, and
         * each one is a round trip.
         */
        foreach ($application->people as $person) {
            foreach ($person->documents as $slot) {
                $slot->setRelation('application', $application);
                if ($slot->file) {
                    $slot->file->setRelation('cipDocument', $slot);
                }
            }
        }

        /*
         * One presenter, primed once, for the family, or for the whole page.
         *
         * Presenter::file() rolls up shares, review status and favourites, and
         * unprimed it does that per file: six people would be six sets of the
         * same queries. Priming asks once.
         *
         * A caller reading MANY applications passes its own, primed across all
         * of them. Without that the priming was per application and the sync
         * page cost four queries a row on top of everything else, invisible
         * on a family of six and three hundred queries on a page of fifty.
         */
        $presenter ??= self::presenterFor($viewer, [$application]);

        /*
         * The application every person and every checklist row belongs to is
         * the one already in hand. Saying so costs nothing and saves a query
         * each time something asks.
         *
         * Package::locksFile reads $slot->application three or four times to
         * decide whether a row is frozen, and it is asked once per slot. Left
         * unset, that lazy-loaded the same application row back out of the
         * database a hundred times on a six-person file.
         */
        foreach ($application->people as $person) {
            $person->setRelation('application', $application);

            if ($person->relationLoaded('documents')) {
                foreach ($person->documents as $slot) {
                    $slot->setRelation('application', $application);
                    $slot->setRelation('person', $person);
                }
            }
        }

        $main = $application->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
        $sponsor = $application->people->firstWhere('role', CipPerson::ROLE_SPONSOR);
        // Numbered first and in their number, then the unnumbered, a spouse
        // carries no ordinal, and sorting on the column alone put null first,
        // so the family read Spouse, QD1, QD2 instead of the other way round.
        $dependents = $application->people
            ->where('role', CipPerson::ROLE_DEPENDENT)
            ->sortBy(fn (CipPerson $p) => ($p->dependent_ordinal ?? 9999) * 1000000 + $p->id)
            ->values();

        $phase = $application->phase ?? Phase::PRE_APPROVAL;

        /*
         * The comment flags and open update reasons for the whole family, in
         * one pair of lookups.
         *
         * These used to be asked inside person(), which reads correctly — one
         * lookup for that person's checklist rather than one per line — but
         * person() is called once per member, so a file of six paid five
         * queries six times over for something two queries answer. The maps
         * are keyed by file id and document id, so a slot reads its own
         * entry out of them exactly as it did before.
         */
        $slots = $application->people->flatMap(fn (CipPerson $p) => $p->documents);
        $slotComments = CommentReads::flagsForFiles(
            $presenter->viewer(),
            $slots->map(fn ($slot) => $slot->file?->id)->filter()->unique()->values()->all(),
        );
        $updateReasons = DocumentComments::latestOpenBodies(
            $slots->pluck('id')->unique()->values()->all(),
        );

        return [
            'id' => $application->uuid,
            // Section 7: family files switch to the CIP number; Add-On files
            // keep [Code]-AO-[YY]-[Sequence] on displayNumber().
            'number' => $application->displayNumber(),
            'internalNumber' => $application->internal_number,
            'cipNumber' => $application->cip_number,
            /*
             * Whether this reader may change the number, which is a narrower
             * question than whether they may open the form. The whole firm
             * corrects people on a post-approval file; the Unit's identifier
             * is the reviewing officer's to fix, and {@see Submission::correct}
             * refuses anyone else. The flag lets the form ask instead of
             * offering a control that would be turned away.
             */
            'canEditCipNumber' => Submission::mayCorrect($viewer),
            // Administrators may enter the Unit's number at any stage, so
            // the Overview offers the control even before it exists.
            'canAssignCipNumber' => CipAccess::canAssignCipNumber($viewer),
            // The firm's administrators: no status is out of reach, nothing
            // a status dialog asks for is required, and every move asks
            // whether to notify the provider and assigned staff.
            'skipsRequirements' => CipAccess::skipsRequirements($viewer),
            /*
             * Whether Save on the intake form will be accepted. Narrower than
             * canEditPeople (who may propose a name correction): a filed
             * post-approval application is the firm's to change, and the
             * provider side is told so rather than offered a button that 404s.
             */
            'canEditApplication' => CipAccess::canEditApplication($viewer, $application),
            'submittedAt' => $application->submitted_at?->toDateString(),
            'submittedBy' => $application->submitted_by,
            'queryReceivedAt' => $application->query_received_at?->toDateString(),
            'qrSubmittedAt' => $application->qr_submitted_at?->toDateString(),
            'ddQueryReceivedAt' => $application->dd_query_received_at?->toDateString(),
            'acceptedAt' => $application->accepted_at?->toDateString(),
            'decision' => $application->decision,
            'decidedAt' => $application->decided_at?->toDateString(),
            'decisionLetter' => $this->decisionLetter($application),
            // The firm's own notes on the decision: staff read them back on
            // the form; the service provider is not shown them.
            'decisionNote' => Role::isStaff($viewer) ? $application->decision_note : null,
            'status' => $application->status,
            'statusLabel' => Status::label($application->status),
            'statusTone' => Status::tone($application->status),
            'phase' => $application->phase ?? Phase::PRE_APPROVAL,
            'phaseLabel' => Phase::label($application->phase ?? Phase::PRE_APPROVAL),
            'isClientProfile' => $application->isClientProfile(),
            'corNumber' => $application->cor_number,
            ...AddOn::payload($application),
            'postApprovalAt' => $application->post_approval_at?->toIso8601String(),
            'personStatuses' => ($application->phase ?? Phase::PRE_APPROVAL) === Phase::POST_APPROVAL
                ? PersonStatus::listed()
                : [],
            ...Confirmation::payload($application, $viewer),
            ...Appeal::payload($application, $viewer),
            ...Corrections::payload($application, $viewer),
            ...Stages::into($application, $viewer),
            'additionalDocumentsFolder' => Tree::additionalFolder($application)?->uuid,
            'supportingDocumentsFolder' => ($application->phase ?? '') === Phase::ADD_ON
                ? Tree::supportingFolder($application)?->uuid
                : null,
            'assessmentFeedbackFolder' => ($application->phase ?? '') === Phase::ADD_ON
                ? Tree::assessmentFeedbackFolder($application)?->uuid
                : null,
            'responseFolder' => Tree::responseFolderPayload($application),
            'availableTransitions' => $this->transitions($application, $viewer),
            'availableOverrides' => $this->overrides($application, $viewer),
            'lockedStatuses' => $this->lockedStatuses($application, $viewer),
            'canDelete' => CipAccess::canDelete($viewer, $application),
            'canRequestDeletion' => CipAccess::canRequestDeletion($viewer, $application),
            'deletionRequest' => $this->deletionRequest($application, $viewer),
            'canTransferProvider' => CipAccess::canTransferProvider($viewer),
            'stageStatuses' => $this->statusChoices(Engine::stageStatuses($application, $viewer)),
            'provider' => $application->provider?->name,
            'providerId' => $application->provider?->uuid,
            'providerCode' => $application->provider?->code,
            'investmentType' => InvestmentType::display(
                $application->investment_type,
                $application->investment_type_other,
            ),
            // The stored values, for a form that has to put the record back
            // into its own controls. `investmentType` above is the display
            // string, which is the free text once somebody picked Other.
            'investmentTypeValue' => $application->investment_type,
            'investmentTypeOther' => $application->investment_type_other,
            'sponsored' => (bool) $application->sponsored,
            'familySize' => $application->familySize(),
            'familyLabel' => $application->familyLabel(),
            'applicant' => $main
                ? $this->person($main, $presenter, $phase, $slotComments, $updateReasons)
                : null,
            'sponsor' => $sponsor
                ? $this->person($sponsor, $presenter, $phase, $slotComments, $updateReasons)
                : null,
            'dependents' => $dependents
                ->map(fn (CipPerson $p) => $this->person($p, $presenter, $phase, $slotComments, $updateReasons))
                ->all(),
            // Section 4d's Timeline card on Overview: how far the file has travelled,
            // and, because the steps it has not reached are answered too —
            // how far it has left to go.
            'milestones' => Milestones::for($application, $viewer),
            /*
             * Whether anything on this file is waiting for the reader — the
             * same block the applications table draws a dot from. On the
             * profile it is what puts a dot on the Documents tab, so the
             * conversation is findable before anybody opens the tab it is in.
             */
            /*
             * Primed by the caller where there is a page of these — measuring
             * it per record turned the sync listing into three queries per
             * application, which CipSyncScaleTest exists to catch.
             */
            'attention' => $application->client_id
                ? ($attention !== null
                    ? ($attention[$application->client_id] ?? null)
                    : (Attention::forClients($viewer, [$application->client_id])[$application->client_id] ?? null))
                : null,
            'assignedOfficer' => $this->officer($application),
            // The same people the table column and Assigned tab name, faces
            // on the facts strip under every tab, not a second list.
            'assignedTo' => $this->assignees($application),
            'createdAt' => $application->created_at?->toIso8601String(),
            // Which client's profile this belongs under, and when it last
            // moved. Both are for the offline cache: a record arriving from
            // the sync cursor has to be filed where the profile will look for
            // it, and a screen showing a copy has to be able to tell whether
            // what it holds is older than what just arrived.
            'clientUid' => $application->client?->uid,
            'updatedAt' => $application->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Who {@see assignees()} names, loaded with the page rather than per row.
     *
     * The detail record carries the same list the table column draws, and a
     * relation it has to fetch for itself is not one query, it is fifty on a
     * sync page. Live only, both photo columns, because photoUrl() falls back
     * from one to the other and a column that was never selected reads empty.
     *
     * @return array<string, \Closure>
     */
    private static function assigneeRelations(): array
    {
        return [
            'assignments' => fn ($q) => $q->live()->with('user:id,name,email,job_title,account_type,avatar_url,provider_avatar_url'),
            'client.assignments' => fn ($q) => $q->live()
                ->with('user:id,name,email,job_title,account_type,avatar_url,provider_avatar_url')
                ->orderByDesc('is_primary'),
        ];
    }

    /**
     * The officer holding this application, or nobody.
     *
     * Read off the cache column rather than the assignments table, which is
     * what that column is for: {@see App\Support\Cip\Assignments} keeps it in
     * step with the live row, and asking the table here would be a query per
     * application on a sync page of fifty. One person rather than the list
     * {@see assignees()} builds, that column answers who is working this
     * client, where the record asks the narrower question of who the file was
     * actually handed to. A file nobody holds answers null rather than naming
     * the last officer who did.
     *
     * @return array{name:string|null,email:string|null,avatar:string|null}|null
     */
    private function officer($application): ?array
    {
        $officer = $application->assignedOfficer;

        if (! $officer) {
            return null;
        }

        return [
            'name' => $officer->name,
            'email' => $officer->email,
            'avatar' => $officer->photoUrl(),
        ];
    }

    /**
     * A presenter primed across every passport photo on these applications.
     *
     * @param  iterable<int, CipApplication>  $applications
     */
    private static function presenterFor(User $viewer, iterable $applications): Presenter
    {
        $photos = [];

        foreach ($applications as $application) {
            foreach ($application->people as $person) {
                $file = $person->documents
                    ->firstWhere('type', DocumentTypes::PASSPORT_PHOTO)?->file;

                if ($file) {
                    $photos[] = $file;
                }
            }
        }

        $presenter = new Presenter($viewer);
        $presenter->prime($photos, []);

        return $presenter;
    }

    /**
     * One individual, with their checklist.
     *
     * The same shape whoever it is, the caller already knows which role it
     * asked for, and a sponsor that described itself differently from an
     * applicant would mean two ways to read the same person.
     */
    /**
     * @param  array<int, mixed>|null  $slotComments  comment flags by file id, primed for the whole family
     * @param  array<int, string>|null  $updateReasons  open update reasons by document id
     */
    private function person(
        CipPerson $person,
        Presenter $presenter,
        string $applicationPhase,
        ?array $slotComments = null,
        ?array $updateReasons = null,
    ): array {
        $photoFile = $this->photoFileModel($person);
        $phase = $applicationPhase;
        $allowedRequirements = Requirements::forPhase(
            ApplicantType::for($person),
            $phase,
            $person->application,
            $person,
        )->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Primed across the family by the caller. A caller that renders one
        // person on their own still asks here, for this person's whole
        // checklist rather than one query per line.
        $slotComments ??= CommentReads::flagsForFiles(
            $presenter->viewer(),
            $person->documents->map(fn ($slot) => $slot->file?->id)->filter()->all()
        );
        $updateReasons ??= DocumentComments::latestOpenBodies(
            $person->documents->pluck('id')->all()
        );

        return [
            'id' => $person->uuid,
            'role' => $person->role,
            'label' => Dependents::label($person),
            'relationship' => $person->relationship,
            'dependentOrdinal' => $person->dependent_ordinal,
            'name' => $person->fullName(),
            // Both halves as well as the whole: the form asks for them
            // separately, and splitting a full name back apart guesses wrong
            // on everyone whose surname is two words.
            'firstName' => $person->first_name,
            'lastName' => $person->last_name,
            'gender' => $person->gender,
            'dateOfBirth' => $person->date_of_birth?->toDateString(),
            'countryOfBirth' => $person->country_of_birth,
            'countryOfResidence' => $person->country_of_residence,
            'nationality' => $person->nationality,
            'region' => $person->region,
            'occupation' => $person->occupation,
            'passportNumber' => $person->passport_number,
            // Whole US dollars, as a string so a large figure survives JSON.
            'netWorth' => $person->net_worth,
            'email' => $person->email,
            'emailNotifications' => (bool) $person->email_notifications,
            // The passport photo, doubling as the avatar every list draws.
            ...$this->personPhotoUrls($person, $photoFile),
            /*
             * The photo as it was filed, in the File Library's own shape.
             *
             * It IS a library file. DocumentSlots puts it in the person's
             * folder through Vault like every other document, so opening it
             * opens the library's viewer, with the comments, versions, review
             * and sharing that come with it. That viewer reads a whole file
             * row, so this is the same row the library would have handed it,
             * built by the same presenter rather than a hand-rolled subset
             * that would quietly lose a button.
             */
            'photoFile' => $photoFile ? $presenter->file($photoFile) : null,
            // Section 11's applicant types decide which checklist this person owes.
            'applicantType' => ApplicantType::for($person),
            'applicantTypeLabel' => ApplicantType::label(ApplicantType::for($person)),
            'ageBracketLabel' => ApplicantType::ageBracketLabel($person),
            'documents' => $person->documents
                ->filter(function ($slot) use ($allowedRequirements) {
                    if ($slot->requirement_id === null) {
                        return true;
                    }

                    return in_array((int) $slot->requirement_id, $allowedRequirements, true);
                })
                ->sortBy(fn ($slot) => [
                    $slot->requirement?->sort_order ?? 10000,
                    $slot->id,
                ])
                ->values()
                ->map(function ($slot) use ($slotComments, $phase, $presenter, $updateReasons) {
                    // Only a slot reconcile actually rewrote needs re-reading.
                    // refresh() is not free and it is not narrow: it re-SELECTs
                    // the row and drops every relation already loaded with it,
                    // so an unconditional one here threw away the eager-loaded
                    // file and requirement of all seventy-odd rows on a
                    // six-person file and bought them back one at a time.
                    $rewritten = DocumentSlots::reconcile($slot, null, false);
                    // A photo row whose file went missing while the face
                    // stayed is answered again from the likeness, so the
                    // tick and the picture above it cannot disagree.
                    if (DocumentSlots::refileFromLikeness($slot, $presenter->viewer())) {
                        $rewritten = true;
                    }
                    if ($rewritten) {
                        $slot->refresh();
                        $slot->loadMissing(['file', 'requirement']);
                    }
                    $status = $slot->displayStatus();
                    $reason = $status === DocumentStatus::UPDATE_REQUIRED
                        ? ($updateReasons[$slot->id] ?? $slot->file?->review_note)
                        : null;
                    $additional = AddOnRequirements::isAdditional((string) $slot->type);
                    $pack = $phase === Phase::ADD_ON ? AddOnRequirements::packStatus($slot) : null;

                    return [
                        'id' => $slot->uuid,
                        'type' => $slot->type,
                        'label' => DocumentTypes::present((string) $slot->label),
                        'required' => (bool) $slot->required,
                        'additional' => $additional,
                        'help' => $slot->requirement?->help,
                        'carriedForward' => $phase === Phase::POST_APPROVAL
                            && $slot->requirement
                            && $slot->requirement->at_pre_approval
                            && $slot->requirement->carry_forward,
                        'uploaded' => $slot->isFilled(),
                        /*
                     * Section 12's own status, not the file library's review_status.
                     * They are different vocabularies with different rules, a
                     * document waiting for a reviewer is not the same idea as a
                     * library file marked "pending review", and conflating them
                     * would let either one overwrite the other.
                     */
                        'status' => $status,
                        'statusLabel' => DocumentStatus::label($status),
                        'statusTone' => DocumentStatus::tone($status),
                        // Additional Documents are filed, not judged: the
                        // checklist draws no chip for them.
                        'carriesStatus' => ! AdditionalDocuments::carriesNoStatus((string) $slot->type),
                        'packStatus' => $pack['status'] ?? null,
                        'packStatusLabel' => $pack['label'] ?? null,
                        'packStatusTone' => $pack['tone'] ?? null,
                        'onStatusTable' => $phase === Phase::ADD_ON
                            && AddOnRequirements::onStatusTable($slot),
                        'updateReason' => $reason ? (string) $reason : null,
                        'canReview' => Role::isStaff($presenter->viewer()),
                        'canUpload' => CipDocumentUploadController::canUpload($slot, $presenter->viewer()),
                        'fileId' => $slot->isFilled() ? $slot->file?->uuid : null,
                        // The same chip the File Library and the Documents tab
                        // draw, from the same source, so a checklist line and
                        // the file behind it can never disagree about whether
                        // there is a conversation waiting.
                        'comments' => $slot->file ? ($slotComments[$slot->file->id] ?? null) : null,
                        'fileName' => $slot->isFilled() ? $slot->file?->name : null,
                        'fileSize' => $slot->isFilled() ? $slot->file?->size : null,
                        'fileExt' => $slot->isFilled() && $slot->file
                            ? strtolower(pathinfo($slot->file->name, PATHINFO_EXTENSION))
                            : null,
                        /*
                         * What the checklist draws beside the line: the picture
                         * of the document, the same one every other list in the
                         * portal shows, and a download URL so the row can offer
                         * a file without opening the viewer first.
                         *
                         * Only what a thumbnail needs, not a whole presented
                         * file row — a main applicant owes a dozen of these and
                         * presenting each one would cost a permission walk per
                         * line for a 28px image. The routes behind both URLs
                         * enforce access themselves, and `previewUrl` is what
                         * TMAFileThumbs paints page one of a PDF from, this
                         * stack having nothing that can rasterise one
                         * server-side.
                         */
                        ...$this->slotThumb($slot->isFilled() ? $slot->file : null),
                    ];
                })->values()->all(),
            'outstanding' => DocumentSlots::outstanding($person),
            ...($applicationPhase === Phase::POST_APPROVAL && $person->application
                ? PersonStatus::present($person, $person->application, $presenter->viewer(), $this->manyRecords)
                : [
                    'availableStatuses' => [],
                    'availableStatusOverrides' => [],
                    'lockedStatuses' => [],
                ]),
        ];
    }

    /**
     * Picture, preview, and download URLs for a filled slot. The checklist
     * draws the thumbnail; hover download uses the same revisioned file route
     * every other list uses. Empty slots still send the keys as null so the
     * client does not have to know which fields appear only once a file lands.
     *
     * @return array<string, string|null>
     */
    private function slotThumb(?FileItem $file): array
    {
        if (! $file) {
            return [
                'thumbUrl' => null,
                'previewUrl' => null,
                'downloadUrl' => null,
                'fileMime' => null,
                'fileCategory' => null,
            ];
        }

        $ext = (string) $file->extension;

        return [
            'thumbUrl' => Thumbnail::supportsExt($ext) ? Presenter::revisionedUrl('files.thumb', $file) : null,
            'previewUrl' => FileType::isPreviewable($ext) ? Presenter::revisionedUrl('files.preview', $file) : null,
            'downloadUrl' => Presenter::revisionedUrl('files.download', $file),
            'fileMime' => $file->mime_type,
            'fileCategory' => FileType::category($ext),
        ];
    }

    /** The file filling this person's passport-photo slot, if it is filled. */
    private function photoFileModel(CipPerson $person): ?FileItem
    {
        return $person->documents
            ->firstWhere('type', DocumentTypes::PASSPORT_PHOTO)?->file;
    }

    /**
     * The face a worklist row draws for the applicant.
     *
     * Passport portrait on the person first — Add-On files keep that face on
     * the CipPerson even when the hub client never got a copy — then the
     * client's photo, then a live portal login's avatar. The revisioned
     * passport endpoint is used when only the encrypted path was kept.
     */
    private function listingPhoto(?CipPerson $main, ?Client $client): ?string
    {
        if ($main) {
            if ($main->photo_url) {
                return $main->photo_url;
            }

            if ($main->photo_path) {
                return '/portal/cip/people/'.$main->uuid.'/passport-photo?v='
                    .substr(md5($main->photo_path.'|'.($main->updated_at?->getTimestamp() ?? 0)), 0, 8);
            }
        }

        if ($client?->photo_url) {
            return $client->photo_url;
        }

        if ($client && $client->hasLiveLogin()) {
            return $client->user?->photoUrl();
        }

        return null;
    }

    /**
     * Portrait URLs for one person.
     *
     * The avatar column on {@see CipPerson} is filled at intake, but a
     * dependant's face can exist only in the passport-photo slot until
     * something backfills it — every tab should still draw the same 168px row
     * the main applicant gets.
     *
     * @return array{photo:?string,passportPhotoUrl:?string}
     */
    private function personPhotoUrls(CipPerson $person, ?FileItem $photoFile = null): array
    {
        $photoUrl = $person->photoUrl();
        // Revisioned like every thumbnail URL: the endpoint lets browsers
        // cache for an hour, so a stable address kept showing the old face
        // for an hour after a new photo was filed.
        $passportPhotoUrl = $person->photo_path
            ? '/portal/cip/people/'.$person->uuid.'/passport-photo?v='
                .substr(md5($person->photo_path.'|'.($person->updated_at?->getTimestamp() ?? 0)), 0, 8)
            : null;

        if ($photoFile) {
            $thumb = $this->slotThumb($photoFile);
            /*
             * The filed copy wins when it is there.
             *
             * Upload new version bumps the file's ?v= immediately; photo_url
             * and photo_path can still point at the previous upload until
             * likeness sync catches up. Preferring the derived avatar here
             * made the Main applicant panel disagree with the checklist.
             */
            $photoUrl = $thumb['thumbUrl'] ?? $thumb['previewUrl'] ?? $photoUrl;
            $passportPhotoUrl = $thumb['previewUrl'] ?? $thumb['thumbUrl'] ?? $passportPhotoUrl;
        }

        if (! $photoUrl && $person->role === CipPerson::ROLE_MAIN_APPLICANT) {
            $photoUrl = $person->application?->client?->photo_url
                ?: ($person->application?->client?->hasLiveLogin()
                    ? $person->application->client->user?->photoUrl()
                    : null);
        }

        return [
            'photo' => $photoUrl,
            'passportPhotoUrl' => $passportPhotoUrl,
        ];
    }
}
