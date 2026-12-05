<?php

namespace App\Support\Cip;

use App\Mail\Postcard;
use App\Models\CipApplication;
use App\Models\CipDocument;
use App\Models\CipPerson;
use App\Models\CipPersonChangeRequest;
use App\Models\FileItem;
use App\Models\User;
use App\Support\Companies\NotificationEmail;
use App\Support\Mail\Deliveries;
use App\Support\Mail\Postcards;
use App\Support\Notifications\Notifier;
use App\Support\Signatures\Presenter as SignaturePresenter;
use Illuminate\Support\Str;

/**
 * Section 22, one subject format, one recipient list, every status change.
 *
 * The postcard IS the email. Bells go to portal accounts with the email
 * channel off so the Notifier cannot send a second, differently-worded copy.
 */
class Notices
{
    /**
     * The filing subject:
     *
     *   [OFFICER INITIALS] - [STATUS] - [NUMBER] - [APPLICANT] (F[n]) - [DD.MM.YYYY]
     *
     * Add-On omits the family-size token and names the Add-On applicant only:
     *
     *   [OFFICER INITIALS] - [STATUS] - [ADD-ON NUMBER] - [ADD-ON APPLICANT] - [DD.MM.YYYY]
     *
     * Initials are the actor who moved the file, or the assigned reviewing
     * officer when the system moved it (DELAYED). NEW APPLICATION before an
     * assignment uses the actor, the person who filed or created it.
     *
     * `$token` replaces the status in the second place when the notice has a
     * name of its own: section 22's examples say COR RECEIVED for the email
     * sent as the COR arrives, which is the COR Received status.
     *
     * @param  array{number:string, applicant:string, familySize:int, addOn?:bool}  $facts
     */
    public static function line(
        array $facts,
        string $status,
        ?User $actor = null,
        ?string $initials = null,
        ?string $token = null,
    ): string {
        $initials = trim((string) ($initials ?? ($actor ? SignaturePresenter::initials($actor->name) : '')));
        $addOn = (bool) ($facts['addOn'] ?? false);
        $applicant = mb_strtoupper($facts['applicant']);
        if (! $addOn) {
            $applicant .= ' (F'.$facts['familySize'].')';
        }

        return implode(' - ', array_filter([
            $initials !== '' ? $initials : null,
            $token ?? Status::subjectLabel($status, $addOn ? Phase::ADD_ON : null),
            $facts['number'],
            $applicant,
            now()->format('d.m.Y'),
        ], fn ($part) => $part !== null && $part !== ''));
    }

    /**
     * Tell every section 22 recipient that this application now stands at `$to`.
     *
     * Called from {@see Engine::write} after the row and the event have both
     * landed, so nothing is announced that did not occur.
     */
    public static function announce(
        CipApplication $application,
        string $to,
        ?User $actor,
        ?string $message = null,
        ?string $token = null,
        ?FileItem $attachment = null,
        array $copies = [],
    ): void {
        if ($to === Status::DRAFT) {
            return;
        }

        /*
         * Back at Apply for COR with the package already confirmed: there is
         * nothing left to confirm, so the bell is an ordinary change of
         * status and its link does not open the confirm dialog.
         */
        $confirmed = $to === Status::APPLY_FOR_COR && $application->isCorLocked();

        $facts = Contacts::facts($application);
        $path = Contacts::path($application, $confirmed ? null : $to);
        $url = rtrim(config('app.url'), '/').$path;
        $initials = self::initials($actor, $application);

        self::fanOut(
            $application,
            fn (?string $name) => self::postcard($application, $facts, $to, $url, $actor, $initials, $name, $message, $token, $attachment),
            $confirmed ? 'cip-status' : self::template($to),
            $confirmed ? 'cip.status' : self::bellType($to),
            $actor,
            Contacts::label($facts).': '.Status::label($to),
            self::bellMessage($application, $to, $facts),
            $to,
            path: $path,
            copies: $copies,
        );
    }

