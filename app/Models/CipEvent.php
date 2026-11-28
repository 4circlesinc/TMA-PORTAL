<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per thing that happened to an application — append-only, written
 * in the same transaction as the change it records. This is the durable
 * compliance audit: unlike activity_logs it is never pruned, never updated,
 * never deleted. actor_id null means the system acted (a scheduled job).
 */
#[Fillable([
    'application_id', 'actor_id', 'company_member_id', 'actor_name',
    'action', 'from_status', 'to_status', 'detail', 'meta', 'ip_address',
])]
class CipEvent extends Model
{
    public const UPDATED_AT = null;

    public const ACTION_CREATED = 'created';

    public const ACTION_STATUS_CHANGED = 'status_changed';

    public const ACTION_ASSIGNED = 'assigned';

    public const ACTION_UNASSIGNED = 'unassigned';

    /**
     * The file was handed to a different service provider.
     *
     * Its own action rather than a detail of a status change: the firm, the
     * application number, the folder parent, and who may open the papers all
     * move together, and which day that happened is an audit question no
     * status event answers. The number follows the firm, so the same row
     * carries `previousInternalNumber` and `internalNumber` when it changed;
     * rows written before it did carry neither.
     */
    public const ACTION_PROVIDER_TRANSFERRED = 'provider_transferred';

    /**
     * The government's number arrived, or was corrected.
     *
     * Its own action rather than a detail of the status change: section 7 keeps two
     * numbers for the life of the application, and which one a surface showed
     * on a given day is an audit question. The internal number rides in the
     * event's meta so an invoice can still be reconciled against a row that
     * now displays something else.
     */
    public const ACTION_NUMBER_ASSIGNED = 'number_assigned';

    /**
     * The firm's own application number changed without the firm changing.
     *
     * Not something a reader can do: the number is generated. For one day
     * in October 2026 an administrator could type one, and those rows read
     * through this action; today it is written only by the repair that
     * numbers a file again under the firm it was already moved to
     * (`cip:remint-transferred`). A number that changes because the firm
     * did rides on {@see ACTION_PROVIDER_TRANSFERRED} instead. Both carry
     * `previousInternalNumber`, which is what keeps the old number findable.
     */
    public const ACTION_RENUMBERED = 'renumbered';

    /**
     * The Unit decided — Approved or Denied.
     *
     * Its own action rather than a detail of the status change: the outcome
     * and the date live on the application, and which day a report measures
     * from is an audit question the status event alone does not answer.
     */
    public const ACTION_DECISION_RECORDED = 'decision_recorded';

    /**
     * The service provider confirmed the original package (section 15).
     *
     * Its own action rather than a detail of Ready to submit: the status
     * arrives when every document is accepted, and the lock arrives when the
     * firm presses Confirm submission. Those are different moments, and which
     * day the package froze is an audit question the status event alone does
     * not answer.
     */
    public const ACTION_PACKAGE_CONFIRMED = 'package_confirmed';

    /**
     * The service provider confirmed the Certificate of Registration package.
     *
     * Its own action rather than a detail of Apply for COR: the status
     * arrives when every COR document is accepted, and the lock arrives when
     * the firm presses Confirm submission. Those are different moments, and
     * which day the COR package froze is an audit question the status event
     * alone does not answer.
     */
    public const ACTION_COR_PACKAGE_CONFIRMED = 'cor_package_confirmed';

    public const ACTION_COR_SUBMITTED = 'cor_submitted';

    public const ACTION_COR_RECEIVED = 'cor_received';

    public const ACTION_NIC_SUBMITTED = 'nic_submitted';

    public const ACTION_NIC_RECEIVED = 'nic_received';

    public const ACTION_PASSPORT_SUBMITTED = 'passport_submitted';

    public const ACTION_PASSPORT_RECEIVED = 'passport_received';

    public const ACTION_PASSPORT_DELIVERED = 'passport_delivered';

    /**
     * The Unit asked for more information (section 18).
     *
     * Its own action rather than a detail of the status change: the query
     * date lives on the application, and which day a report measures from is
     * an audit question the status event alone does not answer.
     */
    public const ACTION_QUERY_RECEIVED = 'query_received';

    /**
     * The Unit asked for more during a background check.
     *
     * Its own action rather than a detail of the status change: the DD query
     * date lives on the application, and it is not the same day as a
     * compliance query — a file can have both.
     */
    public const ACTION_DD_QUERY_RECEIVED = 'dd_query_received';

