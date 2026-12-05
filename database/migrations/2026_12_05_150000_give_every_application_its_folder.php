<?php

use App\Models\CipApplication;
use App\Models\Folder;
use App\Support\Cip\Status;
use App\Support\Cip\Tree;
use Illuminate\Database\Migrations\Migration;

/*
 * An application was found with no folder (reported 2026-12-05). A folder
 * deleted from the File Library went to the recycle bin, and provisioning
 * then found it there and built inside it, unseen. Application folders can
 * no longer be deleted, a binned client folder is now restored when found,
 * and this gives every filed application that is missing its folder one:
 * restored from the bin with its documents where it is there, made new where
 * it is not.
 */
return new class extends Migration
{
    public function up(): void
    {
        CipApplication::query()
            ->where('status', '!=', Status::DRAFT)
            ->with(['client', 'people', 'provider'])
            ->orderBy('id')
            ->chunkById(100, function ($applications) {
                $applications->each(function (CipApplication $application) {
                    if (! $this->missingItsFolder($application)) {
                        return;
                    }
                    rescue(fn () => Tree::provision($application), report: true);
                });
            });
    }

    private function missingItsFolder(CipApplication $application): bool
    {
        $live = fn (?int $id) => $id !== null && Folder::query()->whereKey($id)->exists();

        return ! $live($application->folder_id)
            || ($application->client && ! $live($application->client->folder_id));
    }

    public function down(): void
    {
        // Nothing to undo: folders an application should always have had.
    }
};
