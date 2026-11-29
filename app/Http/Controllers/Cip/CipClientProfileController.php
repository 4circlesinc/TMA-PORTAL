<?php

namespace App\Http\Controllers\Cip;

use App\Http\Controllers\Controller;
use App\Support\Access\Role;
use App\Support\Cip\ApplicationScope;
use App\Support\Cip\CipAccess;
use App\Support\Cip\ClientProfiles;
use App\Support\Cip\Intake;
use App\Support\Cip\NewClientForm;
use App\Support\Clients\ClientCustomFields;
use App\Support\Realtime\Live;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Citizenship Applications > New Client: a client profile, not an application.
 * The same people who may file an application may add a client.
 */
class CipClientProfileController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(CipAccess::canCreate($user), 403, 'You cannot add clients.');

        // The administrator's New Client form decides which fields are required.
        $data = $request->validate(NewClientForm::rules($user), NewClientForm::messages());

        // Only a firm this account may file under, the same list the form shows.
        $provider = Intake::providersFor($user)->firstWhere('uuid', $data['providerId']);
        abort_unless($provider, 422, 'Choose a service provider you can file under.');

        $application = ClientProfiles::create($provider, $user, $data);

        Live::staffAnd(Live::CIP, []);

        return response()->json([
            'application' => [
                'id' => $application->uuid,
                'number' => $application->displayNumber(),
                'clientUid' => $application->client?->uid,
                'isClientProfile' => true,
            ],
        ], 201);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $application = ApplicationScope::findOrFail($user, $uuid);
        abort_unless($application->isClientProfile(), 404);
        abort_unless(CipAccess::canEditApplication($user, $application), 403, 'You cannot edit this client.');

        $data = $request->validate([
            'firstName' => ['required', 'string', 'max:120'],
            'lastName' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
        ], [
            'firstName.required' => 'Enter the client’s first name.',
            'lastName.required' => 'Enter the client’s last name.',
        ]);

        $application = ClientProfiles::update($application, $user, $data);
        Live::staffAnd(Live::CIP, []);

        return response()->json([
            'application' => [
                'id' => $application->uuid,
                'number' => $application->displayNumber(),
                'clientUid' => $application->client?->uid,
                'isClientProfile' => true,
            ],
        ]);
    }

    /** The New Client form's settings: the standard fields and which are required, plus custom fields. */
    public function form(Request $request): JsonResponse
    {
        abort_unless(CipAccess::canCreate($request->user()), 403);

        return response()->json([
            'canEdit' => Role::isAdmin($request->user()),
            'fields' => NewClientForm::fields(),
            'customFields' => ClientCustomFields::all(),
            'canAssignCipNumber' => CipAccess::canAssignCipNumber($request->user()),
            'statuses' => NewClientForm::statusOptions(),
        ]);
    }

    public function saveForm(Request $request): JsonResponse
    {
        abort_unless(Role::isAdmin($request->user()), 403, 'Only an administrator can change the New Client form.');

        $data = $request->validate([
            'required' => ['present', 'array'],
            'required.*' => ['string', 'max:64'],
        ]);

        NewClientForm::setRequired($data['required']);

        return $this->form($request);
    }
}
