<?php

namespace App\Support\Cip;

use App\Models\CipApplication;
use App\Models\CipEvent;
use App\Models\CipPerson;
use App\Models\CipProvider;
use App\Models\User;
use App\Support\Clients\ClientCustomFields;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
     * The person fields the New Client form shares with the application's
     * main applicant, written to the same columns.
     */
    private const PERSON_FIELDS = [
        'gender', 'dateOfBirth', 'countryOfBirth', 'countryOfResidence',
        'occupation', 'passportNumber', 'netWorth',
    ];

    /**
     * @param  array<string, mixed>  $data  validated by {@see NewClientForm::rules()}
     */
    public static function create(CipProvider $provider, User $creator, array $data): CipApplication
    {
        return DB::transaction(function () use ($provider, $creator, $data) {
            $type = $data['investmentType'] ?? null;
            $stage = ($data['stage'] ?? null) === Phase::POST_APPROVAL ? Phase::POST_APPROVAL : Phase::PRE_APPROVAL;
            $application = Applications::create($provider, $creator, [
                'client_profile' => true,
                'sponsored' => (bool) ($data['sponsored'] ?? false),
                'investment_type' => $type,
                'investment_type_other' => InvestmentType::otherFor($type, $data['investmentTypeOther'] ?? null),
            ], $data['status'] ?? Status::NEW);

            // A client profile may start anywhere; post-approval is its own phase.
            if ($stage === Phase::POST_APPROVAL) {
                $application->forceFill(['phase' => Phase::POST_APPROVAL])->save();
            }

            $person = CipPerson::create(array_merge([
                'application_id' => $application->id,
                'role' => CipPerson::ROLE_MAIN_APPLICANT,
                'first_name' => trim($data['firstName']),
                'last_name' => trim($data['lastName']),
                'email' => $data['email'] ?? null,
                'email_notifications' => (bool) ($data['emailNotifications'] ?? true),
            ], self::personColumns($data)));

            if (filled($data['countryOfResidence'] ?? null)) {
                $person->forceFill(['region' => Countries::region($data['countryOfResidence'])])->save();
            }

            if (filled($data['cipNumber'] ?? null) && CipAccess::canAssignCipNumber($creator)) {
                Submission::adopt($application, $creator, (string) $data['cipNumber']);
            }

            $application->load('people');
            Tree::provision($application, $creator);

            // The hub client record carries the contact details and the custom fields.
            $client = $application->refresh()->client;
            if ($client) {
                $client->forceFill(array_filter([
                    'email' => $data['email'] ?? null,
                    'phone' => $data['phone'] ?? null,
                ]))->save();

                if (is_array($data['custom'] ?? null)) {
                    $blob = is_array($client->data) ? $client->data : [];
                    $blob[ClientCustomFields::VALUE_KEY] = $data['custom'];
                    $client->forceFill(['data' => ClientCustomFields::sanitise($blob)])->save();
                }
            }

            // Filed in the applicant's folder like any application's photo
            // ("NAME - Passport Photo.jpg"), and worn as their likeness.
            if (($data['passportPhoto'] ?? null) instanceof UploadedFile) {
                $person->refresh();
                Intake::filePhoto($person, $data['passportPhoto'], $creator);
                $person->refresh();
                // applyToPerson reaches the client through a relation loaded
                // before the client was provisioned, so set it here too.
                $client?->forceFill(['photo_url' => $person->photo_url])->save();
            }

            return $application->refresh();
        });
    }

    /** @return array<string, mixed> */
    private static function personColumns(array $data): array
    {
        $columns = [];
        foreach (self::PERSON_FIELDS as $field) {
            $value = $data[$field] ?? null;
            if ($value !== null && $value !== '') {
                $columns[Str::snake($field)] = is_string($value) ? trim($value) : $value;
            }
        }

        return $columns;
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