    /**
     * A file already underway changed hands. The "Application assigned"
     * notice, not the email for the status it happens to stand at: that read
     * as the file having moved when only the officer had changed. The body
     * still names the status, and the subject keeps the filing format.
     */
    public static function announceAssignment(CipApplication $application, ?User $actor, string $role): void
    {
        $status = $application->status;
        // As announce(): a draft has nobody to tell yet; filing it announces itself.
        if ($status === Status::DRAFT) {
            return;
        }
        $facts = Contacts::facts($application);
        $path = Contacts::path($application);
        $url = rtrim(config('app.url'), '/').$path;
        $initials = self::initials($actor, $application);
        $subject = self::line($facts, $status, $actor, $initials);
        $assigned = array_merge($facts, [
            'statusLabel' => Status::label($status),
            'roleLabel' => Assignments::roleLabel($role),
        ]);

        self::fanOut(
            $application,
            fn (?string $name) => Postcards::cipAssigned($assigned, $actor, $url, $subject, $name),
            'cip-assigned',
            'cip.assigned',
            $actor,
            Contacts::label($facts).': Assigned',
            self::bellMessage($application, Status::REVIEW_APPLICATION, $facts),
            // The "Application assigned" switch on the copies settings.
            Status::REVIEW_APPLICATION,
            path: $path,
        );
    }

    /**
     * A dependant moved on their own lane: the same status email the
     * application's own move sends, to the same recipients, with the
     * dependant named as the applicant. "AA - PENDING COR - GAL26-00002 -
     * AMIRA HADDAD (F3) - 03.12.2026". The status's own template on the
     * Templates page, and the dialog's file on it when there is one.
     */
    public static function announcePerson(
        CipPerson $person,
        string $to,
        ?User $actor,
        ?FileItem $attachment = null,
        array $copies = [],
    ): void {
        $application = $person->application;
        if ($application === null) {
            return;
        }

        $facts = ['applicant' => $person->fullName()] + Contacts::facts($application);
        $url = Contacts::url($application);
        $initials = self::initials($actor, $application);
        $subject = self::line($facts, $to, $actor, $initials);

        self::fanOut(
            $application,
            fn (?string $name) => Postcards::cipStatus($facts, $to, $url, $name, $subject, attachment: $attachment),
            self::template($to),
            self::bellType($to),
            $actor,
            Contacts::label($facts).': '.$person->fullName().' · '.PersonStatus::label($to),
            $person->fullName().' moved to '.PersonStatus::label($to).'.',
            $to,
            copies: $copies,
        );
    }

    /**
     * One person moved, and the application did not.
     *
     * The dialog's file still belongs on a notice. When the file follows
     * the person, {@see announce()} already carried it and this is not called.
     *
     * Called from CipPersonStatusController::update after PersonStatus::move
     * when the request attribute cip.status_notice_sent is still empty.
     * Reads the application facts and writes the same notice fan-out as a
     * status change. No other mailer sends a person-step attachment.
     */
    public static function personMoved(
        CipPerson $person,
        string $from,
        string $to,
        ?User $actor,
        ?FileItem $attachment,
        array $copies = [],
    ): void {
        $application = $person->application;
        if ($application === null || $attachment === null) {
            return;
        }

        $facts = Contacts::facts($application);
        $url = Contacts::url($application);
        $who = $person->fullName();
        $label = PersonStatus::label($to);
        $title = Contacts::label($facts).': '.$who;
        $message = $who.' moved from '.PersonStatus::label($from).' to '.$label.'.';

        self::fanOut(
            $application,
            fn (?string $name) => self::carry(
                Postcards::notification(
                    $title,
                    $message,
                    $url,
                    'Open the application',
                    $name ? (strtok($name, ' ') ?: $name) : null,
                    'CIP Applications',
                ),
                $attachment,
            ),
            'cip-status',
            'cip.status',
            $actor,
            $title,
            $message,
            $to,
            copies: $copies,
        );
    }