    /** The response to the Unit's query went back (QR Submitted). */
    public const ACTION_QR_SUBMITTED = 'qr_submitted';

    /** A client profile's details were edited (see ClientProfiles). */
    public const ACTION_CLIENT_PROFILE_UPDATED = 'client_profile_updated';

    /** An official document was sent back for correction (see Corrections). */
    public const ACTION_CORRECTION_REQUESTED = 'correction_requested';

    /** The corrected document came back. */
    public const ACTION_CORRECTION_RECEIVED = 'correction_received';

    /** The service provider uploaded the corrected document. Receipt is separate. */
    public const ACTION_CORRECTION_FILED = 'correction_filed';

    /**
     * The Unit accepted the file for processing (section 19).
     *
     * Its own action rather than a detail of the status change: the accepted
     * date lives on the application, and the delay clock (section 20) measures from
     * it — an audit question the status event alone does not answer.
     */
    public const ACTION_ACCEPTED_FOR_PROCESSING = 'accepted_for_processing';

    /**
     * Staff moved an approved file into the post-approval lane (brief section 1).
     *
     * Its own action rather than a detail of the status change: entering
     * post-approval provisions the COR checklist and sends the COR notice,
     * and which day that happened is an audit question the status event
     * alone does not answer.
     */
    public const ACTION_POST_APPROVAL_ENTERED = 'post_approval_entered';

    /**
     * A milestone date was corrected — the day only, not the step.
     *
     * Its own action rather than a status change, because no status changed:
     * the file has already been where the date says it was, and what moved is
     * the record of when. Read on its own it answers the question an auditor
     * actually asks of a date that disagrees with a government letter — who
     * changed it, when, and what it said before, which rides in the meta.
     */
    public const ACTION_MILESTONE_CORRECTED = 'milestone_corrected';

    /**
     * The delay clock ran out (section 20).
     *
     * Its own action rather than a detail of the status change: the accepted
     * date lives on the application, and how many days passed before the
     * file was flagged is an audit question the status event alone does
     * not answer. actor_id is null — a scheduled job, not a person.
     */
    public const ACTION_DELAYED = 'delayed';

    /**
     * The appeal lane's three steps.
     *
     * Lodged and submitted carry the day they happened; ready carries only
     * the fact, which is the point of it — the provider side is being asked
     * to confirm, and the confirmation is the next event, not this one.
     */
    /**
     * The provider side asking for an appeal, which is not the appeal.
     *
     * They may not move a file through the lifecycle, so the request is its
     * own event: it says who asked and why, and the lodging that may follow
     * is a separate row written by whoever acted on it.
     */
    /**
     * A person's details corrected on a post-approval file, and the ask that
     * may precede it. An administrator's edit writes only the first; everyone
     * else's writes the request, then the change when it is approved.
     */
    public const ACTION_PERSON_CHANGED = 'person_changed';

    public const ACTION_PERSON_CHANGE_REQUESTED = 'person_change_requested';

    public const ACTION_APPEAL_REQUESTED = 'appeal_requested';

    /**
     * Somebody asked an administrator to delete a filed application, and the
     * two ways that ask ends without a deletion. Approval is ACTION_DELETED.
     */
    public const ACTION_DELETION_REQUESTED = 'deletion_requested';

    public const ACTION_DELETION_DECLINED = 'deletion_declined';

    public const ACTION_DELETION_WITHDRAWN = 'deletion_withdrawn';

    public const ACTION_APPEAL_LODGED = 'appeal_lodged';

    public const ACTION_APPEAL_READY = 'appeal_ready';

    public const ACTION_APPEAL_SUBMITTED = 'appeal_submitted';

    /** A file optionally uploaded with a status change, filed in that person's folder. */
    public const ACTION_STATUS_ATTACHMENT = 'status_attachment';

    /**
     * The application was taken off the caseload.
     *
     * Its own action rather than a missing row: a file that somebody
     * deleted is still a file the firm referred to, and the audit has to say
     * who removed it. Drafts write it too, because a draft is restored from
     * the same bin.
     */
    public const ACTION_DELETED = 'deleted';

    /**
     * A numbered file came back from the recycle bin onto the caseload.
     */
    public const ACTION_RESTORED = 'restored';

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(CipApplication::class, 'application_id');
    }

    public function actor(): BelongsTo
    {
        // Recycle Bin accounts still belong to the person who acted; without
        // this their name falls off the Activity tab the moment they are parked.
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }

    public function companyMember(): BelongsTo
    {
        return $this->belongsTo(CompanyMember::class, 'company_member_id');
    }
}
