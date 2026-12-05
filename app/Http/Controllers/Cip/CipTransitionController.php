<?php

namespace App\Http\Controllers\Cip;

use App\Http\Controllers\Controller;
use App\Models\CipApplication;
use App\Models\CipPerson;
use App\Models\User;
use App\Support\Cip\Appeal;
use App\Support\Cip\ApplicationScope;
use App\Support\Cip\BackgroundCheck;
use App\Support\Cip\CipAccess;
use App\Support\Cip\Confirmation;
use App\Support\Cip\Corrections;
use App\Support\Cip\Contacts;
use App\Support\Cip\DdQuery;
use App\Support\Cip\QuerySubmission;
use App\Support\Cip\Decision;
use App\Support\Cip\DecisionLetter;
use App\Support\Cip\Delay;
use App\Support\Cip\DocumentSlots;
use App\Support\Cip\Engine;
use App\Support\Cip\NonCompliance;
use App\Support\Cip\NotReady;
use App\Support\Cip\Phase;
use App\Support\Cip\Stages;
use App\Support\Cip\Status;
use App\Support\Cip\StatusAttachment;
use App\Support\Cip\Submission;
use App\Support\Cip\Tree;
use App\Support\Realtime\Live;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Moving an application through its lifecycle (section 6).
 *
 * {@see Engine} has held the map and the rules since phase 1; this is the door
 * to them. One endpoint drives any edge, because the lifecycle is one machine
 * and a verb per status would be twelve places for the map to be read slightly
 * differently. Submission has a verb of its own only because it carries a
 * precondition the others do not.
 *
 * NOTHING HERE RE-ASKS WHAT THE ENGINE ALREADY ANSWERS
 *
 * The engine refuses an edge that is not in the lifecycle and an actor without
 * the capability for it, in the same transaction that would have written the
 * row. Repeating either check here would be a second copy to drift out of step
 * with the first, so the controller's whole job is to resolve the application,
 * hand the move over, and give the engine's refusal an HTTP shape.
 *
 * Reach is the exception, and is not a duplicate: ApplicationScope answers
 * whether this reader may see the application at all, which the engine does
 * not ask, and answers 404 rather than 403, the portal's convention, so a
 * stranger cannot learn an application exists by being refused it.
 */