    /**
     * One document sent back, named on its own.
     *
     * {@see announce()} fires when the APPLICATION enters Updates Required
     * and lists every refused slot. A second refusal a day later moves no
     * status, so nothing fired, and the firm learned of it only by opening
     * the checklist. Every refusal is work the provider side has to do, so
     * every one is a notice: same recipients, same filing subject, this one
     * naming only the document that moved. Callers skip it when the
     * application's own notice went out a moment ago and already named it.
     */
    public static function documentSentBack(CipDocument $document, ?User $actor, string $reason): void
    {
        $application = $document->loadMissing('application')->application;
        $facts = Contacts::facts($application);
        // The line itself, on its person's tab, where the new file goes.
        $path = Contacts::documentPath($document);
        $url = Contacts::documentUrl($document);
        $initials = self::initials($actor, $application);
        $subject = self::line($facts, Status::UPDATE_REQUIRED, $actor, $initials);
        $reason = trim($reason);
        $sentBack = [['label' => $document->label, 'reason' => $reason !== '' ? $reason : null]];

        self::fanOut(
            $application,
            fn (?string $name) => Postcards::cipUpdatesRequired($facts, $sentBack, $actor, $url, $name, $subject),
            self::template(Status::UPDATE_REQUIRED),
            self::bellType(Status::UPDATE_REQUIRED),
            $actor,
            Contacts::label($facts).': '.Status::label(Status::UPDATE_REQUIRED),
            $document->label.' was sent back'.($reason !== '' ? ': '.Str::limit($reason, 140) : '.'),
            Status::UPDATE_REQUIRED,
            path: $path,
        );
    }

    /**
     * A comment on a checklist document, to everyone on the application.
     *
     * Section 13's thread exists so the provider side can be told what is wrong
     * and answer; a reply nobody is told about is a note left in a drawer.
     * Everyone but the author: the same section 22 list a status change writes to.
     */
    public static function documentComment(CipDocument $document, User $author, string $body): void
    {
        $application = $document->loadMissing('application')->application;
        $facts = Contacts::facts($application);
        // The commented line, on its person's tab, where its thread opens.
        $path = Contacts::documentPath($document);
        $url = Contacts::documentUrl($document);
        $title = $author->name.' commented on '.$document->label.' · '.Contacts::label($facts);
        $message = Str::limit(trim($body), 140);

        self::fanOut(
            $application,
            fn (?string $name) => Postcards::notification(
                $title, $message, $url, 'View the comment',
                $name ? (strtok($name, ' ') ?: $name) : null, 'CIP Applications',
            ),
            'cip-comment',
            'cip.comment',
            $author,
            $title,
            $message,
            Copies::COMMENT,
            $author->email,
            $path,
        );
    }

    /**
     * The provider side put files on the application, from any door.
     *
     * One notice per sitting, naming every file, to the same section 22 list
     * as a status change — minus the uploader, who knows. {@see UploadNotices}
     * gathers the sitting.
     *
     * @param  list<string>  $names
     */
    public static function uploaded(CipApplication $application, ?User $uploader, string $who, array $names): void
    {
        $facts = Contacts::facts($application);
        $count = count($names);
        $title = $who.' uploaded '.($count === 1 ? $names[0] : $count.' documents').' · '.Contacts::label($facts);
        $message = Str::limit(implode(', ', $names), 300);

        self::fanOut(
            $application,
            fn (?string $name) => Postcards::notification(
                $title, $message, Contacts::url($application), 'Open the application',
                $name ? (strtok($name, ' ') ?: $name) : null, 'CIP Applications',
            ),
            'cip-upload',
            'cip.upload',
            $uploader,
            $title,
            $message,
            Copies::UPLOAD,
            $uploader?->email,
        );
    }

    /**
     * The provider side has asked the firm to appeal a decision.
     *
     * Addressed to the same section 22 list as everything else on this file, minus
     * the person who asked — they know. It is a request, not a status change,
     * so it says who wants what and leaves the lodging to whoever reads it.
     */
    public static function appealRequested(CipApplication $application, User $author, ?string $reason): void
    {
        $facts = Contacts::facts($application);
        $url = Contacts::url($application);
        $title = Contacts::label($facts).': appeal requested';
        $message = trim((string) $reason) !== ''
            ? Str::limit(trim((string) $reason), 140)
            : $author->name.' asked the firm to appeal this decision.';

        self::fanOut(
            $application,
            fn (?string $name) => Postcards::notification(
                $title, $message, $url, 'Open the application',
                $name ? (strtok($name, ' ') ?: $name) : null, 'CIP Applications',
            ),
            'cip-appeal-requested',
            'cip.appeal-requested',
            $author,
            $title,
            $message,
            Status::NEW_APPEAL,
            $author->email,
        );
    }

