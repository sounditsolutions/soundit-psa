<?php

namespace App\Support;

use App\Models\Person;
use App\Rules\StrictEmailAddress;

/** The address rules of a person's main and additional addresses, for the person form and the agent contact tools. */
class PersonAddressRules
{
    /** @return array<string, array<int, mixed>> $person is null for a new person */
    public static function rules(?Person $person = null): array
    {
        return [
            'email' => ['bail', 'nullable', 'string', 'max:255', new StrictEmailAddress([$person?->email])],
            'additional_emails.*.email' => ['bail', 'required', 'string', 'max:255', new StrictEmailAddress(self::additional($person))],
        ];
    }

    /**
     * Puts back the stored form of each address that was sent back unchanged, so saving
     * another field leaves it as stored.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function keepStored(array $input, Person $person): array
    {
        if (isset($input['email'])) {
            $input['email'] = StrictEmailAddress::asStored($input['email'], [$person->email]);
        }
        if (is_array($input['additional_emails'] ?? null)) {
            $stored = self::additional($person);
            foreach ($input['additional_emails'] as $i => $entry) {
                if (is_array($entry) && isset($entry['email'])) {
                    $input['additional_emails'][$i]['email'] = StrictEmailAddress::asStored($entry['email'], $stored, anyCase: true);
                }
            }
        }

        return $input;
    }

    /** @return array<int, string> */
    private static function additional(?Person $person): array
    {
        return $person?->additionalEmailAddresses()->pluck('email')->all() ?? [];
    }
}
