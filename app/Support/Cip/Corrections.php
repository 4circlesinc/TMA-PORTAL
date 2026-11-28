<?php

namespace App\Support\Cip;

use App\Models\CipApplication;
use App\Models\CipCorrection;
use App\Models\CipEvent;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Corrections to official documents issued after approval.
 *
 * Deliberately NOT a status. A COR correction can land while the file stands
 * at Pending NIC; replacing the status would lose the file's place in its
 * queue, its notices and its stage order. So the file keeps its status and a
 * correction rides beside it as a flag ("Pending Correction · COR") until the
 * corrected document is recorded as received. Staff may keep moving the file
 * the whole time.
 */
class Corrections
{
    public const DOCUMENTS = [
        'notification_letter' => 'Notification Letter',
        'cor' => 'COR',
        'nic' => 'NIC',
        'passport' => 'Passport',
    ];

    public const PENDING_LABEL = 'Pending Correction';

    public const RECEIVED_LABEL = 'Correction Received';

    public static function documentLabel(string $document): string
    {
        return self::DOCUMENTS[$document] ?? $document;
    }

    /** Approved, or anywhere in post-approval: where official documents exist. */
    public static function applies(CipApplication $application): bool
    {
        return $application->status === Status::GRANTED
            || $application->decision === CipApplication::DECISION_GRANTED
            || $application->isPostApproval();
    }

    /** The firm records corrections; the provider side only reads them. */
    public static function mayRecord(?User $actor, CipApplication $application): bool
    {
        return self::applies($application) && CipAccess::canChangeApplicationStatus($actor);
    }

    /**
     * @throws AuthorizationException
     * @throws \InvalidArgumentException
     */
    public static function request(
        CipApplication $application,
        User $actor,
        string $document,
        Carbon $requestedAt,
        string $reason,
        ?string $notes = null,
    ): CipCorrection {
        self::guard($actor, $application, $document);

        return DB::transaction(function () use ($application, $actor, $document, $requestedAt, $reason, $notes) {
            $correction = CipCorrection::create([
                'application_id' => $application->id,
                'document' => $document,
                'requested_at' => $requestedAt->toDateString(),
                'reason' => $reason,
                'notes' => $notes,
                'requested_by' => $actor->id,
            ]);

            Engine::record($application, CipEvent::ACTION_CORRECTION_REQUESTED, $actor, [
                'correctionId' => $correction->id,
                'document' => $document,
                'requestedAt' => $requestedAt->toDateString(),
                'reason' => $reason,
                'notes' => $notes,
            ]);
            $application->touch();

            return $correction;
        });
    }

    /**
     * Record the corrected document as received, against the oldest open
     * request for that document.
     *
     * @throws AuthorizationException
     * @throws \InvalidArgumentException no open correction for that document
     */
    public static function receive(
        CipApplication $application,
        User $actor,
        string $document,
        Carbon $receivedAt,
        string $details,
        ?string $notes = null,
    ): CipCorrection {
        self::guard($actor, $application, $document);

        return DB::transaction(function () use ($application, $actor, $document, $receivedAt, $details, $notes) {
            $correction = CipCorrection::where('application_id', $application->id)
                ->where('document', $document)
                ->whereNull('received_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($correction === null) {
                throw new \InvalidArgumentException(
                    'There is no open correction for the '.self::documentLabel($document).' on this file.',
                );
            }

            $correction->forceFill([
                'received_at' => $receivedAt->toDateString(),
                'received_details' => $details,
                'received_notes' => $notes,
                'received_by' => $actor->id,
            ])->save();

            Engine::record($application, CipEvent::ACTION_CORRECTION_RECEIVED, $actor, [
                'correctionId' => $correction->id,
                'document' => $document,
                'receivedAt' => $receivedAt->toDateString(),
                'details' => $details,
                'notes' => $notes,
            ]);
            $application->touch();

            return $correction;
        });
    }

    /**
     * What every application payload carries: the flag beside the status,
     * the full history, and whether this reader may record either step.
     *
     * The flag is the open corrections if any; otherwise the latest received
     * one, so "Correction Received · COR" shows until the next request.
     *
     * @return array<string, mixed>
     */
    public static function payload(CipApplication $application, ?User $viewer): array
    {
        $rows = $application->relationLoaded('corrections')
            ? $application->corrections
            : $application->corrections()->with(['requester:id,name', 'receiver:id,name'])->get();

        $open = $rows->filter(fn (CipCorrection $c) => $c->isOpen())->values();
        $latest = $rows->sortByDesc('id')->first();

        $flag = null;
        if ($open->isNotEmpty()) {
            $flag = [
                'state' => 'pending',
                'label' => self::PENDING_LABEL,
                'documents' => $open->map(fn ($c) => self::documentLabel($c->document))->unique()->values()->all(),
            ];
        } elseif ($latest !== null) {
            $flag = [
                'state' => 'received',
                'label' => self::RECEIVED_LABEL,
                'documents' => [self::documentLabel($latest->document)],
            ];
        }

        $mayRecord = self::mayRecord($viewer, $application);

        return [
            'correction' => $flag,
            'corrections' => $rows->sortByDesc('id')->values()->map(fn (CipCorrection $c) => [
                'id' => $c->id,
                'document' => $c->document,
                'documentLabel' => self::documentLabel($c->document),
                'requestedAt' => $c->requested_at?->toDateString(),
                'reason' => $c->reason,
                'notes' => $c->notes,
                'requestedBy' => $c->requester?->name,
                'receivedAt' => $c->received_at?->toDateString(),
                'receivedDetails' => $c->received_details,
                'receivedNotes' => $c->received_notes,
                'receivedBy' => $c->receiver?->name,
            ])->all(),
            'canRequestCorrection' => $mayRecord,
            'canReceiveCorrection' => $mayRecord && $open->isNotEmpty(),
            'openCorrectionDocuments' => $open->pluck('document')->unique()->values()->all(),
        ];
    }

    /**
     * @throws AuthorizationException
     * @throws \InvalidArgumentException
     */
    private static function guard(User $actor, CipApplication $application, string $document): void
    {
        if (! array_key_exists($document, self::DOCUMENTS)) {
            throw new \InvalidArgumentException('Choose which document needs correcting.');
        }

        if (! CipAccess::canChangeApplicationStatus($actor)) {
            throw new AuthorizationException('Only the firm records document corrections.');
        }

        if (! self::applies($application)) {
            throw new \InvalidArgumentException('Corrections can be recorded once the application is approved.');
        }
    }
}