    /**
     * An administrator saved changes to the application and chose to tell
     * the file's service provider and assigned staff.
     *
     * Only when asked: most edits are the firm tidying its own record, and
     * a letter for every corrected spelling would bury the ones that matter.
     * The same standing list a status change reaches, the same postcard
     * shape as the other short notices, and the editor's own note when they
     * wrote one.
     */
    public static function edited(CipApplication $application, User $actor, ?string $note = null): void
    {
        $facts = Contacts::facts($application);
        $url = Contacts::url($application);
        $title = Contacts::label($facts).': application updated';
        $note = trim((string) $note);
        $message = $note !== ''
            ? Str::limit($note, 300)
            : $actor->name.' updated the details on this application.';

        self::fanOut(
            $application,
            fn (?string $name) => Postcards::notification(
                $title, $message, $url, 'Open the application',
                $name ? (strtok($name, ' ') ?: $name) : null, 'CIP Applications',
            ),
            'cip-application-updated',
            'cip.application-updated',
            $actor,
            $title,
            $message,
            $application->status,
            $actor->email,
        );
    }

    /**
     * Somebody has asked to correct a person on a post-approval file.
     *
     * Goes to the administrators, because they are the only ones who can
     * answer it. The other section 22 classes are not told: a proposal that may
     * be declined is not news about the file, and telling the provider side
     * about a correction the firm has not accepted yet would be.
     */
    public static function personChangeRequested(
        CipApplication $application,
        CipPerson $person,
        User $author,
        CipPersonChangeRequest $request,
    ): void {
        $facts = Contacts::facts($application);
        $url = Contacts::url($application);
        $who = trim(($person->first_name ?? '').' '.($person->last_name ?? '')) ?: 'somebody on the file';
        $title = Contacts::label($facts).': change requested for '.$who;
        $fields = implode(', ', array_keys(PersonEdits::describe($request)));
        $message = $author->name.' asked to change '.($fields !== '' ? $fields : 'these details').'.';

        foreach (Contacts::administrators() as $admin) {
            if (mb_strtolower($admin['email']) === mb_strtolower((string) $author->email)) {
                continue;
            }

            Deliveries::send(
                Postcards::notification(
                    $title, $message, $url, 'Review the request',
                    $admin['name'] ? (strtok($admin['name'], ' ') ?: $admin['name']) : null,
                    'CIP Applications',
                ),
                $admin['email'],
                $application,
                'cip-person-change',
            );

            if ($admin['userId'] === null) {
                continue;
            }

            Notifier::send([
                'user' => User::find($admin['userId']),
                'actor' => $author,
                'type' => 'cip.person-change',
                'title' => $title,
                'message' => $message,
                'subject' => $application,
                'action_url' => Contacts::path($application),
                'email' => false,
            ]);
        }
    }

    /**
     * Somebody has asked an administrator to delete a filed application.
     *
     * To the administrators only, the people who can answer it. A request
     * that may be declined is not news for anyone else on the file.
     */
    public static function deletionRequested(CipApplication $application, User $author, string $reason): void
    {
        $facts = Contacts::facts($application);
        $title = Contacts::label($facts).': deletion requested';
        $message = $author->name.' asked to delete this application: '.Str::limit(trim($reason), 140);

        foreach (Contacts::administrators() as $admin) {
            if (mb_strtolower($admin['email']) === mb_strtolower((string) $author->email)) {
                continue;
            }

            Deliveries::send(
                Postcards::notification(
                    $title, $message, Contacts::url($application), 'Review the request',
                    $admin['name'] ? (strtok($admin['name'], ' ') ?: $admin['name']) : null,
                    'CIP Applications',
                ),
                $admin['email'],
                $application,
                'cip-deletion-request',
            );

            if ($admin['userId'] === null) {
                continue;
            }

            Notifier::send([
                'user' => User::find($admin['userId']),
                'actor' => $author,
                'type' => 'cip.deletion-request',
                'title' => $title,
                'message' => $message,
                'subject' => $application,
                'action_url' => Contacts::path($application),
                'email' => false,
            ]);
        }
    }

