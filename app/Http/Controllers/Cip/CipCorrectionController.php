<?php

namespace App\Http\Controllers\Cip;

use App\Http\Controllers\Controller;
use App\Models\CipApplication;
use App\Models\User;
use App\Support\Cip\ApplicationScope;
use App\Support\Cip\Contacts;
use App\Support\Cip\Corrections;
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

        $data = $request->validate([
            'document' => ['required', Rule::in(array_keys(Corrections::DOCUMENTS))],
            'requestedAt' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'document.required' => 'Choose the document that needs correcting.',
            'requestedAt.required' => 'Enter the date the correction was requested.',
            'reason.required' => 'Enter the reason for the correction.',
        ]);

        try {
            Corrections::request(
                $application, $user, $data['document'], Carbon::parse($data['requestedAt']),
                trim($data['reason']), $this->blankToNull($data['notes'] ?? null),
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

        $data = $request->validate([
            'document' => ['required', Rule::in(array_keys(Corrections::DOCUMENTS))],
            'receivedAt' => ['required', 'date'],
            'details' => ['required', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'document.required' => 'Choose the document that was received.',
            'receivedAt.required' => 'Enter the date the correction was received.',
            'details.required' => 'Enter the details of the correction received.',
        ]);

        try {
            Corrections::receive(
                $application, $user, $data['document'], Carbon::parse($data['receivedAt']),
                trim($data['details']), $this->blankToNull($data['notes'] ?? null),
            );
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

    private function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
