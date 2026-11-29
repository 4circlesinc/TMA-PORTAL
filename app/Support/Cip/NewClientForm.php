<?php

namespace App\Support\Cip;

use App\Models\User;
use App\Support\Clients\ClientCustomFields;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The New Client form: which of its standard fields an administrator has made
 * required. First name, last name and service provider always are; every
 * other field is optional until it is switched on here. Custom fields come
 * from {@see ClientCustomFields}, each with its own Required flag.
 *
 * Stored in `portal_settings` like the custom field definitions.
 */
class NewClientForm
{
    public const KEY = 'cip.new-client-form';

    /** The standard fields an administrator may make required, in form order. */
    public const FIELDS = [
        'passportPhoto' => 'Passport photo',
        'gender' => 'Gender',
        'dateOfBirth' => 'Date of birth',
        'countryOfBirth' => 'Country of birth',
        'countryOfResidence' => 'Country of residence',
        'occupation' => 'Occupation',
        'passportNumber' => 'Passport number',
        'netWorth' => 'Net worth (USD)',
        'email' => 'Email address',
        'phone' => 'Phone',
        'investmentType' => 'Investment type',
        'sponsored' => 'Sponsored',
        'cipNumber' => 'CIP application number',
    ];

    /** @return list<string> the keys an administrator has made required */
    public static function required(): array
    {
        try {
            $stored = Cache::remember('portal-settings.'.self::KEY, 60, function () {
                $row = DB::table('portal_settings')->where('key', self::KEY)->first();

                return $row ? (json_decode($row->value, true) ?: []) : [];
            });
        } catch (Throwable) {
            return [];
        }

        $keys = is_array($stored['required'] ?? null) ? $stored['required'] : [];

        return self::known($keys);
    }

    /** @param  list<string>  $keys  unknown keys are dropped */
    public static function setRequired(array $keys): void
    {
        DB::table('portal_settings')->updateOrInsert(
            ['key' => self::KEY],
            ['value' => json_encode(['required' => self::known($keys)]), 'updated_at' => now()],
        );

        Cache::forget('portal-settings.'.self::KEY);
    }

    /** @return list<array{key: string, label: string, required: bool}> */
    public static function fields(): array
    {
        $required = self::required();

        return array_map(fn ($key) => [
            'key' => $key,
            'label' => self::FIELDS[$key],
            'required' => in_array($key, $required, true),
        ], array_keys(self::FIELDS));
    }

    /** Validation for a new client, with the administrator's required fields applied. */
    public static function rules(User $user): array
    {
        $required = self::required();
        $need = fn (string $key) => in_array($key, $required, true) ? 'required' : 'nullable';

        $rules = [
            'firstName' => ['required', 'string', 'max:120'],
            'lastName' => ['required', 'string', 'max:120'],
            'providerId' => ['required', 'string'],
            'passportPhoto' => [$need('passportPhoto'), 'file', Intake::photoRule()],
            'gender' => [$need('gender'), Rule::in(['Male', 'Female'])],
            'dateOfBirth' => [$need('dateOfBirth'), 'date', 'before:today'],
            'countryOfBirth' => [$need('countryOfBirth'), 'string', Rule::in(Countries::all())],
            'countryOfResidence' => [$need('countryOfResidence'), 'string', Rule::in(Countries::all())],
            'occupation' => [$need('occupation'), 'string', 'max:191'],
            'passportNumber' => [$need('passportNumber'), 'string', 'max:64'],
            'netWorth' => [$need('netWorth'), 'integer', 'min:0', 'max:999999999999999'],
            'email' => [$need('email'), 'email', 'max:255'],
            'emailNotifications' => ['nullable', 'boolean'],
            'phone' => [$need('phone'), 'string', 'max:40'],
            'investmentType' => [$need('investmentType'), Rule::in(array_keys(InvestmentType::ALL))],
            'investmentTypeOther' => ['nullable', 'string', 'max:191'],
            // `present` for a required Sponsored: Laravel reads 0 as empty, and No is an answer.
            'sponsored' => in_array('sponsored', $required, true)
                ? ['present', Rule::in([0, 1, '0', '1', true, false])]
                : ['nullable', 'boolean'],
            // Only someone who may assign the Unit's number may enter one.
            'cipNumber' => CipAccess::canAssignCipNumber($user)
                ? [$need('cipNumber'), 'string', 'max:'.Submission::MAX_LENGTH]
                : ['prohibited'],
            'custom' => ['nullable', 'array'],
            // Where the client starts: either stage, at any status of it.
            'stage' => ['nullable', Rule::in([Phase::PRE_APPROVAL, Phase::POST_APPROVAL])],
            'status' => ['nullable', Rule::in(self::statusesFor(request()->input('stage') ?: Phase::PRE_APPROVAL))],
        ];

        foreach (ClientCustomFields::all() as $field) {
            $rules['custom.'.$field['id']] = [$field['required'] ? 'required' : 'nullable'];
        }

        return $rules;
    }

    /**
     * The statuses a client may start at in a stage: that stage's own, and
     * the ones both stages share (Updates Required, the appeal steps).
     *
     * @return list<string>
     */
    public static function statusesFor(string $stage): array
    {
        return array_values(array_filter(Status::listed(), function (string $status) use ($stage) {
            $lane = Status::laneOf($status);

            return $lane === null || $lane === $stage;
        }));
    }

    /** @return array<string, list<array{value: string, label: string}>> keyed by stage */
    public static function statusOptions(): array
    {
        $out = [];
        foreach ([Phase::PRE_APPROVAL, Phase::POST_APPROVAL] as $stage) {
            $out[$stage] = array_map(
                fn (string $status) => ['value' => $status, 'label' => Status::label($status)],
                self::statusesFor($stage),
            );
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        $messages = [
            'firstName.required' => 'Enter the client’s first name.',
            'lastName.required' => 'Enter the client’s last name.',
            'providerId.required' => 'Choose the client’s service provider.',
            'passportPhoto.required' => 'Upload a square passport photo.',
            'sponsored.present' => 'Choose whether the client is sponsored.',
            'status.in' => 'Choose a status from that stage.',
        ];

        foreach (self::FIELDS as $key => $label) {
            $messages[$key.'.required'] ??= 'Enter the '.lcfirst($label).'.';
        }

        foreach (ClientCustomFields::all() as $field) {
            $messages['custom.'.$field['id'].'.required'] = 'Enter '.$field['label'].'.';
        }

        return $messages;
    }

    /** @return list<string> */
    private static function known(array $keys): array
    {
        return array_values(array_filter(array_keys(self::FIELDS), fn ($k) => in_array($k, $keys, true)));
    }
}
