<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A correction can be a dependant's own: in post-approval each dependant has
 * their own COR, NIC and passport, so a correction of one of those is theirs.
 * Null keeps it the application's (the main applicant's), as every existing
 * row is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cip_corrections', function (Blueprint $table) {
            $table->foreignId('person_id')->nullable()->after('application_id')
                ->constrained('cip_people')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cip_corrections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('person_id');
        });
    }
};
