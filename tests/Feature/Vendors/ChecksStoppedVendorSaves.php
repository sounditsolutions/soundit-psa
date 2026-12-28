<?php

namespace Tests\Feature\Vendors;

use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorContact;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;

/** The eight web saves of vendors and vendor contacts, and what each must answer when the database stops it. */
trait ChecksStoppedVendorSaves
{
    private const SENTENCE = 'Nothing was saved. Another change was in progress at the same time. Send it again.';

    /** Every address here ends in this. */
    private const ADDRESS_END = '@v.example';

    /** @var array<int, string> every log record, with its context and the whole exception chain */
    private array $logged = [];

    /**
     * Saves the records the actions need and signs in an admin. Each entry is the method, the URL, the
     * input, the page it must answer on, and for a contact's button the texts around the sentence.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: string, 4: array<int, string>|null}>
     */
    private function vendorSaves(): array
    {
        $vendor = Vendor::create(['name' => 'Example Backup Co.', 'support_email' => 'own@v.example']);
        $inactive = Vendor::create(['name' => 'Inactive Example', 'support_email' => 'off@v.example', 'is_active' => false]);
        $avery = VendorContact::create(['vendor_id' => $vendor->id, 'name' => 'Avery Example', 'email' => 'avery@v.example']);
        $zoe = VendorContact::create(['vendor_id' => $vendor->id, 'name' => 'Zoe Example', 'email' => 'zoe@v.example', 'is_active' => false]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        // Every field of the two change forms, each unlike the stored value: both records are active.
        $vendorFields = ['name' => 'Renamed Example', 'support_email' => 'n2@v.example', 'what_we_buy' => 'Example backups',
            'support_portal_url' => 'https://portal.example', 'account_number' => 'EX-1', 'relationship_owner_id' => (string) $admin->id,
            'notes' => 'Example note', 'is_active_was' => '0', 'is_active' => '0'];
        $contactFields = ['name' => 'Avery Changed', 'email' => 'n4@v.example', 'role' => 'Example role', 'phone' => '555-0100',
            'is_active_was' => '0', 'is_active' => '0'];

        $page = route('vendors.show', $vendor);

        return [
            'vendor create' => ['post', route('vendors.store'), ['name' => 'New Example', 'support_email' => 'n1@v.example'], route('vendors.create'), null],
            'vendor change' => ['patch', route('vendors.update', $vendor), $vendorFields, route('vendors.edit', $vendor), null],
            'contact create' => ['post', route('vendors.contacts.store', $vendor), ['name' => 'Jordan Example', 'email' => 'n3@v.example'], route('vendors.contacts.create', $vendor), null],
            'contact change' => ['patch', route('vendors.contacts.update', [$vendor, $avery]), $contactFields, route('vendors.contacts.edit', [$vendor, $avery]), null],
            'vendor reactivate' => ['post', route('vendors.reactivate', $inactive), [], route('vendors.show', $inactive), null],
            'contact reactivate' => ['post', route('vendors.contacts.reactivate', [$vendor, $zoe]), [], $page, ['Avery Example', 'Zoe Example', self::SENTENCE]],
            'contact deactivate' => ['post', route('vendors.contacts.deactivate', [$vendor, $avery]), [], $page, ['Avery Example', self::SENTENCE, 'Zoe Example']],
            'vendor deactivate' => ['post', route('vendors.deactivate', $vendor), [], $page, null],
        ];
    }

    /** @return array<int, mixed> */
    private function storedVendors(): array
    {
        return [DB::table('vendors')->orderBy('id')->get()->all(), DB::table('vendor_contacts')->orderBy('id')->get()->all()];
    }

    private function captureLogs(): void
    {
        // Whatever this machine's php.ini says: an exception made from here on keeps its arguments, and
        // a printed stack trace shows up to 1000 characters of each text argument.
        foreach (['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '1000'] as $setting => $value) {
            $old = ini_set($setting, $value);
            $this->assertNotFalse($old, $setting);
            $this->beforeApplicationDestroyed(fn () => ini_set($setting, $old));
        }
        Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
            $line = "{$entry->level} {$entry->message}";
            foreach ($entry->context as $key => $value) {
                $line .= " {$key}=".($value instanceof Throwable ? $value : json_encode($value, JSON_UNESCAPED_SLASHES));
            }
            $this->logged[] = $line;
        });
    }

    /**
     * The input as a browser posts it: with the form's token, and with the method when it is not POST.
     *
     * @param  array<string, string>  $input
     * @return array<string, string>
     */
    private function asPosted(string $method, array $input): array
    {
        return ['_token' => 'example-token'] + ($method === 'post' ? [] : ['_method' => strtoupper($method)]) + $input;
    }

    /**
     * Exactly the given input is kept for the form. Nothing else in the session may hold an address.
     *
     * @param  array<string, string>|null  $input  null when no input may be kept at all
     */
    private function assertSessionKeepsNoAddress(string $name, ?array $input): void
    {
        $this->assertSame($input, session('_old_input'), "{$name}: the input kept for the form");
        $kept = serialize(Arr::except(session()->all(), '_old_input'));
        $this->assertStringNotContainsString(self::ADDRESS_END, $kept, "{$name}: the session");
    }

    /** @param array{0: string, 1: string, 2: array<string, string>, 3: string, 4: array<int, string>|null} $save */
    private function assertAnsweredWithTheSentence(string $name, array $save, int $driverCode): void
    {
        [$method, $url, $input, $page, $around] = $save;
        $before = $this->storedVendors();
        $this->logged = [];

        // The Referer is another page on purpose: the answer must still land on the form or button's page.
        $posted = $this->asPosted($method, $input);
        $response = $this->from(route('dashboard'))->post($url, $posted);
        $this->assertSame([302, $page], [$response->status(), $response->headers->get('Location')], $name);
        $response->assertSessionMissing('success');
        // A contact's button shows the sentence from an error bag and keeps no input.
        $this->assertSessionKeepsNoAddress($name, $around === null ? $posted : null);
        $sqlstate = [1205 => 'HY000', 1213 => '40001'][$driverCode];
        $this->assertSame(["warning [Vendors] Vendor save stopped by a lock sqlstate=\"{$sqlstate}\" driver_code={$driverCode}"], $this->logged, $name);

        $shown = $this->get($page)->assertOk();
        $this->assertSame(1, substr_count($shown->getContent(), e(self::SENTENCE)), "{$name}: the page must show the sentence once");
        if ($around !== null) {
            $shown->assertSeeInOrder($around);
        }
        foreach ($input as $field => $value) {
            if ($field === 'is_active') {
                // The box itself: its value attribute is the same ticked or not.
                $this->assertSame(1, preg_match('/<input type="checkbox" name="is_active"[^>]*>/', $shown->getContent(), $box), $name);
                $this->assertSame($value === '1', (bool) preg_match('/\schecked\b/', $box[0]), "{$name}: the Active box");

                continue;
            }
            $shown->assertSee(match ($field) {
                'notes' => ">{$value}</textarea>",
                'relationship_owner_id' => "value=\"{$value}\" selected",
                'is_active_was' => "name=\"is_active_was\" value=\"{$value}\"",
                default => "value=\"{$value}\"",
            }, false);
        }

        $this->assertEquals($before, $this->storedVendors(), "{$name}: nothing may be stored");
        $this->assertStringNotContainsString(self::ADDRESS_END, implode("\n", $this->logged), $name);
    }
}
