<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Every document in an applicant's folder now carries that applicant's
 * application and CIP numbers as tags, found through `folders.client_id`.
 * Folders made by hand inside an applicant's folder did not inherit it until
 * now (FolderTree::create does from today), so their files had no tags and
 * no number search found them. The same parent-to-child fill as
 * 2026_08_25_140000_backfill_folder_client_ids: only NULLs, until nothing moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        for ($depth = 0; $depth < 32; $depth++) {
            $filled = DB::table('folders')
                ->whereNull('client_id')
                ->whereIn('parent_id', fn ($q) => $q
                    ->select('id')
                    ->from('folders')
                    ->whereNotNull('client_id'))
                ->update([
                    'client_id' => DB::raw(
                        '(select p.client_id from folders p where p.id = folders.parent_id)'
                    ),
                ]);

            if ($filled === 0) {
                break;
            }
        }
    }

    public function down(): void
    {
        // Which were NULL before is not recorded. Nothing to undo.
    }
};
