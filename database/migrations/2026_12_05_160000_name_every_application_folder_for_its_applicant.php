<?php

use App\Models\CipApplication;
use App\Support\Cip\Tree;
use Illuminate\Database\Migrations\Migration;

/*
 * Application folders still named "Application GAL26-00001" though the
 * applicant's name was known (reported 2026-12-05): the folder only followed
 * when the client record itself was renamed, and a number the file wore
 * before was not recognised as a stand-in. Tree::syncClientName now always
 * brings the folder in step; this runs it once over every application.
 */
return new class extends Migration
{
    public function up(): void
    {
        CipApplication::query()
            ->whereNotNull('client_id')
            ->with(['client', 'people'])
            ->orderBy('id')
            ->chunkById(200, function ($applications) {
                $applications->each(fn (CipApplication $application) => rescue(
                    fn () => Tree::syncClientName($application),
                    report: true,
                ));
            });
    }

    public function down(): void
    {
        // A folder named for its applicant is what it should always have been.
    }
};
