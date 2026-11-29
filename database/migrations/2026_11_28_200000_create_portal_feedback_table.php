<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Suggestions, issues and improvement ideas sent from inside the portal
     * (Send feedback), reviewed by administrators in Overview > Feedback.
     */
    public function up(): void
    {
        Schema::create('portal_feedback', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('category', 32);
            $table->string('subject', 200);
            $table->text('description');
            $table->string('status', 24)->default('new')->index();
            $table->text('admin_notes')->nullable();
            $table->string('page_url', 500)->nullable();
            $table->string('attachment_path', 255)->nullable();
            $table->string('attachment_name', 255)->nullable();
            $table->string('attachment_mime', 100)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_feedback');
    }
};
