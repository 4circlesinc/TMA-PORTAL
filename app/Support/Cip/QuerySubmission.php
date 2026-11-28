<?php

namespace App\Support\Cip;

use App\Models\CipApplication;
use App\Models\CipEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * QR Submitted: the response to the Unit's query has gone back.
 *
 * The other half of {@see NonCompliance} (Query Received). Same shape: the
 * day is written first, then the engine moves the row, so a report measuring
 * the query-to-response time never reads a date that did not land. From here
 * the file returns to Pending Review, or takes another query; the dates and
 * events of every earlier round stay in the history.
 */
class QuerySubmission
{
    /**
     * @throws \InvalidArgumentException the file is not answering a query
     * @throws \Illuminate\Auth\Access\AuthorizationException
     */
    public static function record(
        CipApplication $application,
        User $actor,
        ?Carbon $submittedAt = null,
        bool $override = false,
        ?string $note = null,
        ?string $message = null,
    ): CipApplication {
        $submittedAt ??= Carbon::now();
        $already = $application->status === Status::QR_SUBMITTED;
        $edge = $already || Engine::canTransition($application, Status::QR_SUBMITTED);
        $override = $override || CipAccess::skipsRequirements($actor);

        if (! $edge && ! $override) {
            throw new \InvalidArgumentException(
                'A query response can only be recorded on a file with a query received.',
            );
        }

        $message = trim((string) $message) ?: null;

        return DB::transaction(function () use ($application, $actor, $submittedAt, $already, $edge, $note, $message) {
            $application->forceFill(['qr_submitted_at' => $submittedAt])->save();

            $meta = ['qrSubmittedAt' => $submittedAt->toDateString()];
            $notice = $message !== null ? ['message' => $message] : [];

            if (! $already) {
                if ($edge) {
                    Engine::apply($application, Status::QR_SUBMITTED, $actor, $meta + $notice);
                } else {
                    Engine::set($application, Status::QR_SUBMITTED, $actor, $meta + $notice + ['note' => (string) $note]);
                }
            }

            Engine::record($application, CipEvent::ACTION_QR_SUBMITTED, $actor, $meta);
            Threads::record($application, $actor, $message);

            return $application->refresh();
        });
    }
}