    /** The administrator's answer to a deletion request, to whoever asked. */
    public static function deletionDecided(CipApplication $application, ?User $requester, User $actor, bool $approved, ?string $note = null): void
    {
        if ($requester === null || $requester->id === $actor->id) {
            return;
        }

        $facts = Contacts::facts($application);
        $title = Contacts::label($facts).': deletion '.($approved ? 'approved' : 'declined');
        $message = trim((string) $note) !== ''
            ? trim((string) $note)
            : ($approved
                ? 'The application was deleted, as you asked.'
                : 'The application was not deleted.');

        if (NotificationEmail::wanted($requester)) {
            Deliveries::send(
                Postcards::notification(
                    $title, $message, Contacts::url($application), 'Open the application',
                    strtok($requester->name, ' ') ?: $requester->name,
                    'CIP Applications',
                ),
                $requester->email,
                $application,
                'cip-deletion-request',
            );
        }

        Notifier::send([
            'user' => $requester,
            'actor' => $actor,
            'type' => 'cip.deletion-request',
            'title' => $title,
            'message' => $message,
            'subject' => $application,
            'action_url' => Contacts::path($application),
            'email' => false,
        ]);
    }

    /** The answer, to whoever asked. */
    public static function personChangeDecided(CipPersonChangeRequest $request, User $actor): void
    {
        $application = $request->application;
        $requester = $request->requester;

        if ($application === null || $requester === null || $requester->id === $actor->id) {
            return;
        }

        $facts = Contacts::facts($application);
        $approved = $request->status === CipPersonChangeRequest::STATUS_APPROVED;
        $title = Contacts::label($facts).': change '.($approved ? 'approved' : 'declined');
        $message = trim((string) $request->decision_note) !== ''
            ? trim((string) $request->decision_note)
            : ($approved
                ? 'Your correction has been applied.'
                : 'Your correction was not applied.');

        // A requester at a firm whose notification emails go to somebody
        // else reads the answer on the bell, like every other notice.
        if (NotificationEmail::wanted($requester)) {
            Deliveries::send(
                Postcards::notification(
                    $title, $message, Contacts::url($application), 'Open the application',
                    strtok($requester->name, ' ') ?: $requester->name,
                    'CIP Applications',
                ),
                $requester->email,
                $application,
                'cip-person-change',
            );
        }

        Notifier::send([
            'user' => $requester,
            'actor' => $actor,
            'type' => 'cip.person-change',
            'title' => $title,
            'message' => $message,
            'subject' => $application,
            'action_url' => Contacts::path($application),
            'email' => false,
        ]);
    }

