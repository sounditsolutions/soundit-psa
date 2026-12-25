<?php

namespace Tests\Feature\Vendors;

use App\Models\Client;
use App\Models\Person;
use App\Models\PersonEmail;
use App\Models\Ticket;
use App\Models\TicketNote;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorContact;
use App\Services\TicketService;
use App\Services\Vendors\VendorService;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VendorServiceTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON_REFUSAL = "This address belongs to a person in People. A vendor address must be the vendor's own. If it really is the vendor's, remove it from that person first.";

    private const ADDRESS_CHARACTERS_REFUSAL = "A vendor address can use only unaccented English letters, digits and ordinary keyboard symbols, and no domain part can start with xn--. Check for an accent, a curly quote or a hidden character picked up when copying, and correct it if it is a copying mistake. If the vendor's real address is written that way, do not change it to fit. Say so on the ticket, and an administrator will email the vendor directly.";

    private function service(): VendorService
    {
        return app(VendorService::class);
    }

    private function vendor(array $data = []): Vendor
    {
        return $this->service()->createVendor($data + ['name' => 'Example Backup Co.']);
    }

    private function contact(Vendor $vendor, array $data = []): VendorContact
    {
        return $this->service()->createContact($vendor, $data + ['name' => 'Jordan Example', 'email' => 'jordan@vendor.example']);
    }

    private function person(array $data = []): Person
    {
        return Person::create($data + [
            'client_id' => Client::factory()->create()->id, 'first_name' => 'Alex', 'last_name' => 'Example',
            'email' => 'alex@example.test', 'is_active' => true,
        ]);
    }

    private function assertRefused(string $field, string $needle, Closure $save): void
    {
        try {
            $save();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
            in_array($needle, [self::PERSON_REFUSAL, self::ADDRESS_CHARACTERS_REFUSAL], true)
                ? $this->assertSame($needle, $e->errors()[$field][0])
                : $this->assertStringContainsString($needle, $e->errors()[$field][0]);

            return;
        }
        $this->fail('The save was not refused.');
    }

    public function test_addresses_are_stored_trimmed_and_lowercased(): void
    {
        $vendor = $this->vendor(['support_email' => '  Support@Vendor.EXAMPLE ', 'notes' => '  ']);
        $contact = $this->contact($vendor, ['email' => ' Jordan@Vendor.Example ']);

        $this->assertSame('support@vendor.example', $vendor->fresh()->support_email);
        $this->assertNull($vendor->fresh()->notes);
        $this->assertTrue($vendor->fresh()->is_active);
        $this->assertSame('jordan@vendor.example', $contact->fresh()->email);
    }

    /** @return array<string, array{0: string}> */
    public static function addressFields(): array
    {
        return ['vendor support address' => ['support_email'], 'vendor contact address' => ['email']];
    }

    private function saveAddress(string $field, string $address): Vendor|VendorContact
    {
        return $field === 'support_email'
            ? $this->vendor(['support_email' => $address])
            : $this->contact($this->vendor(), ['email' => $address]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> field, address sent, address held, refusal */
    public static function otherSpellings(): array
    {
        $plain = 'jordan@vendor.example';
        $spellings = [
            'quoted' => ['"jordan"@vendor.example', $plain, null],
            'comment after' => ['jordan(x)@vendor.example', $plain, null],
            'comment before' => ['(x)jordan@vendor.example', $plain, null],
            'space' => ['jordan @vendor.example', $plain, null],
            'accented domain, coded one held' => ['jordan@bücher.example', 'jordan@xn--bcher-kva.example', self::ADDRESS_CHARACTERS_REFUSAL],
            'coded domain, accented one held' => ['jordan@xn--bcher-kva.example', 'jordan@bücher.example', self::ADDRESS_CHARACTERS_REFUSAL],
            'one accented character, letter plus mark held' => ["jos\u{E9}@vendor.example", "jose\u{301}@vendor.example", self::ADDRESS_CHARACTERS_REFUSAL],
            'letter plus mark, one accented character held' => ["jose\u{301}@vendor.example", "jos\u{E9}@vendor.example", self::ADDRESS_CHARACTERS_REFUSAL],
            'full-width letters' => ["jordan@\u{FF56}\u{FF45}\u{FF4E}\u{FF44}\u{FF4F}\u{FF52}.example", $plain, self::ADDRESS_CHARACTERS_REFUSAL],
        ];
        $cases = [];
        foreach ($spellings as $name => [$address, $held, $refusal]) {
            foreach (['support_email' => 'support email', 'email' => 'email'] as $field => $label) {
                $cases["{$field}: {$name}"] = [$field, $address, $held, $refusal ?? "The {$label} field must be a valid email address."];
            }
        }

        return $cases;
    }

    #[DataProvider('otherSpellings')]
    public function test_another_spelling_of_a_held_address_is_refused(string $field, string $address, string $held, string $refusal): void
    {
        // The vendor and the contact are inserted straight into their tables, because the
        // service refuses to create most of these held spellings.
        $holders = [
            'person' => fn () => $this->person(['email' => $held]),
            'additional address of a person' => fn () => PersonEmail::create(['person_id' => $this->person()->id, 'email' => $held, 'is_primary' => false]),
            'staff user' => fn () => User::factory()->create(['email' => $held]),
            'another vendor' => fn () => DB::table('vendors')->insert(['name' => 'Example Voice Ltd.', 'support_email' => $held]),
            'contact of another vendor' => fn () => DB::table('vendor_contacts')->insert(['vendor_id' => $this->vendor()->id, 'name' => 'Riley Example', 'email' => $held]),
        ];
        $results = [];
        foreach ($holders as $holder => $create) {
            DB::beginTransaction();
            $create();
            try {
                $this->saveAddress($field, $address);
                $results[$holder] = 'saved';
            } catch (ValidationException $e) {
                $results[$holder] = $e->errors();
            }
            DB::rollBack();
        }

        // Asserted after the last rollback, so a failure leaves no transaction open for the next test.
        $this->assertSame(array_fill_keys(array_keys($holders), [$field => [$refusal]]), $results);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function nonAsciiOrCodedAddresses(): array
    {
        $cases = [];
        foreach ([
            'coded domain in capitals' => 'jordan@XN--BCHER-KVA.example',
            'coded label after one other' => 'jordan@help.xn--bcher-kva.example',
            'coded label after two others' => 'jordan@a.help.xn--bcher-kva.example',
            'accented local part' => 'josé@vendor.example',
            'accented domain' => 'jordan@bücher.example',
            'curly apostrophe' => "o\u{2019}example@vendor.example",
            'full-width @' => "jordan\u{FF20}vendor.example",
            'zero-width space in the domain' => "jordan@ven\u{200B}dor.example",
            // mb_strtolower() turns the Kelvin sign into a plain k.
            'Kelvin sign in the local part' => "\u{212A}im@vendor.example",
            'Kelvin sign in the domain' => "jordan@boo\u{212A}s.example",
        ] as $name => $address) {
            foreach (['support_email', 'email'] as $field) {
                $cases["{$field}: {$name}"] = [$field, $address];
            }
        }

        return $cases;
    }

    #[DataProvider('nonAsciiOrCodedAddresses')]
    public function test_a_non_ascii_or_coded_address_is_refused_on_create_and_update(string $field, string $address): void
    {
        $this->assertRefused($field, self::ADDRESS_CHARACTERS_REFUSAL, fn () => $this->saveAddress($field, " {$address} "));

        $record = $this->saveAddress($field, 'jordan@vendor.example');
        $this->assertRefused($field, self::ADDRESS_CHARACTERS_REFUSAL, fn () => $record instanceof Vendor
            ? $this->service()->updateVendor($record, [$field => $address])
            : $this->service()->updateContact($record, [$field => $address]));
        $this->assertSame('jordan@vendor.example', $record->fresh()->{$field});
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function controlCharacters(): array
    {
        $cases = [];
        foreach (['tab' => "\t", 'line break' => "\n", 'NUL' => "\0"] as $name => $character) {
            foreach (['support_email', 'email'] as $field) {
                $cases["{$field}: {$name}"] = [$field, "jor{$character}dan@vendor.example"];
            }
        }

        return $cases;
    }

    #[DataProvider('controlCharacters')]
    public function test_a_control_character_inside_an_address_is_refused_on_create_and_update(string $field, string $address): void
    {
        $refusal = str_contains($address, "\0") ? self::ADDRESS_CHARACTERS_REFUSAL : 'must be a valid email address';
        $this->assertRefused($field, $refusal, fn () => $this->saveAddress($field, $address));

        $record = $this->saveAddress($field, 'jordan@vendor.example');
        $this->assertRefused($field, $refusal, fn () => $record instanceof Vendor
            ? $this->service()->updateVendor($record, [$field => $address])
            : $this->service()->updateContact($record, [$field => $address]));
        $this->assertSame(['jordan@vendor.example'], DB::table($record->getTable())->whereNotNull($field)->pluck($field)->all());
    }

    #[DataProvider('addressFields')]
    public function test_xn_dashes_that_do_not_start_a_domain_label_are_accepted(string $field): void
    {
        foreach (['xn--jordan@vendor.example', 'jordan.xn--a@vendor.example', 'jordan@my-xn--vendor.example', 'jordan@helpxn--a.vendor.example'] as $address) {
            $this->assertSame($address, $this->saveAddress($field, $address)->fresh()->{$field});
        }
    }

    #[DataProvider('addressFields')]
    public function test_an_address_that_is_not_text_is_refused(string $field): void
    {
        $this->assertRefused($field, 'must be a string', fn () => $field === 'support_email'
            ? $this->vendor(['support_email' => ['jordan@vendor.example']])
            : $this->contact($this->vendor(), ['email' => ['jordan@vendor.example']]));
    }

    #[DataProvider('addressFields')]
    public function test_the_longest_address_accepted_is_254_characters(string $field): void
    {
        $longest = str_repeat('a', 64).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 59).'.example';
        $this->assertSame(254, strlen($longest));

        $this->assertSame($longest, $this->saveAddress($field, $longest)->fresh()->{$field});
        $this->assertRefused($field, 'must be a valid email address', fn () => $this->saveAddress($field, str_replace('.example', 'd.example', $longest)));
    }

    #[DataProvider('addressFields')]
    public function test_a_malformed_address_is_refused(string $field): void
    {
        $this->assertRefused($field, 'must be a valid email address', fn () => $this->saveAddress($field, 'not-an-address'));
    }

    #[DataProvider('addressFields')]
    public function test_a_keyboard_symbol_the_email_rule_refuses_keeps_that_rules_message(string $field): void
    {
        $label = $field === 'support_email' ? 'support email' : 'email';
        foreach (['jordan,riley@vendor.example', 'jordan@ven_dor.example'] as $address) {
            try {
                $this->saveAddress($field, $address);
                $this->fail("{$address} was not refused.");
            } catch (ValidationException $e) {
                $this->assertSame([$field => ["The {$label} field must be a valid email address."]], $e->errors());
            }
        }
    }

    #[DataProvider('addressFields')]
    public function test_ordinary_addresses_are_accepted_and_an_accented_one_is_not(string $field): void
    {
        foreach (['support2@vendor1.example', 'support+example@vendor.example', "o'example@vendor.example", 'first.last@help.vendor.example'] as $address) {
            $this->assertSame($address, $this->saveAddress($field, $address)->fresh()->{$field});
        }
        $this->assertRefused($field, self::ADDRESS_CHARACTERS_REFUSAL, fn () => $this->saveAddress($field, 'josé@vendor.example'));
    }

    #[DataProvider('addressFields')]
    public function test_an_address_held_by_an_inactive_vendor_or_contact_is_refused(string $field): void
    {
        $this->vendor(['support_email' => 'support@vendor.example', 'is_active' => false]);
        $this->contact($this->vendor(), ['is_active' => false]);

        $this->assertRefused($field, 'support email of another vendor', fn () => $this->saveAddress($field, 'support@vendor.example'));
        $this->assertRefused($field, 'contact of another vendor', fn () => $this->saveAddress($field, 'jordan@vendor.example'));
    }

    #[DataProvider('addressFields')]
    public function test_an_active_persons_primary_address_is_refused(string $field): void
    {
        $this->person(['email' => 'Alex@Example.test']);
        $this->assertRefused($field, self::PERSON_REFUSAL, fn () => $this->saveAddress($field, 'ALEX@example.test'));
    }

    #[DataProvider('addressFields')]
    public function test_an_active_persons_additional_address_is_refused(string $field): void
    {
        PersonEmail::create(['person_id' => $this->person()->id, 'email' => 'second@example.test', 'is_primary' => false]);
        $this->assertRefused($field, self::PERSON_REFUSAL, fn () => $this->saveAddress($field, 'second@example.test'));
    }

    #[DataProvider('addressFields')]
    public function test_an_inactive_persons_address_is_accepted(string $field): void
    {
        $this->person(['is_active' => false]);
        $this->assertSame('alex@example.test', $this->saveAddress($field, 'alex@example.test')->fresh()->{$field});
    }

    #[DataProvider('addressFields')]
    public function test_an_inactive_or_deleted_persons_additional_address_is_accepted(string $field): void
    {
        $inactive = $this->person(['is_active' => false]);
        PersonEmail::create(['person_id' => $inactive->id, 'email' => 'second@example.test', 'is_primary' => false]);
        $deleted = $this->person(['email' => 'gone@example.test']);
        PersonEmail::create(['person_id' => $deleted->id, 'email' => 'third@example.test', 'is_primary' => false]);
        $deleted->delete();
        $this->assertTrue(Person::withTrashed()->find($deleted->id)->is_active);

        foreach (['second@example.test', 'gone@example.test', 'third@example.test'] as $address) {
            $this->assertSame($address, $this->saveAddress($field, $address)->fresh()->{$field});
        }
    }

    #[DataProvider('addressFields')]
    public function test_a_staff_address_is_refused(string $field): void
    {
        User::factory()->create(['email' => 'Sam@Staff.test']);
        $this->assertRefused($field, 'staff user', fn () => $this->saveAddress($field, 'sam@staff.test'));
    }

    #[DataProvider('addressFields')]
    public function test_an_inactive_staff_users_address_is_refused(string $field): void
    {
        User::factory()->create(['email' => 'sam@staff.test', 'is_active' => false]);
        $this->assertRefused($field, 'staff user', fn () => $this->saveAddress($field, 'sam@staff.test'));
    }

    #[DataProvider('addressFields')]
    public function test_another_vendors_support_address_is_refused(string $field): void
    {
        $this->vendor(['name' => 'Example Voice Ltd.', 'support_email' => 'help@voice.example']);
        $this->assertRefused($field, 'support email of another vendor', fn () => $this->saveAddress($field, 'help@voice.example'));
    }

    #[DataProvider('addressFields')]
    public function test_another_vendors_contact_address_is_refused(string $field): void
    {
        $this->contact($this->vendor(['name' => 'Example Voice Ltd.']), ['email' => 'riley@voice.example']);
        $this->assertRefused($field, 'contact of another vendor', fn () => $this->saveAddress($field, 'riley@voice.example'));
    }

    public function test_a_refusal_never_repeats_the_address_or_names_the_holder(): void
    {
        $this->person();
        try {
            $this->vendor(['support_email' => 'alex@example.test']);
            $this->fail('The save was not refused.');
        } catch (ValidationException $e) {
            $this->assertStringNotContainsString('alex', mb_strtolower($e->getMessage()));
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function otherHolders(): array
    {
        return [
            'staff user' => ['staff', 'staff user'],
            'other vendor' => ['vendor', 'support email of another vendor'],
            'other vendor contact' => ['contact', 'contact of another vendor'],
            'own vendor contact' => ['duplicate', 'already belongs to a vendor contact'],
        ];
    }

    #[DataProvider('otherHolders')]
    public function test_no_other_refusal_repeats_the_address(string $holder, string $expected): void
    {
        $vendor = $this->vendor();
        $other = $this->vendor(['name' => 'Example Voice Ltd.']);
        match ($holder) {
            'staff' => User::factory()->create(['email' => 'taken@example.test']),
            'vendor' => $this->service()->updateVendor($other, ['support_email' => 'taken@example.test']),
            'contact' => $this->contact($other, ['email' => 'taken@example.test']),
            'duplicate' => $this->contact($vendor, ['email' => 'taken@example.test']),
        };

        try {
            $this->contact($vendor, ['email' => 'Taken@Example.test']);
            $this->fail('The save was not refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
            $this->assertStringNotContainsString('taken', mb_strtolower($e->getMessage()));
        }
    }

    public function test_a_contact_saved_by_someone_else_after_the_check_is_refused_as_a_duplicate(): void
    {
        $vendor = $this->vendor();
        VendorContact::creating(function () use ($vendor): void {
            DB::table('vendor_contacts')->insert(['vendor_id' => $vendor->id, 'name' => 'Riley Example', 'email' => 'jordan@vendor.example']);
        });

        $this->assertRefused('email', 'already belongs to a vendor contact', fn () => $this->contact($vendor));
    }

    public function test_a_support_address_may_equal_the_vendors_own_contact(): void
    {
        $vendor = $this->vendor(['support_email' => 'support@vendor.example']);
        $this->contact($vendor, ['email' => 'support@vendor.example']);

        $other = $this->vendor(['name' => 'Example Voice Ltd.']);
        $this->contact($other, ['email' => 'help@voice.example']);
        $this->service()->updateVendor($other, ['support_email' => 'help@voice.example']);

        $this->assertSame('help@voice.example', $other->fresh()->support_email);
    }

    public function test_a_second_contact_with_the_same_address_is_refused(): void
    {
        $vendor = $this->vendor();
        $this->contact($vendor);
        $this->assertRefused('email', 'already belongs to a vendor contact', fn () => $this->contact($vendor, ['name' => 'Riley Example']));
        $this->assertSame(1, VendorContact::count());
    }

    /** @return array<string, array{0: string}> */
    public static function badPortalUrls(): array
    {
        return ['script' => ['javascript:alert(1)'], 'ftp' => ['ftp://portal.vendor.example'], 'no scheme' => ['portal.vendor.example']];
    }

    #[DataProvider('badPortalUrls')]
    public function test_a_portal_url_that_is_not_http_or_https_is_refused(string $url): void
    {
        $this->assertRefused('support_portal_url', 'URL', fn () => $this->vendor(['support_portal_url' => $url]));
    }

    public function test_http_and_https_portal_urls_are_accepted(): void
    {
        foreach (['http://portal.vendor.example', 'https://portal.vendor.example/login'] as $url) {
            $this->assertSame($url, $this->vendor(['support_portal_url' => $url])->fresh()->support_portal_url);
        }
    }

    public function test_an_update_changes_only_the_fields_sent(): void
    {
        $vendor = $this->vendor(['support_email' => 'support@vendor.example', 'account_number' => 'EXAMPLE-0001']);
        $this->service()->updateVendor($vendor, ['account_number' => null, 'is_active' => false]);

        $fresh = $vendor->fresh();
        $this->assertSame('support@vendor.example', $fresh->support_email);
        $this->assertNull($fresh->account_number);
        $this->assertFalse($fresh->is_active);
        $this->assertRefused('name', 'required', fn () => $this->service()->updateVendor($vendor, ['name' => ' ']));
    }

    public function test_changing_an_address_to_one_already_held_is_refused(): void
    {
        $this->person();
        $vendor = $this->vendor(['support_email' => 'support@vendor.example']);
        $contact = $this->contact($vendor);

        $this->assertRefused('support_email', self::PERSON_REFUSAL, fn () => $this->service()->updateVendor($vendor, ['support_email' => 'alex@example.test']));
        $this->assertRefused('email', self::PERSON_REFUSAL, fn () => $this->service()->updateContact($contact, ['email' => 'alex@example.test']));
        $this->assertSame('support@vendor.example', $vendor->fresh()->support_email);
        $this->assertSame('jordan@vendor.example', $contact->fresh()->email);
    }

    public function test_a_later_overlap_does_not_block_an_unrelated_edit(): void
    {
        $vendor = $this->vendor(['support_email' => 'alex@example.test']);
        $this->person();

        $this->service()->updateVendor($vendor, ['what_we_buy' => 'Backup', 'support_email' => 'alex@example.test']);

        $this->assertSame('Backup', $vendor->fresh()->what_we_buy);
    }

    public function test_an_unchanged_held_address_never_blocks_an_edit_or_a_deactivation(): void
    {
        $vendor = $this->vendor(['support_email' => 'alex@example.test']);
        $contact = $this->contact($vendor, ['email' => 'alex@example.test']);
        $this->person();

        $this->assertSame('555-0142', $this->service()->updateContact($contact, ['phone' => '555-0142'])->fresh()->phone);
        $this->assertSame('Renamed', $this->service()->updateVendor($vendor, ['name' => 'Renamed'])->fresh()->name);
        $this->assertFalse($this->service()->updateContact($contact, ['is_active' => false])->fresh()->is_active);
        $this->assertFalse($this->service()->updateVendor($vendor, ['is_active' => false])->fresh()->is_active);
    }

    public function test_an_inactive_contact_does_not_block_reactivating_its_vendor(): void
    {
        $vendor = $this->vendor();
        $contact = $this->contact($vendor, ['email' => 'alex@example.test']);
        $this->service()->updateContact($contact, ['is_active' => false]);
        $this->service()->updateVendor($vendor, ['is_active' => false]);
        $this->person();

        $this->assertTrue($this->service()->updateVendor($vendor, ['is_active' => true])->fresh()->is_active);
        $this->assertFalse($contact->fresh()->is_active);
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function badVendorValues(): array
    {
        return [
            'unknown owner' => ['relationship_owner_id', 999999],
            'true as owner' => ['relationship_owner_id', true],
            'long name' => ['name', str_repeat('a', 256)],
            'long what we buy' => ['what_we_buy', str_repeat('a', 256)],
            'long account number' => ['account_number', str_repeat('a', 101)],
            'long notes' => ['notes', str_repeat('a', 10001)],
            'long support email' => ['support_email', str_repeat('a', 250).'@vendor.example'],
            'long portal url' => ['support_portal_url', 'https://vendor.example/'.str_repeat('a', 500)],
            'signed owner' => ['relationship_owner_id', '+1'],
        ];
    }

    #[DataProvider('badVendorValues')]
    public function test_an_unknown_owner_or_an_over_long_vendor_value_is_refused(string $field, mixed $value): void
    {
        DB::table('users')->where('id', 1)->exists() ?: User::factory()->create(['id' => 1]);
        $this->assertRefused($field, '', fn () => $this->vendor([$field => $value]));
    }

    public function test_an_over_long_contact_value_is_refused(): void
    {
        $vendor = $this->vendor();
        foreach (['name' => 256, 'phone' => 51, 'role' => 101] as $field => $length) {
            $this->assertRefused($field, '', fn () => $this->contact($vendor, [$field => str_repeat('a', $length)]));
        }
        $this->assertRefused('email', '', fn () => $this->contact($vendor, ['email' => str_repeat('a', 250).'@vendor.example']));
    }

    public function test_reactivation_checks_the_addresses_again(): void
    {
        $vendor = $this->vendor(['support_email' => 'alex@example.test']);
        $contact = $this->contact($vendor, ['email' => 'second@example.test']);
        $this->service()->updateContact($contact, ['is_active' => false]);
        $this->service()->updateVendor($vendor, ['is_active' => false]);
        $person = $this->person();

        $this->assertRefused('support_email', self::PERSON_REFUSAL, fn () => $this->service()->updateVendor($vendor, ['is_active' => true]));

        $person->update(['email' => 'second@example.test']);
        $this->assertRefused('email', self::PERSON_REFUSAL, fn () => $this->service()->updateContact($contact->fresh(), ['is_active' => true]));

        $person->update(['is_active' => false]);
        $this->assertTrue($this->service()->updateContact($contact->fresh(), ['is_active' => true])->fresh()->is_active);
        $this->assertTrue($this->service()->updateVendor($vendor->fresh(), ['is_active' => true])->fresh()->is_active);
    }

    public function test_reactivating_a_vendor_checks_its_active_contacts(): void
    {
        $vendor = $this->vendor();
        $contact = $this->contact($vendor, ['email' => 'alex@example.test']);
        $this->service()->updateVendor($vendor, ['is_active' => false]);
        $this->person();

        $this->assertRefused('is_active', "Contact {$contact->id} blocks reactivation", fn () => $this->service()->updateVendor($vendor, ['is_active' => true]));
        $this->assertFalse($vendor->fresh()->is_active);
    }

    public function test_linking_records_who_linked_and_is_idempotent(): void
    {
        $ticket = Ticket::factory()->create();
        $user = User::factory()->create();
        $vendor = $this->vendor();

        $this->assertTrue($this->service()->linkTicket($ticket, $vendor, $user));
        $this->assertFalse($this->service()->linkTicket($ticket, $vendor, label: 'someone else'));

        $this->assertDatabaseCount('ticket_vendor', 1);
        $this->assertDatabaseHas('ticket_vendor', ['ticket_id' => $ticket->id, 'vendor_id' => $vendor->id, 'linked_by_user_id' => $user->id, 'linked_by_label' => null]);
    }

    /** Runs $action once, straight after the first query on ticket_vendor that starts with $verb. */
    private function afterFirstLinkQuery(string $verb, Closure $action): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use ($verb, $action, &$done): void {
            $sql = strtolower($query->sql);
            if (! $done && str_starts_with($sql, $verb) && str_contains($sql, 'ticket_vendor')) {
                $done = true;
                $action();
            }
        });
        $this->beforeApplicationDestroyed(function () use (&$done): void {
            $this->assertTrue($done, 'the simultaneous write never ran');
        });
    }

    public function test_a_link_made_by_someone_else_after_the_check_counts_as_already_linked(): void
    {
        $ticket = Ticket::factory()->create();
        $vendor = $this->vendor();
        $this->afterFirstLinkQuery('select', fn () => DB::table('ticket_vendor')->insert(['ticket_id' => $ticket->id, 'vendor_id' => $vendor->id]));

        $this->assertFalse($this->service()->linkTicket($ticket, $vendor));
    }

    public function test_an_inactive_vendor_cannot_be_linked_but_keeps_its_links(): void
    {
        [$linked, $new] = Ticket::factory()->count(2)->create()->all();
        $vendor = $this->vendor();
        $this->service()->linkTicket($linked, $vendor);
        $this->service()->updateVendor($vendor, ['is_active' => false]);

        $this->assertRefused('vendor_id', 'inactive', fn () => $this->service()->linkTicket($new, $vendor));
        $this->assertSame([$linked->id], $vendor->tickets()->pluck('tickets.id')->all());
    }

    public function test_a_vendor_deactivated_after_the_caller_read_it_is_refused(): void
    {
        $vendor = $this->vendor();
        $readBefore = $vendor->fresh();
        $this->service()->updateVendor($vendor, ['is_active' => false]);

        $this->assertRefused('vendor_id', 'inactive', fn () => $this->service()->linkTicket(Ticket::factory()->create(), $readBefore));
        $this->assertDatabaseCount('ticket_vendor', 0);
    }

    public function test_a_merged_ticket_is_refused_even_when_the_caller_read_it_before_the_merge(): void
    {
        [$primary, $secondary] = Ticket::factory()->count(2)->create(['client_id' => Client::factory()->create()->id])->all();
        $vendor = $this->vendor();
        $readBefore = $secondary->fresh();
        app(TicketService::class)->mergeTickets($primary, $secondary, User::factory()->create()->id);

        $this->assertRefused('ticket_id', "merged into ticket {$primary->id}", fn () => $this->service()->linkTicket($readBefore, $vendor));
        $this->assertDatabaseCount('ticket_vendor', 0);
        $this->assertTrue($this->service()->linkTicket($primary, $vendor));
    }

    public function test_unlinking_a_vendor_that_is_not_linked_is_refused(): void
    {
        $ticket = Ticket::factory()->create();
        $vendor = $this->vendor();
        $this->assertRefused('vendor_id', 'not linked', fn () => $this->service()->unlinkTicket($ticket, $vendor));

        $this->service()->linkTicket($ticket, $vendor);
        $this->service()->unlinkTicket($ticket, $vendor);
        $this->assertDatabaseCount('ticket_vendor', 0);
    }

    public function test_merging_tickets_moves_vendor_links_to_the_surviving_ticket(): void
    {
        $client = Client::factory()->create();
        [$primary, $secondary] = Ticket::factory()->count(2)->create(['client_id' => $client->id])->all();
        [$first, $second, $merger] = User::factory()->count(3)->create()->all();
        [$shared, $moved] = [$this->vendor(), $this->vendor(['name' => 'Example Phone Co.'])];
        $this->service()->linkTicket($primary, $shared, $first);
        $this->service()->linkTicket($secondary, $shared, $second);
        $this->service()->linkTicket($secondary, $moved, $second);
        $this->service()->updateVendor($moved, ['is_active' => false]);

        app(TicketService::class)->mergeTickets($primary, $secondary, $merger->id);

        $this->assertDatabaseCount('ticket_vendor', 2);
        $this->assertDatabaseHas('ticket_vendor', ['ticket_id' => $primary->id, 'vendor_id' => $shared->id, 'linked_by_user_id' => $first->id]);
        $this->assertDatabaseHas('ticket_vendor', ['ticket_id' => $primary->id, 'vendor_id' => $moved->id, 'linked_by_user_id' => $second->id]);
        $this->assertStringContainsString('1 vendor link moved.', $secondary->notes()->latest('id')->value('body'));
    }

    public function test_a_link_added_to_the_merged_ticket_during_the_move_is_not_deleted(): void
    {
        [$primary, $secondary] = Ticket::factory()->count(2)->create()->all();
        [$moved, $late] = [$this->vendor(), $this->vendor(['name' => 'Example Phone Co.'])];
        $this->service()->linkTicket($secondary, $moved);
        $this->afterFirstLinkQuery('update', fn () => DB::table('ticket_vendor')->insert(['ticket_id' => $secondary->id, 'vendor_id' => $late->id]));

        $this->assertSame(1, $this->service()->moveTicketLinks($secondary, $primary));

        $this->assertDatabaseCount('ticket_vendor', 2);
        $this->assertDatabaseHas('ticket_vendor', ['ticket_id' => $primary->id, 'vendor_id' => $moved->id]);
        $this->assertDatabaseHas('ticket_vendor', ['ticket_id' => $secondary->id, 'vendor_id' => $late->id]);
    }

    public function test_a_merge_that_fails_later_leaves_the_vendor_links_where_they_were(): void
    {
        $client = Client::factory()->create();
        [$primary, $secondary] = Ticket::factory()->count(2)->create(['client_id' => $client->id])->all();
        $vendor = $this->vendor();
        $this->service()->linkTicket($secondary, $vendor);
        TicketNote::creating(fn () => throw new \RuntimeException('example note failure'));

        try {
            app(TicketService::class)->mergeTickets($primary, $secondary, User::factory()->create()->id);
            $this->fail('The merge did not fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('example note failure', $e->getMessage());
        }

        $this->assertSame([$secondary->id], DB::table('ticket_vendor')->pluck('ticket_id')->all());
        $this->assertNull($secondary->fresh()->parent_ticket_id);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function lockedSaves(): array
    {
        $cases = [];
        foreach (['vendor', 'contact'] as $record) {
            foreach (['create', 'change', 'reactivate'] as $act) {
                $cases["{$record}, {$act}"] = [$record, $act];
            }
        }

        return $cases;
    }

    /** SQLite has no row locks: this shows the lock is asked for, inside a transaction and before the check. */
    #[DataProvider('lockedSaves')]
    public function test_the_address_lock_is_asked_for_before_the_check(string $record, string $act): void
    {
        $vendor = $this->vendor(['support_email' => 'old@vendor.example']);
        $subject = $record === 'vendor' ? $vendor : $this->contact($vendor);
        if ($act === 'reactivate') {
            $subject->update(['is_active' => false]);
        }
        $field = $record === 'vendor' ? 'support_email' : 'email';
        $data = $act === 'reactivate' ? ['is_active' => true] : [$field => 'new@vendor.example'];

        $outside = DB::transactionLevel();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = [$query->sql, DB::transactionLevel()];
        });
        match (true) {
            $act === 'create' => $record === 'vendor' ? $this->vendor($data) : $this->contact($vendor, $data),
            $record === 'vendor' => $this->service()->updateVendor($subject, $data),
            default => $this->service()->updateContact($subject, $data),
        };

        $this->assertStringStartsWith('insert into "settings"', $queries[0][0]);
        $this->assertStringContainsString('on conflict ("key") do update', $queries[0][0]);
        $this->assertGreaterThan($outside, $queries[0][1], 'the lock must be taken inside the save\'s own transaction');
        $reads = array_filter(array_column($queries, 0), fn (string $sql): bool => str_contains($sql, 'LOWER(email)'));
        $this->assertNotEmpty($reads, 'the address check must have run');
        if ($act !== 'create') {
            $table = $record === 'vendor' ? 'vendors' : 'vendor_contacts';
            $this->assertStringStartsWith('select * from "'.$table.'"', $queries[1][0], 'the record must be read again before the check');
        }
    }

    /** A real database error on the lock's own statement. The other tables still take writes. */
    #[DataProvider('lockedSaves')]
    public function test_a_save_stops_and_stores_nothing_when_the_lock_fails(string $record, string $act): void
    {
        $vendor = $this->vendor(['support_email' => 'old@vendor.example']);
        $subject = $record === 'vendor' ? $vendor : $this->contact($vendor);
        if ($act === 'reactivate') {
            $subject->update(['is_active' => false]);
        }
        $data = $act === 'reactivate' ? ['is_active' => true] : [$record === 'vendor' ? 'support_email' : 'email' => 'new@vendor.example'];
        $stored = fn (): array => [DB::table('vendors')->orderBy('id')->get()->all(), DB::table('vendor_contacts')->orderBy('id')->get()->all()];
        $before = $stored();
        DB::statement("CREATE TRIGGER refuse_the_lock BEFORE INSERT ON settings BEGIN SELECT RAISE(ABORT, 'lock refused'); END");

        $error = 'the save went on without the lock';
        try {
            match (true) {
                $act === 'create' => $record === 'vendor' ? $this->vendor($data) : $this->contact($vendor, $data),
                $record === 'vendor' => $this->service()->updateVendor($subject, $data),
                default => $this->service()->updateContact($subject, $data),
            };
        } catch (QueryException $e) {
            $error = $e->getMessage();
        }

        $this->assertStringContainsString('lock refused', $error);
        $this->assertEquals($before, $stored());
    }

    public function test_a_save_creates_the_lock_row_when_it_is_missing_and_changes_no_other_setting(): void
    {
        DB::table('settings')->insert(['key' => 'example_setting', 'value' => 'kept']);
        $this->assertSame(0, DB::table('settings')->where('key', 'vendor_address_lock')->count());

        $this->vendor();
        $row = DB::table('settings')->where('key', 'vendor_address_lock')->sole();
        $this->vendor();

        $this->assertNull($row->value);
        $this->assertSame($row->id, DB::table('settings')->where('key', 'vendor_address_lock')->sole()->id);
        $this->assertSame('kept', DB::table('settings')->where('key', 'example_setting')->value('value'));
    }

    public function test_a_save_works_from_the_record_as_it_is_now_not_as_the_caller_loaded_it(): void
    {
        $vendor = $this->vendor(['support_email' => 'old@vendor.example']);
        $contact = $this->contact($vendor);
        DB::table('vendors')->update(['is_active' => false, 'support_email' => 'new@vendor.example']);
        DB::table('vendor_contacts')->update(['is_active' => false]);

        $this->service()->updateVendor($vendor, ['name' => 'Renamed Example']);
        $this->service()->updateContact($contact, ['name' => 'Riley Example']);
        $this->assertFalse($vendor->is_active);
        $this->assertSame('new@vendor.example', $vendor->support_email);
        $this->assertFalse($vendor->fresh()->is_active);
        $this->assertFalse($contact->fresh()->is_active);

        // The caller's copy says active, the stored record does not: asking for active is a reactivation, and is checked.
        $this->person(['email' => 'new@vendor.example']);
        $this->person(['email' => 'jordan@vendor.example']);
        $vendor->setRawAttributes(['is_active' => true] + $vendor->getAttributes(), true);
        $contact->setRawAttributes(['is_active' => true] + $contact->getAttributes(), true);
        $this->assertRefused('support_email', self::PERSON_REFUSAL, fn () => $this->service()->updateVendor($vendor, ['is_active' => true]));
        $this->assertRefused('email', self::PERSON_REFUSAL, fn () => $this->service()->updateContact($contact, ['is_active' => true]));
    }
}
