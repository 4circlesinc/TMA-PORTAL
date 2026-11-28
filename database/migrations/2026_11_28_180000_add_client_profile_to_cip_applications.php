<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A client brought into the portal for communication and documents, not
     * as an application: no checklist, no requirement gates, any status set
     * by hand, numbered in its own [Code]-CL-YY series.
     */
    public function up(): void
    {
        Schema::table('cip_applications', function (Blueprint $table) {
            $table->boolean('is_client_profile')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('cip_applications', function (Blueprint $table) {
            $table->dropIndex(['is_client_profile']);
            $table->dropColumn('is_client_profile');
        });
    }
};