    /**
     * The one delivery loop every CIP notice walks.
     *
     * A postcard to every section 22 mailbox, built per recipient so the greeting
     * carries their name, and a bell for the ones with a portal account. The
     * bell goes with the email channel off, so the Notifier cannot send a
     * second, differently-worded copy of the same fact.
     *
     * A staff mailbox is a copy of what the provider side is sent, and
     * {@see Copies} lets its owner decline that copy, one `$kind` of notice
     * at a time. The bell still rings for them: the switch is about email,
     * not about hearing of the change.
     *
     * @param  callable(?string): Postcard  $card
     */
    private static function fanOut(
        CipApplication $application,
        callable $card,
        string $template,
        string $type,
        ?User $actor,
        string $title,
        string $message,
        string $kind,
        ?string $skipMailbox = null,
        ?string $path = null,
        array $copies = [],
    ): void {
        $path ??= Contacts::path($application);
        $told = [];

        // An administrator unticked "Notify": the standing list hears
        // nothing of this move; CC copies below still go.
        $recipients = StatusCopies::silenced() ? [] : Contacts::notices($application);

        foreach ($recipients as $recipient) {
            $told[mb_strtolower($recipient['email'])] = true;
            if ($skipMailbox !== null && mb_strtolower($recipient['email']) === mb_strtolower($skipMailbox)) {
                continue;
            }

            $user = $recipient['userId'] !== null ? User::find($recipient['userId']) : null;

            // Queue: a status click must not wait on the mailbox. Walking
            // Assessment feedback then Updates Required would otherwise send
            // eight letters before the chip could move.
            // Two reasons a mailbox on the list goes without the email: its
            // firm asked for its notification emails to go to one address,
            // or it is a staff copy somebody declined. The bell is neither.
            if (! NotificationEmail::quiet($recipient) && Copies::wanted($user, $kind)) {
                Deliveries::send($card($recipient['name']), $recipient['email'], $application, $template);
            }

            if ($user === null) {
                continue;
            }

            Notifier::send([
                'user' => $user,
                'actor' => $actor,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'subject' => $application,
                'action_url' => $path,
                'email' => false,
            ]);
        }

        foreach ($copies as $email) {
            if (isset($told[mb_strtolower($email)])) {
                continue;
            }

            Deliveries::send($card(null), $email, $application, $template);

            $copied = User::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->first();
            if ($copied === null) {
                continue;
            }

            Notifier::send([
                'user' => $copied,
                'actor' => $actor,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'subject' => $application,
                'action_url' => $path,
                'email' => false,
            ]);
        }
    }

    private static function initials(?User $actor, CipApplication $application): string
    {
        if ($actor?->name) {
            return SignaturePresenter::initials($actor->name);
        }

        $officer = Contacts::reviewingOfficer($application)[0]['name'] ?? null;

        return $officer ? SignaturePresenter::initials($officer) : '';
    }

    /**
     * @param  array{number:string, applicant:string, provider:string, familySize:int}  $facts
     */
    private static function postcard(
        CipApplication $application,
        array $facts,
        string $to,
        string $url,
        ?User $actor,
        string $initials,
        ?string $recipientName = null,
        ?string $message = null,
        ?string $token = null,
        ?FileItem $attachment = null,
    ): Postcard {
        $subject = self::line($facts, $to, $actor, $initials, $token);

        $letter = Status::isOutcome($to)
            ? $application->decisionLetterFile
            : null;

        $card = match ($to) {
            Status::UPDATE_REQUIRED => Postcards::cipUpdatesRequired(
                $facts, self::sentBack($application), $actor, $url, $recipientName, $subject,
            ),
            Status::READY_TO_SUBMIT => Postcards::cipReadyToSubmit($facts, $url, $recipientName, $subject),
            /*
             * Section 5's notice asks the provider to confirm submission. A
             * file can come back to Apply for COR with its package already
             * confirmed, a paper reopened and accepted again, and asking for
             * a confirmation that was given is asking for nothing: that
             * return is told as a plain change of status.
             */
            Status::APPLY_FOR_COR => $application->isCorLocked()
                ? Postcards::cipStatus($facts, $to, $url, $recipientName, $subject, plain: true)
                : Postcards::cipApplyForCor($facts, $url, $recipientName, $subject),
            Status::NON_COMPLIANT => Postcards::cipNonCompliant(
                $facts, $url, $application->query_received_at?->toDateString(), $recipientName, $actor, $subject,
                $message,
            ),
            Status::DD_QUERY => Postcards::cipDdQuery(
                $facts, $url, $application->dd_query_received_at?->toDateString(), $recipientName, $actor, $subject,
                $message,
            ),
            Status::NEW_APPEAL => Postcards::cipAppeal(
                $facts, $url, $to, $application->appeal_lodged_at?->toDateString(),
                $recipientName, $actor, $subject, $message,
            ),
            Status::APPEAL_READY => Postcards::cipAppeal(
                $facts, $url, $to, null, $recipientName, $actor, $subject, $message,
            ),
            Status::APPEAL_SUBMITTED => Postcards::cipAppeal(
                $facts, $url, $to, $application->appeal_submitted_at?->toDateString(),
                $recipientName, $actor, $subject, $message,
            ),
            Status::BACKGROUND_CHECK => Postcards::cipBackgroundCheck(
                $facts, $url, $application->accepted_at?->toDateString(), $recipientName, $actor, $subject,
                $message,
            ),
            Status::COR_RECEIVED => Postcards::cipStatus(
                $facts, $to, $url, $recipientName, $subject, attachment: $attachment,
            ),
            Status::DELAYED => Postcards::cipDelayed(
                $facts, $url, $application->accepted_at?->toDateString(), self::daysDelayed($application), $recipientName, $subject,
            ),
            Status::GRANTED, Status::DENIED, Status::POST_APPROVED, Status::POST_DENIED => Postcards::cipDecision(
                $facts, $url, $to, $application->decided_at?->toDateString(), $recipientName, $actor, $subject,
                Letters::copy($application, $to, $recipientName, $letter !== null),
                $letter,
            ),
            Status::REVIEW_APPLICATION => Postcards::cipAssigned(
                array_merge($facts, [
                    'statusLabel' => Status::label($to),
                    'roleLabel' => Assignments::roleLabel(CipAccess::REVIEWING_OFFICER),
                ]),
                $actor,
                $url,
                $subject,
                $recipientName,
            ),
            /*
             * Closed has two ways in. The lane's last date is the passport
             * being delivered, and that is what its own copy says; a file
             * the lane denied closes with no passport ever issued, and is
             * told so in the shared wording instead.
             */
            Status::CLOSED => Postcards::cipStatus(
                $facts, $to, $url, $recipientName, $subject,
                plain: $application->passport_delivered_at === null,
            ),
            Status::WITHDRAWN => Postcards::cipStatus($facts, $to, $url, $recipientName, $subject, message: $message),
            default => Postcards::cipStatus($facts, $to, $url, $recipientName, $subject),
        };

        return self::carry($card, $attachment);
    }

