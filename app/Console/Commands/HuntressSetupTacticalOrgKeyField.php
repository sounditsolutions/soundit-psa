<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\Tactical\TacticalClient;
use App\Services\Tactical\TacticalClientException;
use App\Support\ControlDConfig;
use App\Support\HuntressConfig;
use App\Support\TacticalConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * One-time setup for the Huntress org key: finds the Tactical client custom field the key is
 * stored in, creates it when it is missing, and saves its id in the PSA.
 *
 * Tactical's create call (tacticalrmm, core/views.py GetAddCustomFields.post) answers "ok"
 * without an id, so after a create the field list is read again to get it.
 */
class HuntressSetupTacticalOrgKeyField extends Command
{
    /** Refused by id, whatever the Control D setting holds. */
    private const RESERVED_FIELD_ID = 18;

    protected $signature = 'huntress:setup-tactical-org-key-field
                            {--write : Create the field if it is missing and save its ID. Without this, nothing is changed}
                            {--clear : Clear the saved field ID instead. Tactical is not called}';

    protected $description = 'Find or create the Tactical client field for the Huntress org key and save its ID';

    public function handle(): int
    {
        $saved = trim((string) HuntressConfig::get('tactical_client_org_key_field_id'));
        $this->line('Saved field ID now: '.($saved === '' ? 'not set' : $saved));

        if ($this->option('clear')) {
            return $this->clear($saved);
        }
        if (! HuntressConfig::isEnabled() || ! TacticalConfig::isEnabled()) {
            return $this->refuse('Huntress must be switched on, and Tactical configured and switched on, in Settings > Integrations.');
        }

        $client = app(TacticalClient::class);
        $name = HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_NAME;

        try {
            $matches = $this->matches($client);
        } catch (TacticalClientException $e) {
            return $this->refuse("The field list could not be read: {$e->getMessage()}.");
        }
        if ($matches === null) {
            return $this->refuse('Tactical\'s answer was not a field list.');
        }

        $created = false;
        if ($matches === []) {
            if ($saved !== '') {
                return $this->refuse("Tactical has no client field named {$name}, but a field ID is saved. Check it, then clear it with --clear --write.");
            }
            if (! $this->option('write')) {
                $this->info("Dry run: would create the client text field {$name} in Tactical, and save its ID if it passes the same checks. Nothing was changed.");

                return self::SUCCESS;
            }

            try {
                $answer = $client->post('core/customfields/', ['model' => 'client', 'name' => $name, 'type' => 'text']);
            } catch (TacticalClientException $e) {
                $status = $e->statusCode();
                if ($status !== null && $status >= 400 && $status < 500 && $status !== 408) {
                    return $this->refuse("Tactical refused to create the field (HTTP {$status}).");
                }

                return $this->unclear($e->getMessage());
            }
            // The client does not follow redirects, so a redirect or a web page also arrives here.
            if ($answer !== 'ok') {
                return $this->unclear('the answer was not "ok"');
            }
            Log::info('[Huntress] Create call for the Tactical org key field was accepted', ['name' => $name]);
            $created = true;
            $this->info("Tactical accepted the create call for the client text field {$name}.");

            try {
                $matches = $this->matches($client);
            } catch (TacticalClientException) {
                $matches = null;
            }
            if ($matches === null || $matches === []) {
                $this->error('The new field could not be read back, so no ID was saved. Check the field list in Tactical before running this again.');

                return self::FAILURE;
            }
        }

        if (count($matches) > 1) {
            return $this->refuse('Tactical has '.count($matches)." client fields named {$name}.", saveOnly: true, created: $created);
        }

        $id = $matches[0]['id'] ?? null;
        if (! is_int($id) || $id < 1) {
            return $this->refuse('The field has no usable ID.', saveOnly: true, created: $created);
        }
        if (($matches[0]['type'] ?? null) !== 'text') {
            return $this->refuse("Field {$id} is not a text field.", saveOnly: true, created: $created);
        }
        if ($id === self::RESERVED_FIELD_ID || $id === ControlDConfig::tacticalClientOrgFieldId()) {
            return $this->refuse("Field {$id} is reserved for Control D.", saveOnly: true, created: $created);
        }
        if (! $this->hasNoDefault($matches[0])) {
            return $this->refuse($this->defaultRefusal($matches[0], $id), saveOnly: true, created: $created);
        }
        if ($saved === (string) $id) {
            $this->info("Field {$id} is already saved. Nothing was changed.");

            return self::SUCCESS;
        }
        if ($saved !== '') {
            return $this->refuse("The field in Tactical is {$id}, but {$saved} is saved. Check it, then clear it with --clear --write.", saveOnly: true);
        }
        if (! $this->option('write')) {
            $this->info("Dry run: would save field ID {$id}. Nothing was changed.");

            return self::SUCCESS;
        }

        Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, (string) $id);
        Log::info('[Huntress] Tactical org key field ID saved', ['old' => null, 'new' => $id]);
        $this->info("Saved field ID {$id}. Old value: not set.");
        $this->line("To undo the saved ID: php artisan {$this->getName()} --clear --write (the field stays in Tactical)");

