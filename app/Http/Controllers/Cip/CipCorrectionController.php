<?php

namespace App\Http\Controllers\Cip;

use App\Http\Controllers\Controller;
use App\Models\CipApplication;
use App\Models\CipPerson;
use App\Models\User;
use App\Support\Cip\ApplicationScope;
use App\Support\Cip\Contacts;
use App\Support\Cip\Corrections;
use App\Support\Cip\Intake;
use App\Support\Cip\StatusAttachment;
use App\Support\Realtime\Live;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Correction Required / Correction Received on an approved or post-approval
 * file. Neither moves the status; see {@see Corrections}.
 */
class CipCorrectionController extends Controller
{
    public function store(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'document' => ['required', Rule::in(array_keys(Corrections::DOCUMENTS))],
            'requestedAt' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'personId' => ['nullable', 'string', 'max:64'],
        ], [
            'document.required' => 'Choose the document that needs correcting.',
            'requestedAt.required' => 'Enter the date the correction was requested.',
            'reason.required' => 'Enter the reason for the correction.',
        ]);

        try {
            Corrections::request(
                $application, $user, $data['document'], Carbon::parse($data['requestedAt']),
                trim($data['reason']), $this->blankToNull($data['notes'] ?? null),
                $request->file('attachment'), $this->person($application, $data['personId'] ?? null),
            );
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['document' => $e->getMessage()]);
        }

        return $this->answer($application->refresh(), $user);
    }

    public function receive(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        StatusAttachment::accept($request);

        $data = $request->validate([
            'document' => ['required', Rule::in(array_keys(Corrections::DOCUMENTS))],
            'receivedAt' => ['required', 'date'],
            'details' => ['required', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'personId' => ['nullable', 'string', 'max:64'],
        ], [
            'document.required' => 'Choose the document that was received.',
            'receivedAt.required' => 'Enter the date the correction was received.',
            'details.required' => 'Enter the details of the correction received.',
        ]);

        try {
            Corrections::receive(
                $application, $user, $data['document'], Carbon::parse($data['receivedAt']),
                trim($data['details']), $this->blankToNull($data['notes'] ?? null),
                $request->file('attachment'), $this->person($application, $data['personId'] ?? null),
            );
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['document' => $e->getMessage()]);
        }

        return $this->answer($application->refresh(), $user);
    }

    public function upload(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);

        $data = $request->validate([
            'document' => ['required', Rule::in(array_keys(Corrections::DOCUMENTS))],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,heic', 'max:'.Intake::MAX_DOCUMENT_KB],
            'personId' => ['nullable', 'string', 'max:64'],
        ], [
            'document.required' => 'Choose the document you are uploading.',
            'file.required' => 'Choose the corrected document.',
            'file.mimes' => 'Upload a PDF or an image.',
            'file.max' => 'That file is too large. Keep it under 10MB.',
        ]);

        try {
            Corrections::upload($application, $user, $data['document'], $request->file('file'), $this->person($application, $data['personId'] ?? null));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['document' => $e->getMessage()]);
        }

        return $this->answer($application->refresh(), $user);
    }

    private function answer(CipApplication $application, User $user): JsonResponse
    {
        Live::staffAnd(Live::CIP, Contacts::providerUserIds($application));

        return response()->json([
            'application' => ['id' => $application->uuid] + Corrections::payload($application, $user),
        ]);
    }

    /** The dependant a correction is for, on this application; 404 for anybody else. */
    private function person(CipApplication $application, ?string $uuid): ?CipPerson
    {
        if ($uuid === null || trim($uuid) === '') {
            return null;
        }

        return CipPerson::query()->where('application_id', $application->id)->where('uuid', $uuid)->firstOrFail();
    }

    private function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
