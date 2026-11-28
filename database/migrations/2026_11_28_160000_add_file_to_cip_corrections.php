<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The corrected document the service provider uploaded, while the
     * correction is still open. Receipt stays a separate act by the firm.
     */
    public function up(): void
    {
        Schema::table('cip_corrections', function (Blueprint $table) {
            $table->foreignId('file_id')->nullable()->after('notes')->constrained('files')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cip_corrections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('file_id');
        });
    }
};