class CipTransitionController extends Controller
{
    /**
     * Drive one transition.
     *
     * The status is taken as given and passed straight to the engine, invalid
     * values included: `isValid` is part of `canTransition`, and validating
     * the vocabulary here would be the same question asked twice with two
     * different answers to maintain.
     */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'status' => ['required', 'string', 'max:32'],
            // Why it moved, in the mover's words. It rides in the event meta
            // rather than a column: it belongs to one transition, not to the
            // application, and the next move has its own reason.
            'note' => ['nullable', 'string', 'max:2000'],
            // Sent back after the reader was shown the documents that are
            // not Ready for submission and chose to carry on.
            'acknowledge' => ['nullable', 'boolean'],
        ]);

        /*
         * The firm's administrators may put a file on any status from here,
         * without the verb the status normally has: no decision letter, no
         * received date, no CIP number asked for. The dialogs still offer
         * those, and the Timeline takes the dates later; nothing is
         * required. See CipAccess::skipsRequirements.
         */
        // A client profile has no dated verbs: every status is a plain move.
        if (! CipAccess::skipsRequirements($user) && ! $application->isClientProfile()) {
            $this->refuseIfItHasItsOwnVerb($application, $data['status']);
        } elseif ($application->status === Status::DRAFT) {
            // A draft is an unfinished form, not a file on a status: it is
            // filed (submit), and then any status is an administrator's.
            abort(422, 'File the draft first. Its status can be changed once it has been filed.');
        }

        $note = trim($data['note'] ?? '');
        $meta = $note === '' ? [] : ['note' => $note];

        // A withdrawal says why, and the reason goes out with the status
        // email: the provider should hear more than the one word.
        if ($data['status'] === Status::WITHDRAWN) {
            abort_if($note === '', 422, 'Give the reason for the withdrawal. It is sent with the email.');
            $meta['message'] = $note;
        }
        if ($request->boolean('acknowledge')) {
            $meta['acknowledged'] = true;
        }

        $application = $this->drive($application, $data['status'], $user, $meta);
        StatusAttachment::storeIfPresent($request, $application, $user);

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * Some edges are not this endpoint's to drive.
     *
     * The generic endpoint exists for the transitions that are only a change of
     * state. Several are not: they carry work the state alone does not capture,
     * and each already has a verb that does it properly. Left open, this route
     * was a way to skip every one of those preconditions, which made the
     * guards in the other verbs decorative rather than binding.
     *
     *  - NEW is submit(), which refuses a leftover draft whose main applicant
     *    still owes required documents. Reachable from here, an unassessable
     *    application lands in the officers' queue and section 14's first read cannot
     *    begin. New files already start at NEW, so this door is only for rows
     *    that have not yet been moved.
     *  - PENDING REVIEW is {@see Submission::record()}, which
     *    records the CIP number and the submission date. Driven bare, section 7's
     *    dual-numbering rule fails silently, every surface goes on showing the
     *    internal number for an application the Unit already holds, and since
     *    there is no edge back, the proper door is then shut for good. Judged
     *    on whether the file has ever been submitted, not on where it stands:
     *    the picker offers every status from every status, so gating on
     *    Ready to submit left the same hole open one step to the side, and the
     *    date was skipped by anybody who reached Pending review from anywhere
     *    else. Non-compliant → Pending review is the exception the test names
     *    rather than excludes: a file going back to the Unit with its query
     *    answered was submitted long ago and keeps the number and the day it
     *    went.
     *  - GRANTED and DENIED are phase 8's decision, which writes `decision` and
     *    `decided_at`. Both are terminal, so a bare transition leaves those
     *    columns null with no way back to fill them, and any report measured
     *    from the decision date is quietly wrong for ever.
     *  - NON-COMPLIANT is {@see NonCompliance::record()}, which writes the
     *    Query received date. Driven bare, the status flips and the date the
     *    Unit asked is never stored.
     *  - DD QUERY is {@see DdQuery::record()}, which writes the DD Query
     *    received date. Driven bare, the status flips and the day the Unit
     *    asked during the background check is never stored.
     *  - BACKGROUND CHECK is {@see BackgroundCheck::record()}, which writes
     *    the Accepted for processing date. Driven bare, the delay clock (section 20)
     *    has nothing to measure from. Returning from DD Query is the
     *    exception: the accepted date is already there, so this door may
     *    walk the file back without asking for it again.
     *  - DELAYED is {@see Delay::flag()}, the daily job that measures 180
     *    days from that accepted date. Driven bare, a file can be labelled
     *    delayed before the clock has run, and the job's idempotent notice
     *    would then never fire for the real wait.
     *  - PENDING COR through CLOSED are {@see Stages::record()}, which write
     *    the post-approval date that hop is named for. Driven bare, the day
     *    the package was sent or the document arrived is never stored.
     */
    private function refuseIfItHasItsOwnVerb(CipApplication $application, string $status): void
    {
        if ($status === Status::NEW && $application->status === Status::DRAFT) {
            abort(422, 'Use the submit verb to file a leftover draft, it checks the applicant\'s documents first.');
        }

        if ($status === Status::PENDING_REVIEW && $application->submitted_at === null) {
            abort(422, $application->isAddOn()
                ? 'Record the submission instead, so the date and who sent it go with it.'
                : 'Record the submission instead, so the CIP number and the date go with it.');
        }

        if ($status === Status::NON_COMPLIANT) {
            abort(422, 'Record the query received date instead, so the day the Unit asked is stored.');
        }

        if ($status === Status::QR_SUBMITTED) {
            abort(422, 'Record the QR submitted date instead, so the day the response went back is stored.');
        }

        if ($status === Status::DD_QUERY) {
            abort(422, 'Record the DD query received date instead, so the day the Unit asked is stored.');
        }

        if ($status === Status::BACKGROUND_CHECK && $application->status !== Status::DD_QUERY) {
            abort(422, 'Record the accepted for processing date instead, so the day the Unit accepted it is stored.');
        }

        if (Delay::owns($status)) {
            abort(422, 'Delayed files are flagged by the daily check after 180 days with no decision.');
        }

        if ($status === Status::GRANTED || $status === Status::DENIED) {
            abort(422, 'Record the decision instead, so the outcome and its date are stored.');
        }

        /*
         * A file the lane denied closes here, and only here. Every other
         * dated step is a date verb's, but the one that lands on Closed
         * records a passport being delivered, and a denied file was never
         * issued one. {@see Engine::offMapStatuses()} already lists Closed
         * for it; refusing it at this door left the delivery date as the
         * only way to close a refusal.
         */
        if ($status === Status::CLOSED && $application->status === Status::POST_DENIED) {
            // Closing a refusal is the lane's last step forward, so it is
            // confirmed like one; see Engine::isForward().
            return;
        }

        /*
         * Back from Updates Required to the step it interrupted. The date
         * that step is named for is already on the file, so there is none
         * to ask for; see {@see Engine::returnsFromUpdates()}.
         */
        if (Engine::returnsFromUpdates($application, $status)) {
            return;
        }

        if (Stages::owns($status)) {
            abort(422, Stages::refusal($status));
        }
    }

    /**
     * File a leftover draft: Draft → New Applications (section 6).
     *
     * New files start at NEW, so this door is only for rows that have not yet
     * been moved. Its own endpoint because of the document guard below.
     * Only administrators and CRO / Reviewing officers may drive lifecycle
     * moves; service provider contacts and private clients may not.
     */
    public function submit(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $outstanding = $this->outstanding($application);

        /*
         * A draft that cannot be assessed is not a submission.
         *
         * The first read of a file is made against the main applicant's own
         * required documents, so an application arriving without them is work
         * nobody can start, it would go straight back out as an update
         * request. They are named rather than counted because the person
         * submitting is usually the person who has to go and find them, and
         * the list also comes back as data so the checklist can mark them
         * without parsing the sentence.
         *
         * Checked before the engine is asked to move anything, not after:
         * {@see Engine::apply()} moves the row and writes the audit event in
         * one transaction, and a refusal that had to unwind a completed
         * transition would be a refusal that had already happened.
         */
        if ($outstanding !== []) {
            return response()->json([
                'message' => 'This application is missing the main applicant’s '.Arr::join($outstanding, ', ', ' and ').'.',
                'outstanding' => $outstanding,
            ], 422);
        }

        $application = $this->drive($application, Status::NEW, $user, []);
        StatusAttachment::storeIfPresent($request, $application, $user);

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * Confirm submission: freeze the original package (section 15) or the
     * Certificate of Registration package (Apply for COR).
     *
     * Its own verb because it is not a status change. Ready to submit and
     * Apply for COR are reached automatically once every document is accepted;
     * this is the service provider (or private client) locking that package so
     * it cannot be modified. Staff record the CIP number afterwards, through
     * {@see Submission::record()}.
     */
    public function confirm(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);

        $data = $request->validate([
            // Optional, unlike the other dates on this controller: the firm
            // pressing this button is nearly always pressing it on the day,
            // and the ones that are required are the ones read off a
            // government letter that has a date printed on it.
            'lockedAt' => ['nullable', 'date'],
        ]);

        try {
            $application = Confirmation::confirm(
                $application,
                $user,
                isset($data['lockedAt']) ? Carbon::parse($data['lockedAt']) : null,
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * Record the Unit's decision: Approved or Denied (section 21).
     *
     * Its own endpoint because of the columns below, and open only to
     * `cip.decide`, that grant lives in {@see Engine::allows()}, where the
     * rest of the lifecycle's permissions are. The generic status route
     * refuses both targets so a bare move cannot leave `decision` and
     * `decided_at` null on a terminal file.
     */
    public function decide(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $firstDecision = ! Status::isTerminal($application->status);

        $data = $request->validate([
            // Either lane's names. Decision::record maps whichever arrives
            // onto the pair belonging to the file's own lane, so the dialog
            // can keep posting one vocabulary.
            'decision' => ['required', 'string', Rule::in([
                Status::GRANTED, Status::DENIED, Status::POST_APPROVED, Status::POST_DENIED,
            ])],
            // Recorded, not assumed: a decision letter is dated, and staff
            // enter it after the fact as often as on the day.
            'decidedAt' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
            'override' => ['nullable', 'boolean'],
            // Required on a first decision, except from an administrator,
            // who may record it now and add the letter later.
            'decisionLetter' => DecisionLetter::rules($firstDecision && ! CipAccess::skipsRequirements($user)),
        ], [
            'decidedAt.required' => 'Enter the decision date.',
            'decisionLetter.required' => 'Upload the decision letter as a PDF.',
            'decisionLetter.mimes' => 'Upload the decision letter as a PDF.',
            'decisionLetter.mimetypes' => 'Upload the decision letter as a PDF.',
        ]);

        if ($request->hasFile('decisionLetter')) {
            DecisionLetter::guardPdf($request->file('decisionLetter'));
        }

        try {
            $application = Decision::record(
                $application,
                $user,
                $data['decision'],
                Carbon::parse($data['decidedAt']),
                trim($data['note'] ?? ''),
                $request->file('decisionLetter'),
                $request->boolean('override'),
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * Record a Unit query: the Query received date, then Non-compliant (section 18).
     *
     * Its own endpoint because of the column below. The generic status route
     * refuses NON-COMPLIANT so a bare move cannot leave `query_received_at`
     * empty. Permission is still `cip.compliance`, through {@see Engine}.
     */
    public function query(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            // Recorded, not assumed: a Unit letter is dated, and staff enter
            // it after the fact as often as on the day.
            'queryReceivedAt' => ['required', 'date'],
            // An administrator's typed-confirmation step back; Engine::set
            // holds the gate and demands the reason.
            'override' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            // What the Unit actually asked for, in the officer's own words.
            // It rides along in the section 22 notice rather than as a second email.
            'message' => ['nullable', 'string', 'max:2000'],
        ], [
            'queryReceivedAt.required' => 'Enter the query received date.',
        ]);

        try {
            $application = NonCompliance::record(
                $application,
                $user,
                Carbon::parse($data['queryReceivedAt']),
                $request->boolean('override'),
                $data['note'] ?? null,
                $data['message'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * QR Submitted: the day the response to the Unit's query went back.
     * Its own endpoint for the same reason as the query: the date is stored.
     */
    public function qrSubmitted(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'qrSubmittedAt' => ['required', 'date'],
            'override' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'message' => ['nullable', 'string', 'max:2000'],
        ], [
            'qrSubmittedAt.required' => 'Enter the date the query response was submitted.',
        ]);

        try {
            $application = QuerySubmission::record(
                $application,
                $user,
                Carbon::parse($data['qrSubmittedAt']),
                $request->boolean('override'),
                $data['note'] ?? null,
                $data['message'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * Record a due-diligence query: the date, then DD Query.
     *
     * Its own endpoint because of the column below. The generic status route
     * refuses DD QUERY so a bare move cannot leave `dd_query_received_at`
     * empty. Permission is still `cip.compliance`, through {@see Engine}.
     * Responses go in DD Query Responses inside Additional Documents.
     */
    public function ddQuery(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'queryReceivedAt' => ['required', 'date'],
            'override' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'message' => ['nullable', 'string', 'max:2000'],
        ], [
            'queryReceivedAt.required' => 'Enter the DD query received date.',
        ]);

        try {
            $application = DdQuery::record(
                $application,
                $user,
                Carbon::parse($data['queryReceivedAt']),
                $request->boolean('override'),
                $data['note'] ?? null,
                $data['message'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * Record acceptance for processing: the date, then Background check (section 19).
     *
     * Its own endpoint because of the column below. The generic status route
     * refuses BACKGROUND CHECK so a bare move cannot leave `accepted_at`
     * empty. Permission is still `cip.compliance`, through {@see Engine}.
     */
    public function accept(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            // Recorded, not assumed: an acceptance letter is dated, and staff
            // enter it after the fact as often as on the day.
            'acceptedAt' => ['required', 'date'],
            // An administrator's typed-confirmation step back; Engine::set
            // holds the gate and demands the reason.
            'override' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            // Anything the provider side should know, in the officer's own
            // words. It rides along in the section 22 notice, not a second email.
            'message' => ['nullable', 'string', 'max:2000'],
        ], [
            'acceptedAt.required' => 'Enter the accepted for processing date.',
        ]);

        try {
            $application = BackgroundCheck::record(
                $application,
                $user,
                Carbon::parse($data['acceptedAt']),
                $request->boolean('override'),
                $data['note'] ?? null,
                $data['message'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * The provider side asking the firm to appeal (before the lane starts).
     *
     * Deliberately not a status change. ApplicationScope::findOrFail already
     * refuses a file this reader cannot reach, and Appeal::request refuses
     * anyone who is not the submitting party, so a staff account pressing it
     * is a 403 rather than a quiet no-op.
     */
    public function appealRequest(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $application = Appeal::request($application, $user, $data['reason'] ?? null);
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * Lodge an appeal against the decision (Appeal lane, step 1).
     *
     * Its own endpoint because of the column and the folder: a bare status
     * change would leave `appeal_lodged_at` empty and would not open the
     * Appeal Documents drawer the notice then tells the provider side to use.
     */
    public function appeal(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'appealLodgedAt' => ['required', 'date'],
            'override' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'message' => ['nullable', 'string', 'max:2000'],
        ], [
            'appealLodgedAt.required' => 'Enter the date the appeal was lodged.',
        ]);

        try {
            $application = Appeal::lodge(
                $application,
                $user,
                Carbon::parse($data['appealLodgedAt']),
                $request->boolean('override'),
                $data['note'] ?? null,
                $data['message'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json([
            'application' => $this->record($application, $user),
            'appealFolder' => Tree::appealFolder($application)?->uuid,
        ]);
    }

    /**
     * The appeal is ready; ask the provider side to confirm (step 2).
     *
     * No date. This is the firm saying the papers are together, and the
     * notice is a question rather than a record.
     */
    public function appealReady(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'override' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $application = Appeal::ready(
                $application,
                $user,
                $request->boolean('override'),
                $data['note'] ?? null,
                $data['message'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /** The appeal has gone to the Unit (step 3), on the day it went. */
    public function appealSubmitted(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'appealSubmittedAt' => ['required', 'date'],
            'override' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'message' => ['nullable', 'string', 'max:2000'],
        ], [
            'appealSubmittedAt.required' => 'Enter the date the appeal was submitted.',
        ]);

        try {
            $application = Appeal::submit(
                $application,
                $user,
                Carbon::parse($data['appealSubmittedAt']),
                $request->boolean('override'),
                $data['note'] ?? null,
                $data['message'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        StatusAttachment::storeIfPresent($request, $application, $user);
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /**
     * Record a post-approval date and move the file (brief section 6–section 12).
     *
     * Its own endpoint because each hop carries the day the Unit or the firm
     * recorded. The generic status route refuses those targets so a bare
     * move cannot leave the date empty. Permission is still `cip.compliance`,
     * through {@see Engine}.
     */
    public function stage(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'stage' => ['required', 'string', Rule::in(Stages::keys())],
            'date' => ['required', 'date'],
            'corNumber' => ['nullable', 'string', 'max:64'],
            'acknowledge' => ['nullable', 'boolean'],
        ], [
            'date.required' => 'Enter the date for this step.',
        ]);

        $emailCertificate = $data['stage'] === Stages::COR_RECEIVED
            && $request->boolean('emailCertificate')
            && $request->hasFile('attachment');

        try {
            $application = Stages::record(
                $application,
                $user,
                $data['stage'],
                Carbon::parse($data['date']),
                $data['corNumber'] ?? null,
                $emailCertificate ? $request->file('attachment') : null,
                $request->boolean('acknowledge'),
            );
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        // A certificate the user asked to email is filed with the status
        // change. Anything else is filed only after that change has landed.
        if (! $emailCertificate) {
            StatusAttachment::storeIfPresent($request, $application, $user);
        }
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json(['application' => $this->record($application, $user)]);
    }

    /* ── internals ─────────────────────────────────── */

    /**
     * Hand the move to the engine, and translate its refusal.
     *
     * A mapped edge goes through {@see Engine::apply()}; any other listed
     * status goes through {@see Engine::set()}, which is what the picker
     * uses when it names a status that is not the next one in the lifecycle.
     * An unlisted value is the caller's mistake and so a 422. The
     * authorisation failure is deliberately not caught: Laravel already
     * renders it as a 403 carrying the engine's own wording.
     */
    private function drive(CipApplication $application, string $to, ?User $actor, array $meta): CipApplication
    {
        try {
            /*
             * A mapped next step goes through apply(), which still refuses
             * Ready to Submit, the Unit submission, Approved and Apply for
             * COR while a document is not Ready for submission.
             *
             * That same destination stays on the override list. Picking it
             * sends a reason, and that is {@see Engine::set()}: every officer
             * and administrator, logged as an override, checklist or not.
             * A click that did not bring a reason still hits apply(), so the
             * refusal names the documents rather than asking for a reason
             * the reader was never shown.
             */
            $ordinary = in_array($to, Engine::availableTransitions($application, $actor), true);
            $stated = trim((string) ($meta['note'] ?? '')) !== '';
            // Acknowledged: the reader has seen what is not Ready for
            // submission and is carrying on, which only set() allows.
            $acknowledged = ! empty($meta['acknowledged']);
            // The return from Updates Required is never an override: with a
            // reason or without, apply() is what asks whether a paper is
            // still sent back.
            $application = (! $acknowledged && ($ordinary
                || Engine::returnsFromUpdates($application, $to)
                || (Engine::canTransition($application, $to) && ! $stated)))
                ? Engine::apply($application, $to, $actor, $meta)
                : Engine::set($application, $to, $actor, $meta);
        } catch (\InvalidArgumentException $e) {
            NotReady::abort($e);
        }

        // Colleagues watching the table or this application see the move
        // without reloading, the same signal every other CIP write sends.
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return $application;
    }

    /**
     * The main applicant's required documents that are still empty.
     *
     * Only the main applicant. A family's dependants keep producing paperwork
     * while the applicant's own file is being read, and holding the whole
     * submission at the door for a child's birth certificate would stop the
     * review that would have asked for it.
     *
     * An application with nobody on it yet owes nothing, which is honest: the
     * checklist is a person's, so there is no checklist to be short of.
     *
     * @return array<int, string>
     */
    private function outstanding(CipApplication $application): array
    {
        $main = $application->people()
            ->where('role', CipPerson::ROLE_MAIN_APPLICANT)
            ->first();

        return $main ? DocumentSlots::outstanding($main) : [];
    }

    /**
     * @return array{fileId:string,fileName:string}|null
     */
    private function decisionLetter(CipApplication $application): ?array
    {
        if ($application->decision_letter_file_id === null) {
            return null;
        }

        $application->loadMissing('decisionLetterFile');
        $file = $application->decisionLetterFile;

        return $file ? ['fileId' => $file->uuid, 'fileName' => $file->name] : null;
    }

    /**
     * The application as a status screen reads it back.
     *
     * Deliberately not the whole record, that is what
     * {@see CipApplicationController::show()} answers, with every person and
     * their checklists, and a transition moves none of it. What a caller needs
     * from here is where the application now is, what it is called, and what
     * it may be moved to next.
     *
     * The next moves are the actor's, not the application's: the same
     * application offers a Reviewing Officer two choices and a Compliance
     * Officer none, so a screen drawn from this cannot show a button its
     * reader would be refused.
     *
     * @return array<string, mixed>
     */
    private function record(CipApplication $application, ?User $actor): array
    {
        return [
            'id' => $application->uuid,
            // Section 7: the CIP number once it exists, the internal one until then.
            'number' => $application->displayNumber(),
            'status' => $application->status,
            'statusLabel' => Status::label($application->status),
            'statusTone' => Status::tone($application->status),
            ...Confirmation::payload($application, $actor),
            ...Appeal::payload($application, $actor),
            ...Corrections::payload($application, $actor),
            'submittedAt' => $application->submitted_at?->toDateString(),
            'submittedBy' => $application->submitted_by,
            'queryReceivedAt' => $application->query_received_at?->toDateString(),
            'qrSubmittedAt' => $application->qr_submitted_at?->toDateString(),
            'ddQueryReceivedAt' => $application->dd_query_received_at?->toDateString(),
            'acceptedAt' => $application->accepted_at?->toDateString(),
            'additionalDocumentsFolder' => Tree::additionalFolder($application)?->uuid,
            'responseFolder' => Tree::responseFolderPayload($application),
            'decision' => $application->decision,
            'decidedAt' => $application->decided_at?->toDateString(),
            'decisionLetter' => $this->decisionLetter($application),
            'phase' => $application->phase ?? Phase::PRE_APPROVAL,
            'phaseLabel' => Phase::label($application->phase ?? Phase::PRE_APPROVAL),
            'isClientProfile' => $application->isClientProfile(),
            'postApprovalAt' => $application->post_approval_at?->toIso8601String(),
            ...Stages::into($application, $actor),
            'availableTransitions' => collect(Engine::availableTransitions($application, $actor))
                ->map(fn (string $status) => [
                    'value' => $status,
                    'label' => Status::label($status),
                    'tone' => Status::tone($status),
                ])->all(),
            'availableOverrides' => Engine::overrideChoices($application, $actor),
            'lockedStatuses' => collect(Engine::lockedStatuses($application, $actor))
                ->map(fn (string $status) => [
                    'value' => $status,
                    'label' => Status::label($status),
                    'tone' => Status::tone($status),
                ])->all(),
            // A screen holding an older copy has to be able to tell that this
            // one is newer, the same way the offline cache does.
            'updatedAt' => $application->updated_at?->toIso8601String(),
        ];
    }
}
