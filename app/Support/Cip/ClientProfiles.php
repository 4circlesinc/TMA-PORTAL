<?php

namespace App\Support\Cip;

use App\Models\CipApplication;
use App\Models\CipEvent;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * New Client: a person brought into the portal without a full application.
 *
 * The file is an ordinary CIP application row flagged `is_client_profile`, so
 * everything that hangs off a file works for it unchanged — assigned staff and
 * service provider, the client folder and documents, messaging, history and
 * status. What it does not get is the application process: no document
 * checklist (Requirements::isOpen), no requirement gates, any status set by
 * hand (Engine), no status emails, and its own [Code]-CL-YY number series so
 * the firm's application numbers run on without gaps.
 */
class ClientProfiles
{
    /**
     * @param  array{firstName: string, lastName: string, email?: ?string, phone?: ?string}  $data
     */
    public static function create(CipProvider $provider, User $creator, array $data): CipApplication
    {
        return DB::transaction(function () use ($provider, $creator, $data) {
            $application = Applications::create($provider, $creator, [
                'client_profile' => true,
                'sponsored' => false,
            ]);

            CipPerson::create([
                'application_id' => $application->id,
                'role' => CipPerson::ROLE_MAIN_APPLICANT,
                'first_name' => trim($data['firstName']),
                'last_name' => trim($data['lastName']),
                'email' => $data['email'] ?? null,
            ]);

            $application->load('people');
            Tree::provision($application, $creator);

            // The hub client record carries the contact details.
            $client = $application->refresh()->client;
            if ($client) {
                $client->forceFill(array_filter([
                    'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                ]))->save();
            }

            return $application->refresh();
        });
    }

    /**
     * Edit a client profile's details: the person's name and email, and the
     * hub client's name, email and phone. The provider moves through the
     * ordinary transfer, which renumbers and refiles.
     *
     * @param  array{firstName: string, lastName: string, email?: ?string, phone?: ?string}  $data
     */
    public static function update(CipApplication $application, User $actor, array $data): CipApplication
    {
        return DB::transaction(function () use ($application, $actor, $data) {
            $person = $application->people()->where('role', CipPerson::ROLE_MAIN_APPLICANT)->first();
            if ($person) {
                $person->fill([
                    'first_name' => trim($data['firstName']),
                    'last_name' => trim($data['lastName']),
                    'email' => $data['email'] ?? null,
                ])->save();
            }

            $client = $application->client;
            if ($client) {
                $client->forceFill([
                    'name' => trim($data['firstName'].' '.$data['lastName']),
                    'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                ])->save();
            }

            Engine::record($application, CipEvent::ACTION_CLIENT_PROFILE_UPDATED, $actor, []);
            $application->touch();

            return $application->refresh();
        });
    }
}
