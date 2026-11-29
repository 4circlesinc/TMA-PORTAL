<?php

namespace App\Support\Cip;

use App\Models\CipApplication;
use App\Models\CipCorrection;
use App\Models\CipEvent;
use App\Models\CipPerson;
use App\Models\User;
use App\Support\Access\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Corrections to official documents issued after approval.
 *
 * Deliberately NOT a status. A COR correction can land while the file stands
 * at Pending NIC; replacing the status would lose the file's place in its
 * queue, its notices and its stage order. So the file keeps its status, and
 * while a correction is open the status chip shows "Pending Correction · COR"
 * in its place until the corrected document is recorded as received. Staff
 * may keep moving the file the whole time.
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
        ?UploadedFile $attachment = null,
    ): CipCorrection {
        self::guard($actor, $application, $document);

        return DB::transaction(function () use ($application, $actor, $document, $requestedAt, $reason, $notes, $attachment) {
            $correction = CipCorrection::create([
                'application_id' => $application->id,
                'document' => $document,
                'requested_at' => $requestedAt->toDateString(),
                'reason' => $reason,
                'notes' => $notes,
                'requested_by' => $actor->id,
            ]);

            if ($attachment !== null) {
                $file = StatusAttachment::keep($application, $attachment, $actor, name: self::markedName($attachment));
                $correction->forceFill(['file_id' => $file->id])->save();
            }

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
        ?UploadedFile $attachment = null,
    ): CipCorrection {
        self::guard($actor, $application, $document);

        return DB::transaction(function () use ($application, $actor, $document, $receivedAt, $details, $notes, $attachment) {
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

            if ($attachment !== null) {
                $file = StatusAttachment::keep($application, $attachment, $actor, name: self::markedName($attachment));
                $correction->forceFill(['file_id' => $file->id])->save();
            }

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
     * The service provider files the corrected document against the oldest
     * open request for that document. The file keeps its status; the firm
     * still records receipt.
     *
     * @throws AuthorizationException
     * @throws \InvalidArgumentException
     */
    public static function upload(
        CipApplication $application,
        User $actor,
        string $document,
        UploadedFile $upload,
    ): CipCorrection {
        if (! array_key_exists($document, self::DOCUMENTS)) {
            throw new \InvalidArgumentException('Choose which document you are uploading.');
        }

        if (Role::isStaff($actor) || ! CipAccess::isProviderContact($actor)) {
            throw new AuthorizationException('The service provider uploads the corrected document. The firm records receipt.');
        }

        if (! self::applies($application)) {
            throw new \InvalidArgumentException('Corrections can be recorded once the application is approved.');
        }

        return DB::transaction(function () use ($application, $actor, $document, $upload) {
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

            $application->loadMissing('people');
            $person = $application->people->firstWhere('role', CipPerson::ROLE_MAIN_APPLICANT);
            if ($person === null) {
                throw new \InvalidArgumentException('This application has no main applicant to file the document under.');
            }

            $file = StatusAttachment::store($application, $person, $upload, $actor, self::markedName($upload));
            $correction->forceFill(['file_id' => $file->id])->save();

            Engine::record($application, CipEvent::ACTION_CORRECTION_FILED, $actor, [
                'correctionId' => $correction->id,
                'document' => $document,
                'file_id' => $file->uuid,
                'file_name' => $file->name,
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
            : $application->corrections()->with(['requester:id,name', 'receiver:id,name', 'file:id,uuid,name'])->get();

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
                'fileId' => $c->file?->uuid,
                'fileName' => $c->file?->name,
            ])->all(),
            'canRequestCorrection' => $mayRecord && $open->isEmpty(),
            'canReceiveCorrection' => $mayRecord && $open->isNotEmpty(),
            'canUploadCorrection' => $open->isNotEmpty()
                && $viewer !== null
                && ! Role::isStaff($viewer)
                && CipAccess::isProviderContact($viewer)
                && self::applies($application),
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

    /** "scan.pdf" becomes "scan (Correction).pdf", so the folder says what the copy is. */
    private static function markedName(UploadedFile $upload): string
    {
        $name = $upload->getClientOriginalName();
        $dot = strrpos($name, '.');
        $base = ($dot !== false && $dot > 0) ? substr($name, 0, $dot) : $name;
        $ext = ($dot !== false && $dot > 0) ? substr($name, $dot) : '';
        if (preg_match('/\(Correction\)$/i', rtrim($base)) === 1) {
            return $name;
        }

        $marked = $base.' (Correction)'.$ext;
        if (mb_strlen($marked) <= 255) {
            return $marked;
        }

        $room = 255 - mb_strlen(' (Correction)'.$ext);

        return mb_substr($base, 0, max(1, $room)).' (Correction)'.$ext;
    }
}
