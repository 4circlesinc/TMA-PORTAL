<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The day the response to the Unit's query went back (QR Submitted). */
    public function up(): void
    {
        Schema::table('cip_applications', function (Blueprint $table) {
            $table->date('qr_submitted_at')->nullable()->after('query_received_at');
        });
    }

    public function down(): void
    {
        Schema::table('cip_applications', function (Blueprint $table) {
            $table->dropColumn('qr_submitted_at');
        });
    }
};
