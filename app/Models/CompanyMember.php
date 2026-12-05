<?php

namespace App\Models;

use App\Support\Companies\CompanyRoles;
use App\Support\Companies\NotificationEmail;
use App\Support\Messaging\ClientConversations;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One person's membership of a company account.
 *
 * A member can exist before they have a login: `user_id` stays null until they
 * accept their invitation, which is what lets a company be set up in full and
 * its people invited afterwards. Everything that grants access therefore has to
 * check {@see self::isActive()} *and* that there is a user behind it.
 */
#[Fillable([
    'uuid', 'company_id', 'location_id', 'user_id', 'client_id', 'name', 'email', 'job_title',
    'role', 'is_primary', 'status', 'added_by', 'removed_at', 'removed_by',
    ...CompanyRoles::ABILITIES,
])]
class CompanyMember extends Model
{
    public const STATUS_INVITED = 'invited';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REMOVED = 'removed';

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'removed_at' => 'datetime',
            'can_view_bookings' => 'boolean',
            'can_manage_bookings' => 'boolean',
            'can_view_files' => 'boolean',
            'can_upload_files' => 'boolean',
            'can_view_invoices' => 'boolean',
            'can_view_contracts' => 'boolean',
            'can_sign_contracts' => 'boolean',
            'can_invite_others' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CompanyMember $member) {
            $member->uuid ??= (string) Str::uuid();
        });

        // Being the firm's one notification email is a choice about somebody
        // on its list. Leaving the list ends it, and so does coming back:
        // the row is revived, and nobody chose them a second time.
        static::updated(function (CompanyMember $member) {
            if ($member->wasChanged('status')
                && ($member->isRemoved() || $member->getOriginal('status') === self::STATUS_REMOVED)) {
                NotificationEmail::forget($member);
            }
            // Left a firm or moved to another: the case chats go with the firm.
            if ($member->wasChanged(['status', 'company_id', 'user_id'])) {
                self::pruneChatsFor([$member->user_id, $member->getOriginal('user_id')]);
            }
        });
        static::deleted(function (CompanyMember $member) {
            NotificationEmail::forget($member);
            self::pruneChatsFor([$member->user_id]);
        });
    }

    /** @param  array<int, mixed>  $userIds */
    private static function pruneChatsFor(array $userIds): void
    {
        User::query()
            ->whereIn('id', array_values(array_unique(array_filter($userIds))))
            ->get()
            ->each(fn (User $user) => ClientConversations::pruneForUser($user));
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(CompanyLocation::class, 'location_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** Members who have not been removed — invited ones included. */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('status', '!=', self::STATUS_REMOVED);
    }

    /** Members who can actually sign in and use their access right now. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)->whereNotNull('user_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->user_id !== null;
    }

    public function isRemoved(): bool
    {
        return $this->status === self::STATUS_REMOVED;
    }

    /** Does this member hold the ability? Removed members hold nothing. */
    public function can(string $ability): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        return in_array($ability, CompanyRoles::ABILITIES, true)
            && (bool) $this->{$ability};
    }

    public function roleLabel(): string
    {
        return CompanyRoles::label($this->role);
    }

    /** A live portal login, not one sitting in the Recycle Bin. */
    public function hasLiveAccount(): bool
    {
        if ($this->user_id === null) {
            return false;
        }

        if ($this->relationLoaded('user')) {
            return $this->user !== null;
        }

        return $this->user()->exists();
    }

    /** The display name, whether or not they have an account yet. */
    public function displayName(): string
    {
        return $this->user?->name ?: ($this->name ?: ($this->email ?: 'Company member'));
    }

    public function displayEmail(): ?string
    {
        return $this->user?->email ?: $this->email;
    }

    /** @return array<string, mixed> */
    public function toRecord(): array
    {
        $abilities = [];
        foreach (CompanyRoles::ABILITIES as $ability) {
            $abilities[Str::camel($ability)] = (bool) $this->{$ability};
        }

        $location = $this->location;

        return [
            'id' => $this->uuid,
            'name' => $this->displayName(),
            'email' => $this->displayEmail(),
            'jobTitle' => $this->job_title,
            'locationId' => $location?->uid,
            'locationName' => $location?->name,
            'locationKind' => $location?->kind,
            'role' => $this->role,
            'roleLabel' => $this->roleLabel(),
            'primary' => $this->is_primary,
            'status' => $this->status,
            'hasAccount' => $this->hasLiveAccount(),
            // Their own picture, else the face their email address carries (directory / Gravatar).
            'avatar' => $this->user?->photoUrl() ?: ($this->displayEmail() ? MailSenderPhoto::faceUrlFor($this->displayEmail()) : null),
            'clientUid' => $this->client?->uid,
            'accountType' => $this->user?->account_type,
            'abilities' => $abilities,
            'addedAt' => $this->created_at?->toIso8601String(),
            'removedAt' => $this->removed_at?->toIso8601String(),
        ];
    }
}