    /**
     * Put the file on the letter and name it in the body.
     *
     * A decision already carries the Unit's letter. The file from the status
     * dialog rides along beside it, and is not listed a second time when the
     * letter is that same file.
     */
    private static function carry(Postcard $card, ?FileItem $file): Postcard
    {
        if ($file === null) {
            return $card;
        }

        if ($card->attachment === null) {
            $card->attachment = $file;
        } elseif ($card->attachment->isNot($file)) {
            $already = false;
            foreach ($card->extraAttachments as $extra) {
                if ($extra->is($file)) {
                    $already = true;
                    break;
                }
            }
            if (! $already) {
                $card->extraAttachments[] = $file;
            }
        }

        $files = $card->payload['files'] ?? [];
        foreach ($files as $row) {
            if (($row[0] ?? null) === $file->name) {
                return $card;
            }
        }

        $files[] = [$file->name, 'Attached file'];
        $card->payload['files'] = array_values($files);

        return $card;
    }

    private static function daysDelayed(CipApplication $application): int
    {
        return $application->accepted_at
            ? (int) $application->accepted_at->copy()->startOfDay()->diffInDays(now()->startOfDay())
            : Delay::DAYS;
    }

    /**
     * @return list<array{label:string, reason:?string}>
     */
    private static function sentBack(CipApplication $application): array
    {
        return Review::constrainToCurrentChecklist(
            CipDocument::query()->where('application_id', $application->id),
            $application->phase ?? Phase::PRE_APPROVAL,
            $application,
        )
            ->where('status', DocumentStatus::UPDATE_REQUIRED)
            ->with(['comments' => fn ($q) => $q->latest('id')->limit(1)])
            ->orderBy('id')
            ->get()
            ->map(fn (CipDocument $slot) => [
                'label' => $slot->label,
                'reason' => $slot->comments->first()?->body,
            ])
            ->all();
    }