        return self::SUCCESS;
    }

    private function clear(string $saved): int
    {
        if ($saved === '') {
            $this->info('No field ID is saved. Nothing was changed.');

            return self::SUCCESS;
        }
        if (! $this->option('write')) {
            $this->info("Dry run: would clear the saved field ID {$saved}. Nothing was changed.");

            return self::SUCCESS;
        }

        Setting::setValue(HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_SETTING, '');
        Log::info('[Huntress] Tactical org key field ID cleared', ['old' => $saved, 'new' => null]);
        $this->info("Cleared the saved field ID. Old value: {$saved}. The field in Tactical was not touched.");

        return self::SUCCESS;
    }

    /**
     * Client fields with the exact name, or null when the answer was not a field list.
     *
     * @return list<array<array-key, mixed>>|null
     */
    private function matches(TacticalClient $client): ?array
    {
        $fields = $client->getCustomFields();

        return $fields === null ? null : array_values(array_filter(
            $fields,
            fn (array $field): bool => ($field['model'] ?? null) === 'client'
                && ($field['name'] ?? null) === HuntressConfig::TACTICAL_CLIENT_ORG_KEY_FIELD_NAME,
        ));
    }

    /**
     * True only when the row shows all three defaults Tactical keeps for a field (core/models.py
     * CustomField) and each is empty. A missing key is not an empty default.
     *
     * @param  array<array-key, mixed>  $field
     */
    private function hasNoDefault(array $field): bool
    {
        foreach (['default_value_string', 'default_value_bool', 'default_values_multiple'] as $key) {
            if (! array_key_exists($key, $field)) {
                return false;
            }
        }

        return in_array($field['default_value_string'], [null, ''], true)
            && $field['default_value_bool'] === false
            && in_array($field['default_values_multiple'], [null, []], true);
    }

    /**
     * The reason a field that failed hasNoDefault() is refused. Call it only after the text-type
     * check: two of the messages speak of a text field. Tactical gives a text field's scripts only
     * default_value_string (core/models.py CustomField.default_value), and its form shows only
     * that one for a text field, so a checkbox or list default is named separately, also when
     * there is a text default too. A default's current value is never printed.
     *
     * @param  array<array-key, mixed>  $field
     */
    private function defaultRefusal(array $field, int $id): string
    {
        $unclear = [];
        foreach (['default_value_string', 'default_value_bool', 'default_values_multiple'] as $key) {
            if (! array_key_exists($key, $field)) {
                $unclear[] = "missing: {$key}";

                continue;
            }
            $readable = match ($key) {
                'default_value_string' => $field[$key] === null || is_string($field[$key]),
                'default_value_bool' => is_bool($field[$key]),
                'default_values_multiple' => $field[$key] === null || is_array($field[$key]),
            };
            if (! $readable) {
                $unclear[] = "unexpected value: {$key}";
            }
        }
        if ($unclear !== []) {
            return "Tactical's answer did not show all three defaults of field {$id} in the expected form (".implode(', ', $unclear).'). This command cannot check the field, so it does not accept it.';
        }
        if (! in_array($field['default_value_string'], [null, ''], true)) {
            if ($field['default_value_bool'] || ! in_array($field['default_values_multiple'], [null, []], true)) {
                return "Field {$id} has a default value. A script would get that default for every client without its own key. The field also holds a checkbox or list default, which Tactical's form does not show for a text field. Clear the text default in Tactical's form. If the field is marked Required, untick that too. Clear the other default with Tactical's API: PUT core/customfields/{$id}/ with default_value_bool false and default_values_multiple []. Then run this again.";
            }

            return "Field {$id} has a default value. A script would get that default for every client without its own key. Clear the field's default in Tactical. If the field is marked Required, untick that too. Then run this again.";
        }

        return "Field {$id} is a text field but also holds a checkbox or list default. Tactical's form does not show that default for a text field. This command does not accept the field. Tactical's API can clear it: PUT core/customfields/{$id}/ with default_value_bool false and default_values_multiple [].";
    }

    private function unclear(string $reason): int
    {
        $this->error("The create call gave no clear answer: {$reason}. The field may or may not exist. No ID was saved and the call was not repeated. The next run reads the field list first.");

        return self::FAILURE;
    }

    /**
     * $saveOnly: the create call may already have run, so only the saved ID is known to be unchanged.
     * $created: this run's create call was accepted, so the field is now in Tactical.
     */
    private function refuse(string $reason, bool $saveOnly = false, bool $created = false): int
    {
        $this->error($reason
            .($saveOnly ? ' The saved field ID was not changed.' : ' Nothing was changed.')
            .($created ? ' The field this run created is still in Tactical. This command does not delete it.' : ''));

        return self::FAILURE;
    }
}
