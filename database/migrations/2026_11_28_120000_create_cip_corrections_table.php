<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An official document sent back for correction after approval.
     *
     * A flag beside the file's status, not a status: the file keeps its stage
     * while a correction is open. One row per request; receipt fills the
     * second half of the same row, so a report counts both from one table.
     */
    public function up(): void
    {
        Schema::create('cip_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('cip_applications')->cascadeOnDelete();
            $table->string('document', 32);
            $table->date('requested_at');
            $table->text('reason');
            $table->text('notes')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('received_at')->nullable();
            $table->text('received_details')->nullable();
            $table->text('received_notes')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['application_id', 'received_at']);
            $table->index(['document', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cip_corrections');
    }
};
