<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One piece of feedback sent from inside the portal (Send feedback):
 * a suggestion, an improvement request, a bug report or general feedback.
 * Administrators read and reply to it on the Feedback page.
 */
class PortalFeedback extends Model
{
    protected $table = 'portal_feedback';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'replied_at' => 'datetime',
        ];
    }

    public const CATEGORIES = [
        'feature' => 'Feature Suggestion',
        'improvement' => 'Improvement Request',
        'bug' => 'Bug Report',
        'general' => 'General Feedback',
    ];

    public const STATUSES = [
        'new' => 'New',
        'under_review' => 'Under Review',
        'in_progress' => 'In Progress',
        'completed' => 'Completed',
        'declined' => 'Declined',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return array<string, mixed> */
    public function toRecord(bool $forAdmin): array
    {
        return [
            'id' => $this->uuid,
            'category' => $this->category,
            'categoryLabel' => self::CATEGORIES[$this->category] ?? $this->category,
            'subject' => $this->subject,
            'description' => $this->description,
            'status' => $this->status,
            'statusLabel' => self::STATUSES[$this->status] ?? $this->status,
            'pageUrl' => $this->page_url,
            'attachment' => $this->attachment_path ? [
                'name' => $this->attachment_name,
                'url' => '/portal/feedback/'.$this->uuid.'/attachment',
            ] : null,
            'from' => $this->user ? ['name' => $this->user->name, 'email' => $this->user->email] : null,
            'submittedAt' => $this->created_at?->toIso8601String(),
            // The reply is for the person who sent this. Notes stay internal.
            'reply' => $this->reply,
            'repliedAt' => $this->replied_at?->toIso8601String(),
            'notes' => $forAdmin ? $this->admin_notes : null,
            'reviewedBy' => $forAdmin ? $this->reviewer?->name : null,
        ];
    }
}
