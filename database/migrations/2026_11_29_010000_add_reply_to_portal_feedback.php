<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The reply an administrator writes on the Feedback page. The person who
     * sent the feedback reads it there, so the thread does not live in email.
     */
    public function up(): void
    {
        Schema::table('portal_feedback', function (Blueprint $table) {
            $table->text('reply')->nullable()->after('admin_notes');
            $table->timestamp('replied_at')->nullable()->after('reply');
        });
    }

    public function down(): void
    {
        Schema::table('portal_feedback', function (Blueprint $table) {
            $table->dropColumn(['reply', 'replied_at']);
        });
    }
};