    private static function template(string $status): string
    {
        return match ($status) {
            Status::UPDATE_REQUIRED => 'cip-updates-required',
            Status::READY_TO_SUBMIT => 'cip-ready-to-submit',
            Status::APPLY_FOR_COR => 'cip-apply-for-cor',
            Status::NON_COMPLIANT => 'cip-non-compliant',
            Status::DD_QUERY => 'cip-dd-query',
            Status::BACKGROUND_CHECK => 'cip-status-background-check',
            Status::DELAYED => 'cip-delayed',
            Status::GRANTED, Status::POST_APPROVED => 'cip-granted',
            Status::POST_APPROVAL => 'cip-status-post-approval',
            Status::DENIED, Status::POST_DENIED => 'cip-denied',
            Status::REVIEW_APPLICATION => 'cip-assigned',
            Status::NEW_APPEAL => 'cip-new-appeal',
            Status::APPEAL_READY => 'cip-appeal-ready',
            Status::APPEAL_SUBMITTED => 'cip-appeal-submitted',
            default => 'cip-status',
        };
    }

    private static function bellType(string $status): string
    {
        return match ($status) {
            Status::UPDATE_REQUIRED => 'cip.updates-required',
            Status::READY_TO_SUBMIT => 'cip.ready-to-submit',
            Status::APPLY_FOR_COR => 'cip.apply-for-cor',
            Status::NON_COMPLIANT => 'cip.non-compliant',
            Status::DD_QUERY => 'cip.dd-query',
            Status::BACKGROUND_CHECK => 'cip.background-check',
            Status::DELAYED => 'cip.delayed',
            Status::GRANTED, Status::POST_APPROVED => 'cip.granted',
            Status::POST_APPROVAL => 'cip.post-approval',
            Status::DENIED, Status::POST_DENIED => 'cip.denied',
            Status::REVIEW_APPLICATION => 'cip.assigned',
            Status::NEW_APPEAL => 'cip.new-appeal',
            Status::APPEAL_READY => 'cip.appeal-ready',
            Status::APPEAL_SUBMITTED => 'cip.appeal-submitted',
            default => 'cip.status',
        };
    }

    /**
     * @param  array{number:string, applicant:string, provider:string, familySize:int}  $facts
     */
    private static function bellMessage(CipApplication $application, string $to, array $facts): string
    {
        return match ($to) {
            Status::UPDATE_REQUIRED => 'Documents were sent back with notes.',
            Status::READY_TO_SUBMIT => 'Confirm submission to lock the original package.',
            Status::APPLY_FOR_COR => $application->isCorLocked()
                ? $facts['applicant'].' now stands at '.Status::label($to).'.'
                : 'Confirm submission to lock the Certificate of Registration package.',
            Status::NON_COMPLIANT => 'The Unit has requested additional information.',
            Status::QR_SUBMITTED => 'The response to the Unit’s query has been submitted.',
            Status::DD_QUERY => 'The Unit has requested additional documents during the background check.',
            Status::BACKGROUND_CHECK => 'The Unit has accepted this file for processing. A background check is underway.',
            Status::DELAYED => self::daysDelayed($application).' days have passed since acceptance with no decision.',
            Status::GRANTED => 'The Unit has granted this application.',
            Status::POST_APPROVED => 'The post-approval application has been approved.',
            Status::POST_DENIED => 'The post-approval application has been denied.',
            Status::POST_APPROVAL => 'Stage 1 (Certificate of Registration) documents are now required. Soft copies only.',
            Status::COR_RECEIVED => 'The Certificate of Registration has been received.',
            Status::APPLY_FOR_NIC => 'Stage 2 (National Insurance Card) documents are now required. Soft copies only, one PDF per person aged 16 and over.',
            Status::NIC_RECEIVED => 'The National Insurance Card has been received.',
            Status::APPLY_FOR_PASSPORT => 'Stage 3 (passport) documents are now required. Hard copy originals only, sent to T.M. Antoine Partners by courier.',
            Status::PENDING_PASSPORT => 'The passport application has been submitted. The file now waits for the passport.',
            Status::PASSPORT_RECEIVED => 'The passport has been received.',
            Status::PASSPORT_DELIVERED => 'The passport has been delivered.',
            Status::READY_FOR_DELIVERY => 'The passport has been received and is ready for delivery.',
            Status::CLOSED => 'This file is closed.',
            Status::DENIED => 'The Unit has denied this application.',
            default => $facts['applicant'].' now stands at '.Status::label($to).'.',
        };
    }
}
