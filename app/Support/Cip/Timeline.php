<?php

namespace App\Support\Cip;

use App\Models\CipApplication;
use App\Models\CipDocument;
use App\Models\CipEvent;
use App\Models\User;
use App\Support\Calendar\CalendarAudit;
use App\Support\Companies\ContactIdentity;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One application's history, in English, what the Activity tab reads from.
 *
 * cip_events is written for the auditor: an action slug, two status codes and
 * a bag of meta. "status_changed / review_application" is not a line anybody
 * wants on a screen, so this is the one place that turns a row into a sentence,
 * and the one place that decides what an action nobody has met before reads
 * like. The table grows an action or two every phase; a row this file cannot
 * name must still produce a line, because a blank in an audit trail is worse
 * than an awkward sentence.
 *
 * The vocabularies stay where they belong: an application's statuses are read
 * through {@see Status} and a slot's through {@see DocumentStatus}, so a
 * wording changed in either shows up here without an edit. Sibling to
 * {@see CalendarAudit::describe()}, which does the same job for a calendar's
 * history, the two should read alike.
 */
class Timeline
{
    /** The most entries one read answers with, whatever it is asked for. */
    public const MAX_LIMIT = 500;

    /**
     * The application's history, newest first.
     *
     * @return list<array{
     *     id:int, action:string, when:string|null,
     *     who:array{name:string, avatar:string|null}, what:string
     * }>
     */
    public static function for(CipApplication $application, User $viewer, int $limit = 100): array
    {
        /*
         * Scoped, though the caller has usually resolved the application
         * already.
         *
         * A history is the most detailed thing the module holds about a file —
         * who worked it, when, and what they judged, and a caller written
         * after this one must not be able to hand over an application object
         * and have it read out. Nothing, rather than an error: it is the same
         * answer the reader would be given anyway, and it costs one exists().
         */
        if (! ApplicationScope::query($viewer)->whereKey($application->getKey())->exists()) {
            return [];
        }

        $events = $application->events()
            /*
             * Eager, and including binned accounts.
             *
             * A hundred events must not be a hundred user lookups. Trashed
             * matters as much: an account in the Recycle Bin still belongs to
             * the person who made the decision, and without this their name
             * falls back to the system, a machine credited with somebody's
             * judgement, in the one record kept for compliance.
             *
             * companyMember is the other half: a purged login leaves actor_id
             * null, and the membership is what still names the contact.
             */
            ->with(['actor', 'companyMember'])
            // The id breaks the tie, and has to: an assignment and the status
            // change it causes are written in one transaction and share a
            // timestamp to the second.
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, min($limit, self::MAX_LIMIT)))
            ->get();

        $documents = self::documentLabels($events);

        return $events->map(function (CipEvent $event) use ($documents) {
            $who = self::who($event);

            return [
                'id' => $event->id,
                // The raw action travels with the sentence so the tab can pick
                // an icon without parsing English back into a code.
                'action' => $event->action,
                'when' => $event->created_at?->toIso8601String(),
                'who' => $who,
                'what' => self::sentence($event, $who['name'], $documents),
                /*
                 * The typed reason, on its own rather than glued to the end of
                 * the sentence after a colon. A reason is a person's own words
                 * and runs as long as it needs to; inside the sentence it ran
                 * the two together and the row became hard to read at a glance.
                 * The tab draws it underneath, so the line above stays the
                 * short statement of what happened.
                 */
                'reason' => self::reason($event),
                /*
                 * The facts the sentence names, in a form that can be matched
                 * to the document list: which slot, which file, which version,
                 * and the status on either side when this row is a verdict.
                 */
                'more' => self::more($event, $documents),
            ];
        })->all();
    }

    /**
     * Who acted, as the tab draws them.
     *
     * A null actor_id with no membership and no stored name is the system, a
     * scheduled job, or a link upload nobody was signed in for. A contact
     * whose login has been purged is named from the membership, then from
     * the name written on the row when it happened — never as the system.
     *
     * @return array{name:string, avatar:string|null}
     */
    private static function who(CipEvent $event): array
    {
        $actor = $event->actor;
        $member = $event->companyMember;
        $drawn = ContactIdentity::present($actor, $member, $event->actor_name);

        $system = $event->actor_id === null
            && $event->company_member_id === null
            && ($event->actor_name === null || $event->actor_name === '');

        return [
            'name' => $system ? 'the system' : $drawn['name'],
            'avatar' => $drawn['avatar'],
        ];
    }

    /**
     * One event as a line a person can read.
     *
     * Built lower-case and capitalised at the end, which is what lets "the
     * system" be the subject of a sentence without pretending to be a name.
     *
     * @param  array<string, string>  $documents  uuid => label
     */
    private static function sentence(CipEvent $event, string $who, array $documents): string
    {
        $meta = $event->meta ?? [];

        $line = match ($event->action) {
            CipEvent::ACTION_CREATED => "{$who} filed the application",
            CipEvent::ACTION_STATUS_CHANGED => self::statusSentence($event, $who),
            CipEvent::ACTION_ASSIGNED => "{$who} assigned ".($meta['officer'] ?? 'an officer'),
            CipEvent::ACTION_UNASSIGNED => "{$who} ended ".($meta['officer'] ?? 'an officer').'’s assignment',
            CipEvent::ACTION_PROVIDER_TRANSFERRED => self::providerTransferSentence($meta, $who),
            CipEvent::ACTION_NUMBER_ASSIGNED => self::numberSentence($meta, $who),
            CipEvent::ACTION_RENUMBERED => "{$who} changed the application number from "
                .($meta['previousInternalNumber'] ?? '?').' to '.($meta['internalNumber'] ?? '?'),
            CipEvent::ACTION_DECISION_RECORDED => self::decisionSentence($meta, $who),
            CipEvent::ACTION_PACKAGE_CONFIRMED => "{$who} confirmed the submission package",
            CipEvent::ACTION_COR_PACKAGE_CONFIRMED => "{$who} confirmed the Certificate of Registration package",
            CipEvent::ACTION_COR_SUBMITTED => self::stageSentence($meta, $who, 'recorded the COR submission'),
            CipEvent::ACTION_COR_RECEIVED => self::stageSentence($meta, $who, 'recorded the COR received'),
            CipEvent::ACTION_NIC_SUBMITTED => self::stageSentence($meta, $who, 'recorded the NIC submission'),
            CipEvent::ACTION_NIC_RECEIVED => self::stageSentence($meta, $who, 'recorded the NIC received'),
            CipEvent::ACTION_PASSPORT_SUBMITTED => self::stageSentence($meta, $who, 'recorded the passport application'),
            CipEvent::ACTION_PASSPORT_RECEIVED => self::stageSentence($meta, $who, 'recorded the passport received'),
            CipEvent::ACTION_PASSPORT_DELIVERED => self::stageSentence($meta, $who, 'recorded the passport delivered'),
            CipEvent::ACTION_QUERY_RECEIVED => self::querySentence($meta, $who),
            CipEvent::ACTION_DD_QUERY_RECEIVED => self::ddQuerySentence($meta, $who),
            CipEvent::ACTION_QR_SUBMITTED => isset($meta['qrSubmittedAt'])
                ? "{$who} recorded the query response submitted on {$meta['qrSubmittedAt']}"
                : "{$who} recorded the query response submitted",
            CipEvent::ACTION_CORRECTION_REQUESTED => "{$who} requested a correction to the "
                .Corrections::documentLabel((string) ($meta['document'] ?? ''))
                .(isset($meta['requestedAt']) ? " on {$meta['requestedAt']}" : '')
                .(filled($meta['reason'] ?? null) ? ": {$meta['reason']}" : ''),
            CipEvent::ACTION_CORRECTION_RECEIVED => "{$who} recorded the corrected "
                .Corrections::documentLabel((string) ($meta['document'] ?? ''))
                .' received'.(isset($meta['receivedAt']) ? " on {$meta['receivedAt']}" : ''),
            CipEvent::ACTION_CORRECTION_FILED => "{$who} uploaded a corrected "
                .Corrections::documentLabel((string) ($meta['document'] ?? ''))
                .(filled($meta['file_name'] ?? null) ? " ({$meta['file_name']})" : ''),
            CipEvent::ACTION_ACCEPTED_FOR_PROCESSING => self::acceptedSentence($meta, $who),
            CipEvent::ACTION_MILESTONE_CORRECTED => self::milestoneSentence($meta, $who),
            CipEvent::ACTION_DELAYED => self::delayedSentence($meta, $who),
            CipEvent::ACTION_POST_APPROVAL_ENTERED => "{$who} started the post-approval process (Certificate of Registration)",
            CipEvent::ACTION_STATUS_ATTACHMENT => self::attachmentSentence($meta, $who),
            PersonStatus::ACTION_CHANGED => self::personSentence($event, $who),
            DocumentEngine::ACTION_STATUS_CHANGED => self::documentSentence($meta, $who, $documents),
            DocumentEngine::ACTION_FILED => self::filedSentence(
                $who,
                is_string($meta['label'] ?? null) && $meta['label'] !== ''
                    ? DocumentTypes::present($meta['label'])
                    : 'a document',
                $meta,
            ),
            /*
             * An action added to the table after this file was written.
             *
             * Passive, and read off the slug itself: every action cip_events
             * holds today comes out right that way, "status changed by Ada
             * Admin", "number assigned by the system", which is the best
             * evidence available that the next one will too. The alternative
             * is a row that appears in the history saying nothing.
             */
            default => str_replace('_', ' ', $event->action)." by {$who}",
        };

        // Multibyte-aware, so a name that opens on an accented letter is not
        // mangled into two characters on its way to being capitalised.
        return Str::ucfirst($line);
    }

    /**
     * The words a person typed to explain this row, if they typed any.
     *
     * `note` is the one key that carries free text, and it is written by two
     * paths: the override strip on a status dialog (section 26 demands a reason), and
     * the comment when a document is sent back. Both are the same thing to a
     * reader — somebody's own explanation of why — so both come out here.
     *
     * Everything else in meta is machine detail (dates, ids, the status that
     * was cleared), and none of it belongs on the row as prose.
     */
    private static function reason(CipEvent $event): ?string
    {
        $meta = is_array($event->meta) ? $event->meta : [];
        $reason = trim((string) ($meta['note'] ?? ''));

        return $reason !== '' ? $reason : null;
    }

    /**
     * Handing the file (and its folder) to another firm.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function providerTransferSentence(array $meta, string $who): string
    {
        $from = trim((string) ($meta['fromProvider'] ?? ''));
        $to = trim((string) ($meta['toProvider'] ?? ''));

        /*
         * An Add-On that follows its main application to that file's firm
         * was not handed over by anybody. Saying "transferred" would credit
         * whoever typed the main application's number with a decision that
         * belongs to the link.
         */
        $verb = ($meta['reason'] ?? null) === ProviderTransfer::REASON_PARENT_LINKED
            ? 'linked the main application, which moved this Add-On'
            : 'transferred the application';

        if ($from !== '' && $to !== '') {
            $move = "{$who} {$verb} from {$from} to {$to}";
        } elseif ($to !== '') {
            $move = "{$who} {$verb} to {$to}";
        } else {
            $move = "{$who} {$verb} to another service provider";
        }

        /*
         * The number follows the firm, and the row that records the move
         * records both. Only when it has both: a transfer written before the
         * number moved carries neither key, and must go on reading exactly
         * as it did rather than "changed from ? to ?".
         */
        $previous = trim((string) ($meta['previousInternalNumber'] ?? ''));
        $number = trim((string) ($meta['internalNumber'] ?? ''));

        return $previous !== '' && $number !== '' && $previous !== $number
            ? "{$move}; the application number changed from {$previous} to {$number}"
            : $move;
    }

    /** "moved it from Draft to New", the codes read through {@see Status}. */
    private static function statusSentence(CipEvent $event, string $who): string
    {
        $to = $event->to_status;

        // Nothing writes a status change without a destination, but a row that
        // says something happened must not come out blank because of it.
        if ($to === null) {
            return "{$who} changed the status";
        }

        $meta = is_array($event->meta) ? $event->meta : [];
        $move = $event->from_status === null
            ? "{$who} moved it to ".Status::label($to)
            : "{$who} moved it from ".Status::label($event->from_status).' to '.Status::label($to);

        // The checklist walking a file back is the file following its own
        // documents, not somebody overriding it.
        if (! empty($meta['override']) && ($meta['reason'] ?? null) !== 'checklist') {
            $from = $event->from_status !== null
                ? Status::label($event->from_status)
                : 'the previous status';

            return "{$who} overrode the status from {$from} to ".Status::label($to);
        }

        return $move;
    }

    /**
     * One person's own step: "moved JIAN WEI to Pending NIC on 2026-10-03".
     *
     * Only the moves a hand makes are written, a date recorded for one
     * person, an outcome of their own, or either being taken back. A family
     * following its file is the file's row, not six more.
     */
    private static function personSentence(CipEvent $event, string $who): string
    {
        $meta = is_array($event->meta) ? $event->meta : [];
        $name = trim((string) ($meta['person_name'] ?? '')) ?: 'a person';
        $to = $event->to_status !== null ? PersonStatus::label($event->to_status) : 'a new status';

        // `back` and not `override`: the vocabulary this replaced marked
        // every move off its map an override, a jump forward included, and
        // those rows must not start saying somebody was pulled back.
        if (! empty($meta['back'])) {
            return "{$who} pulled {$name} back to {$to}";
        }

        $line = "{$who} moved {$name} to {$to}";

        return ! empty($meta['date']) ? $line.' on '.$meta['date'] : $line;
    }

    /**
     * The government's number arriving, or being corrected.
     *
     * Told apart by the meta {@see Submission} writes, a correction carries
     * what the number was before. Both are the same action on purpose (section 7), so
     * without this a typo being fixed would read as a second submission.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function numberSentence(array $meta, string $who): string
    {
        $number = $meta['cipNumber'] ?? null;

        if ($number === null) {
            return "{$who} recorded the CIP number";
        }

        return isset($meta['previous'])
            ? "{$who} corrected the CIP number to {$number}"
            : "{$who} recorded the CIP number {$number}";
    }

    /**
     * The Unit's decision, named as the status chip names it, and by the day.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function decisionSentence(array $meta, string $who): string
    {
        $decision = $meta['decision'] ?? null;
        $date = $meta['decidedAt'] ?? null;
        $outcome = ($decision !== null && Status::isTerminal($decision))
            ? Status::label($decision)
            : null;

        if ($outcome && $date) {
            return "{$who} recorded the decision: {$outcome} on {$date}";
        }

        if ($outcome) {
            return "{$who} recorded the decision: {$outcome}";
        }

        return $date
            ? "{$who} recorded the decision on {$date}"
            : "{$who} recorded the decision";
    }

    /**
     * A milestone date corrected: which step, to what, and from what.
     *
     * What it said before is the point of the line. A date silently different
     * from the one on last month's report is the thing an audit is trying to
     * catch, so the sentence carries both days rather than only the new one.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function milestoneSentence(array $meta, string $who): string
    {
        $label = $meta['label'] ?? null;
        $step = $label !== null ? lcfirst((string) $label).' date' : 'a milestone date';
        $date = $meta['date'] ?? null;
        $previous = $meta['previous'] ?? null;

        if ($date === null) {
            return "{$who} corrected the {$step}";
        }

        return $previous !== null
            ? "{$who} corrected the {$step} from {$previous} to {$date}"
            : "{$who} corrected the {$step} to {$date}";
    }

    /**
     * A post-approval date the Unit or the firm recorded.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function stageSentence(array $meta, string $who, string $verb): string
    {
        $date = $meta['date'] ?? null;

        return $date
            ? "{$who} {$verb} on {$date}"
            : "{$who} {$verb}";
    }

    /**
     * The Unit's query, named by the day it arrived.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function querySentence(array $meta, string $who): string
    {
        $date = $meta['queryReceivedAt'] ?? null;

        return $date
            ? "{$who} recorded a query received on {$date}"
            : "{$who} recorded a query received from the Unit";
    }

    /**
     * A due-diligence query, named by the day it arrived.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function ddQuerySentence(array $meta, string $who): string
    {
        $date = $meta['ddQueryReceivedAt'] ?? null;

        return $date
            ? "{$who} recorded a DD query received on {$date}"
            : "{$who} recorded a DD query received from the Unit";
    }

    /**
     * The Unit accepted the file, named by the day it did.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function acceptedSentence(array $meta, string $who): string
    {
        $date = $meta['acceptedAt'] ?? null;

        return $date
            ? "{$who} recorded acceptance for processing on {$date}"
            : "{$who} recorded acceptance for processing";
    }

    /**
     * The delay clock running out, usually the system, named by how long.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function delayedSentence(array $meta, string $who): string
    {
        $days = $meta['days'] ?? Delay::DAYS;

        return "{$who} marked it delayed after {$days} days with no decision";
    }

    /**
     * The optional file that rode along with a status change.
     *
     * @param  array<string, mixed>  $meta
     */
    private static function attachmentSentence(array $meta, string $who): string
    {
        $name = $meta['file_name'] ?? 'a file';

        return "{$who} filed {$name} with the status change";
    }

    /**
     * A checklist verdict, named by the document rather than by its uuid.
     *
     * {@see DocumentEngine} puts the slot's uuid and both of its statuses in
     * the meta and nothing else, the label lives on the slot, which is why
     * {@see documentLabels()} goes and gets it. A slot since removed leaves the
     * sentence standing without one.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $documents  uuid => label
     */
    private static function documentSentence(array $meta, string $who, array $documents): string
    {
        $stored = $documents[$meta['document'] ?? ''] ?? null;
        $label = is_string($stored) && $stored !== '' ? DocumentTypes::present($stored) : 'a document';
        $to = $meta['toStatus'] ?? null;

        if ($to === null) {
            return "{$who} changed {$label}";
        }

        // Off the review cycle this was an override, whichever word was
        // stored on the row. A mapped step, including Update required from
        // Application review, stays a status change.
        if (! DocumentEngine::isMapped(
            is_string($meta['fromStatus'] ?? null) ? $meta['fromStatus'] : null,
            $to,
        )) {
            $from = is_string($meta['fromStatus'] ?? null)
                ? DocumentStatus::label($meta['fromStatus'])
                : null;
            $dest = DocumentStatus::label($to);

            return $from !== null
                ? "{$who} overrode {$label} from {$from} to {$dest}"
                : "{$who} overrode {$label} to {$dest}";
        }

        return match ($to) {
            DocumentStatus::UPDATE_REQUIRED => "{$who} sent back {$label}",
            DocumentStatus::READY_FOR_SUBMISSION => "{$who} approved {$label}",
            // The only way into review is a file arriving: both edges the
            // engine allows into it come from an upload. A version number
            // distinguishes the first scan from the one that replaced it.
            DocumentStatus::APPLICATION_REVIEW => self::filedSentence($who, $label, $meta),
            default => "{$who} moved {$label} to ".DocumentStatus::label($to),
        };
    }

    /**
     * Who filed which document, and which version of it.
     *
     * Rows written before a version was stored have neither key, and keep
     * reading as "uploaded {label}".
     *
     * @param  array<string, mixed>  $meta
     */
    private static function filedSentence(string $who, string $label, array $meta): string
    {
        $version = isset($meta['version']) ? (int) $meta['version'] : 0;
        $file = trim((string) ($meta['fileName'] ?? ''));
        $named = $file !== '' ? ' (“'.$file.'”)' : '';

        if (! empty($meta['restored'])) {
            $which = $version > 0 ? "version {$version} of " : '';

            return "{$who} restored {$which}{$label}{$named}";
        }

        if ($version > 1) {
            return "{$who} replaced {$label} with version {$version}{$named}";
        }

        if ($version === 1) {
            return "{$who} uploaded {$label}{$named} as version 1";
        }

        return "{$who} uploaded {$label}{$named}";
    }

    /**
     * Structured facts drawn under the sentence, so a row can be matched to
     * the checklist without opening the file.
     *
     * @param  array<string, string>  $documents  uuid => label
     * @return list<array{label:string, value:string}>
     */
    private static function more(CipEvent $event, array $documents): array
    {
        if (! in_array($event->action, [DocumentEngine::ACTION_STATUS_CHANGED, DocumentEngine::ACTION_FILED], true)) {
            return [];
        }

        $meta = is_array($event->meta) ? $event->meta : [];
        $rows = [];
        $label = $documents[$meta['document'] ?? ''] ?? null;
        if (! is_string($label) || $label === '') {
            $label = is_string($meta['label'] ?? null) ? $meta['label'] : null;
        }
        if (is_string($label) && $label !== '') {
            $rows[] = ['label' => 'Document', 'value' => DocumentTypes::present($label)];
        }
        if (is_string($meta['fileName'] ?? null) && $meta['fileName'] !== '') {
            $rows[] = ['label' => 'File', 'value' => (string) $meta['fileName']];
        }
        if (is_string($meta['libraryName'] ?? null) && $meta['libraryName'] !== '' && $meta['libraryName'] !== ($meta['fileName'] ?? null)) {
            $rows[] = ['label' => 'Checklist file', 'value' => (string) $meta['libraryName']];
        }
        if (isset($meta['version']) && $meta['version'] !== '') {
            $rows[] = ['label' => 'Version', 'value' => (string) $meta['version']];
        }
        if (is_string($meta['application'] ?? null) && $meta['application'] !== '') {
            $rows[] = ['label' => 'Application', 'value' => (string) $meta['application']];
        }
        if (is_string($meta['fromStatus'] ?? null) && $meta['fromStatus'] !== '') {
            $rows[] = ['label' => 'From', 'value' => DocumentStatus::label($meta['fromStatus'])];
        }
        if (is_string($meta['toStatus'] ?? null) && $meta['toStatus'] !== '') {
            $rows[] = ['label' => 'To', 'value' => DocumentStatus::label($meta['toStatus'])];
        }

        return $rows;
    }

    /**
     * uuid => label for every document this run of events names.
     *
     * One query for the lot rather than one per line, the same rule as the
     * actors. Trashed slots included: a requirement dropped from the checklist
     * last month does not stop the trail having to say which document was sent
     * back.
     *
     * @param  Collection<int, CipEvent>  $events
     * @return array<string, string>
     */
    private static function documentLabels(Collection $events): array
    {
        $uuids = $events
            ->filter(fn (CipEvent $e) => $e->action === DocumentEngine::ACTION_STATUS_CHANGED)
            ->map(fn (CipEvent $e) => $e->meta['document'] ?? null)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($uuids === []) {
            return [];
        }

        return CipDocument::withTrashed()
            ->whereIn('uuid', $uuids)
            ->pluck('label', 'uuid')
            ->all();
    }
}
