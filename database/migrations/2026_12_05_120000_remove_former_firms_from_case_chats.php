<?php

use App\Models\Conversation;
use App\Support\Messaging\ClientConversations;
use Illuminate\Database\Migrations\Migration;

/*
 * A case chat's service-provider side was only ever added to, so a file moved
 * to another firm, or a person who left a firm, kept reading that applicant's
 * messages (reported 2026-12-05). Transfers and membership changes now take
 * the old side off; this does the same once for every chat already affected.
 *
 * Down does nothing: those people should not have been there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Conversation::query()
            ->where('subject', Conversation::SUBJECT_PROVIDER)
            ->whereNotNull('client_id')
            ->orderBy('id')
            ->chunkById(200, function ($conversations) {
                $conversations->each(fn (Conversation $conversation) => ClientConversations::pruneProviderSide($conversation));
            });
    }

    public function down(): void
    {
        // Nothing to undo: see above.
    }
};
