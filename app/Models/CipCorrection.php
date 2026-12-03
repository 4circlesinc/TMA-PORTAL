<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One correction of an official document, requested and (later) received.
 *
 * Written only by {@see \App\Support\Cip\Corrections}, which also writes the
 * matching cip_events rows, so nothing here is mass-assignable from a request.
 */
class CipCorrection extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'date',
            'received_at' => 'date',
        ];
    }

    public function isOpen(): bool
    {
        return $this->received_at === null;
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(CipApplication::class, 'application_id');
    }

    /** The dependant whose document this is; null for the application's (main applicant's). */
    public function person(): BelongsTo
    {
        return $this->belongsTo(CipPerson::class, 'person_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(FileItem::class, 'file_id');
    }
}
