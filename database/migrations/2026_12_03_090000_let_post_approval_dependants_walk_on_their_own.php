<?php

use App\Models\CipApplication;
use App\Support\Cip\Phase;
use App\Support\Cip\PersonStatus;
use Illuminate\Database\Migrations\Migration;

/*
 * Dependants in post-approval now walk the lane on their own. Until now a
 * dependant's step was read off the application, so none of them has days
 * of their own for the steps the file recorded for everyone. Give each the
 * application's days up to where they stand, then let the new rule settle
 * them: nobody moves at the switch.
 *
 * Down leaves the days in place. The old rule reads a dependant's own NIC
 * and passport days and ignores the COR ones, so it works with them there.
 */
return new class extends Migration
{
    public function up(): void
    {
        CipApplication::query()
            ->where('phase', Phase::POST_APPROVAL)
            ->with('people')
            ->chunkById(100, function ($applications) {
                foreach ($applications as $application) {
                    foreach ($application->people as $person) {
                        $person->setRelation('application', $application);
                        PersonStatus::seedIndependent($person, $application);
                    }
                    PersonStatus::settle($application->fresh());
                }
            });
    }

    public function down(): void
    {
        // Nothing to undo: see above.
    }
};
