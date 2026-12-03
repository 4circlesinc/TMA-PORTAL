<?php

use App\Models\Client;
use App\Models\CompanyMember;
use App\Models\User;
use App\Support\Access\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Removing somebody from their only firm now suspends their account (the
 * firm's call, 2026-12-03). Accounts removed before then are still active and
 * still listed as such in Users: suspend them by the same rule. Removed from
 * a firm, in no firm now, not firm staff, not a client with a file of their
 * own, and still approved.
 *
 * Down does nothing: an administrator reactivates any one of them from Users.
 */
return new class extends Migration
{
    public function up(): void
    {
        $removed = CompanyMember::query()
            ->where('status', CompanyMember::STATUS_REMOVED)
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id');

        User::query()
            ->whereIn('id', $removed)
            ->where('status', 'approved')
            ->get()
            ->filter(fn (User $user) => ! Role::isStaff($user)
                && ! CompanyMember::query()->active()->where('user_id', $user->id)->exists()
                && ! Client::query()->where('user_id', $user->id)->has('cipApplications')->exists())
            ->each(function (User $user) {
                $user->forceFill(['status' => User::STATUS_SUSPENDED])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            });
    }

    public function down(): void
    {
        // Nothing to undo: see above.
    }
};
