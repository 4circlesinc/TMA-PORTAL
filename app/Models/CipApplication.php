<?php

namespace App\Models;

use App\Support\Cip\Phase;
use App\Support\Cip\Status;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * One citizenship application. Status values live in {@see Status}; every
 * change goes through App\Support\Cip\Engine so the transition rules and the
 * append-only cip_events audit cannot be bypassed.
 */
// Deliberately narrow: only intake fields fill from arrays. The server owns
// status (Engine), both numbers (Numbering / the submission verb), the
// workflow dates, the decision and the lock — those are set explicitly by
// the code that has the authority, never mass-assigned from a request.
#[Fillable([
    'uuid', 'provider_id', 'client_id', 'created_by',
    'investment_type', 'investment_type_other', 'sponsored', 'unit_contact',
    'submission_key',
])]
class CipApplication extends Model
{
    use SoftDeletes;

    public const DECISION_GRANTED = 'granted';

    public const DECISION_DENIED = 'denied';

    protected static function booted(): void
    {
        static::creating(function (self $application) {
            $application->uuid ??= (string) Str::uuid();
            $application->status ??= Status::NEW;
            $application->phase ??= Phase::PRE_APPROVAL;
        });
    }

    protected function casts(): array
    {
        return [
            'submitted_at' => 'date',
            'query_received_at' => 'date',
            'qr_submitted_at' => 'date',
            'dd_query_received_at' => 'date',
            'accepted_at' => 'date',
            'decided_at' => 'date',
            'appeal_lodged_at' => 'date',
            'appeal_requested_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'appeal_submitted_at' => 'date',
            'locked_at' => 'datetime',
            'cor_locked_at' => 'datetime',
            'cor_submitted_at' => 'date',
            'cor_received_at' => 'date',
            'nic_submitted_at' => 'date',
            'nic_received_at' => 'date',
            'passport_submitted_at' => 'date',
            'passport_received_at' => 'date',
            'passport_delivered_at' => 'date',
            'post_approval_at' => 'datetime',
            'sponsored' => 'boolean',
            'is_client_profile' => 'boolean',
        ];
    }

    /**
     * The number every surface renders: tables, dashboards, notices, reports,
     * search, audit.
     *
     * Every lane switches to the Unit's CIP number once it is recorded; the
     * internal number stays stored for audit and invoicing. An Add-On is
     * known by its own reference ([Code]-AO-[YY]-[Sequence]) until the Unit
     * issues the Add-On a CIP number of its own at submission — never by the
     * parent's, which stays on the parent with the COR.
     */
    public function displayNumber(): string
    {
        return $this->cip_number ?: ($this->internal_number ?? '');
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    public function isCorLocked(): bool
    {
        return $this->cor_locked_at !== null;
    }

    public function isClosed(): bool
    {
        return in_array($this->status, [Status::CLOSED, Status::PASSPORT_DELIVERED], true);
    }

    /**
     * A client profile: brought in for communication and documents, not as
     * an application. No checklist, no requirement gates, any status by hand.
     */
    public function isClientProfile(): bool
    {
        return (bool) $this->is_client_profile;
    }

    /** Which number series this file is numbered in. */
    public function numberingLane(): string
    {
        if ($this->isClientProfile()) {
            return \App\Support\Cip\Numbering::LANE_CLIENT;
        }

        return $this->isAddOn() ? \App\Support\Cip\Numbering::LANE_ADD_ON : \App\Support\Cip\Numbering::LANE_APPLICATION;
    }

    public function isPostApproval(): bool
    {
        return $this->phase === Phase::POST_APPROVAL;
    }

    /**
     * Filed as an Add-On, whichever lane it stands in now.
     *
     * `phase` is where the file is working. An approved Add-On goes on to
     * post-approval and is a post-approval file from then on, but it is
     * still the spouse or dependant it was filed for, and the type recorded
     * at filing keeps saying so after the phase has moved.
     */
    public function isAddOn(): bool
    {
        return $this->phase === Phase::ADD_ON || filled($this->addon_type);
    }

    /** The granted file this Add-On was filed against. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_application_id');
    }

    /** Add-On filings that name this application as their parent. */
    public function addOns(): HasMany
    {
        return $this->hasMany(self::class, 'parent_application_id');
    }

    /** Who asked an administrator to delete this file, while that is open. */
    public function deletionRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deletion_requested_by');
    }

    /** Who asked the firm to appeal, when one has. */
    public function appealRequestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'appeal_requested_by');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(CipProvider::class, 'provider_id');
    }

    /** The office that may see this file. Null is the firm's own book. */
    public function location(): BelongsTo
    {
        return $this->belongsTo(CompanyLocation::class, 'location_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignedOfficer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_officer_id');
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'folder_id');
    }

    public function postApprovalFolder(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'post_approval_folder_id');
    }

    public function decisionLetterFile(): BelongsTo
    {
        return $this->belongsTo(FileItem::class, 'decision_letter_file_id');
    }

    public function people(): HasMany
    {
        return $this->hasMany(CipPerson::class, 'application_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(CipApplicationAssignment::class, 'application_id');
    }

    /**
     * Corrections somebody has asked an administrator to make.
     *
     * A relation rather than a query in the presenter, so a listing can eager
     * load it: person edits are open in both lanes now, and asking per row
     * cost one query per application on every page of the table.
     */
    public function pendingPersonChanges(): HasMany
    {
        return $this->hasMany(CipPersonChangeRequest::class, 'application_id')
            ->where('status', CipPersonChangeRequest::STATUS_PENDING)
            ->orderBy('id');
    }

    /** Official documents sent back for correction, newest last. See Corrections. */
    public function corrections(): HasMany
    {
        return $this->hasMany(CipCorrection::class, 'application_id')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CipEvent::class, 'application_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CipApplicationMessage::class, 'application_id');
    }

    /**
     * Main applicant + sponsor (if any) + dependents, shown as "F4". Family
     * size appears in the main table and in every email subject, so both read
     * this one computer.
     */
    public function familySize(): int
    {
        /*
         * Counted from the loaded family where there is one.
         *
         * `people()->count()` is a query, and this is read twice for every
         * application on a page — once for the number and once for the "F6"
         * label — so a sync page of fifty was a hundred COUNT statements for a
         * relation the same request had already fetched in full.
         */
        $people = $this->relationLoaded('people')
            ? $this->people->count()
            : $this->people()->count();

        return max(1, $people);
    }

    public function familyLabel(): string
    {
        return 'F'.$this->familySize();
    }
}
