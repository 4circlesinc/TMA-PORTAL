<?php

use App\Models\CipApplication;
use App\Support\Cip\Tree;
use Illuminate\Database\Migrations\Migration;

/*
 * An applicant's hub record and folder are minted by the first autosave,
 * which can fire with only the first name typed. They then kept that half
 * name ("MEI" instead of "MEI WEI"), most visibly on Add-Ons (reported
 * 2026-12-05). Tree::syncClientName now lets a record the application minted
 * follow its person; this puts every one already named short right, folder
 * included. Records already in step are left alone, and a record made by
 * hand (not minted by its application) is never touched.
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
        // The short names were a mistake; nothing to put back.
    }
};
