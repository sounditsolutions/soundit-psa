<?php

namespace Tests\Feature\People;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Email;
use App\Models\Person;
use App\Models\PersonEmail;
use App\Models\Setting;
use App\Models\User;
use App\Rules\StrictEmailAddress;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The strict address rule on the person form, the staff user form, the agent contact tools
 * and the form that makes a contact from an email, and what happens to an address that was
 * stored in another spelling before the rule.
 */
class StrictPersonAddressTest extends TestCase
{
    use RefreshDatabase;

    private const ODD = '"jordan"@vendor.example';

    private const CHARACTERS = 'An address here can use only unaccented English letters, digits and ordinary keyboard symbols, and no domain part can start with xn--. Check for an accent, a curly quote or a hidden character picked up when copying, and correct it if it is a copying mistake. If the real address is written that way, do not change it to fit: it cannot be saved here.';

    private const SPELLING = 'Enter one plain, complete address, such as name@company.example. Quotes, brackets, spaces and comments are not accepted here, even where mail systems allow them. An address is also refused when it is too long: at most 64 characters before the @, 63 in each domain part and 254 in all.';

    /** Every form and tool field that takes an address of a person or a staff user. */
    private const FIELDS = ['person create, main', 'person create, additional', 'person edit, main', 'person edit, additional',
        'staff create', 'staff edit', 'tool create, main', 'tool create, additional', 'tool update, main', 'tool update, additional', 'contact from email'];

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Http::preventStrayRequests();
        Bus::fake();
        $this->admin = User::factory()->admin()->create();
        $this->client = Client::factory()->create();
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> field, address, sentence */
    public static function refused(): array
    {
        $rules = [
            'ascii' => ['jordan@bücher.example', self::CHARACTERS],
            'xn--' => ['jordan@xn--bcher-kva.example', self::CHARACTERS],
            'strict' => [self::ODD, self::SPELLING],
        ];
        $cases = [];
        foreach (self::FIELDS as $field) {
            foreach ($rules as $rule => [$address, $sentence]) {
                $cases["{$field}: {$rule}"] = [$field, $address, $sentence];
            }
        }

        return $cases;
    }

    #[DataProvider('refused')]
    public function test_a_new_or_changed_address_in_another_spelling_is_refused(string $field, string $address, string $sentence): void
    {
        [$surface, $where] = array_pad(explode(', ', $field), 2, 'main');
        $before = null;

        $answer = $this->send($surface, $where, $address, $before);
        is_string($answer)
            ? $this->assertStringContainsString($sentence, $answer)
            : $answer->assertSessionHasErrors([$where === 'main' ? 'email' : 'additional_emails.0.email' => $sentence]);
        $this->assertSame($before, $this->stored(), 'a refused save must store nothing');
    }

    /** @return array<string, array{0: string}> */
    public static function fields(): array
    {
        return array_column(array_map(fn (string $field): array => [$field, [$field]], self::FIELDS), 1, 0);
    }

    #[DataProvider('fields')]
    public function test_a_plain_address_is_accepted_on_every_form(string $field): void
    {
        [$surface, $where] = array_pad(explode(', ', $field), 2, 'main');
        $address = "o'brien+x@client.example";

        $answer = $this->send($surface, $where, $address);
        is_string($answer) ? $this->assertStringContainsString($surface === 'tool create' ? 'Contact created' : 'Contact updated', $answer) : $answer->assertSessionHasNoErrors();

        $table = str_starts_with($surface, 'staff') ? 'users' : ($where === 'main' ? 'people' : 'person_emails');
        $this->assertSame(1, DB::table($table)->where('email', $address)->count());
    }

    /** @return array<string, array{0: string}> */
    public static function unusual(): array
    {
        return ['too long before the @' => [str_repeat('a', 65).'@company.example'], 'too long in one domain part' => ['a@'.str_repeat('b', 64).'.example'],
            'too long in all' => [str_repeat('a', 11).'@'.str_repeat(str_repeat('b', 59).'.', 4).'exa'], 'an @xn-- inside quotes' => ['"a@xn--b"@company.example']];
    }

    #[DataProvider('unusual')]
    public function test_the_spelling_sentence_is_given_when_the_length_or_the_quotes_are_the_cause(string $address): void
    {
        $this->send('person edit', 'main', $address)->assertSessionHasErrors(['email' => self::SPELLING]);
    }

    /** @return array<string, array{0: string}> */
    public static function storedOdd(): array
    {
        return ['quoted' => [self::ODD], 'accented' => ['jordan@bücher.example'], 'coded' => ['jordan@xn--bcher-kva.example'],
            'not an address' => ['jordan'], 'space around it' => [' jordan@vendor.example '], 'hidden space after it' => ["jordan@vendor.example\u{A0}"], 'capitals' => ['"Jordan"@Vendor.example']];
    }

    #[DataProvider('storedOdd')]
    public function test_a_person_with_a_stored_odd_main_address_can_be_edited_and_keeps_it(string $address): void
    {
        $person = $this->person(['email' => $address]);
        $this->actingAs($this->admin)->patch(route('people.update', $person), ['client_id' => $this->client->id, 'email' => $address, 'job_title' => 'Changed'])
            ->assertSessionHasNoErrors();
        $this->assertSame([$address, 'Changed'], [$person->fresh()->email, $person->fresh()->job_title]);

        $this->assertStringContainsString('Contact updated', $this->tool('update_contact', ['contact_id' => $person->id, 'email' => $address, 'job_title' => 'Again']));
        $this->assertSame([$address, 'Again'], [$person->fresh()->email, $person->fresh()->job_title]);
    }

    #[DataProvider('storedOdd')]
    public function test_a_person_with_a_stored_odd_additional_address_can_be_edited_and_keeps_it(string $address): void
    {
        $person = $this->person(['email' => 'alex@client.example']);
        // As PersonEmail stores it: lower-cased, plain outer spaces removed.
        $id = DB::table('person_emails')->insertGetId(['person_id' => $person->id, 'email' => mb_strtolower(trim($address)), 'is_primary' => false, 'source' => 'manual']);
        $stored = DB::table('person_emails')->where('id', $id)->value('email');

        $this->actingAs($this->admin)->patch(route('people.update', $person), ['client_id' => $this->client->id, 'email' => 'alex@client.example',
            'job_title' => 'Changed', 'additional_emails' => [['email' => $address, 'label' => 'old']]])->assertSessionHasNoErrors();

        $row = PersonEmail::where('person_id', $person->id)->where('is_primary', false)->sole();
        $this->assertSame([$id, $stored, 'old'], [$row->id, $row->email, $row->label]);
        $this->assertSame('Changed', $person->fresh()->job_title);
    }

    #[DataProvider('storedOdd')]
    public function test_a_staff_user_with_a_stored_odd_address_can_be_edited_and_keeps_it(string $address): void
    {
        $user = User::factory()->create(['email' => $address]);
        $this->actingAs($this->admin)->patch(route('settings.staff.update', $user), ['name' => 'Changed Example', 'email' => $address, 'role' => UserRole::Tech->value])
            ->assertSessionHasNoErrors();
        $this->assertSame([$address, 'Changed Example'], [$user->fresh()->email, $user->fresh()->name]);
    }

    public function test_a_change_of_capitals_in_a_main_address_is_saved(): void
    {
        $person = $this->person(['email' => 'Alex@Client.example']);
        $this->actingAs($this->admin)->patch(route('people.update', $person), ['client_id' => $this->client->id, 'email' => 'alex@client.example'])->assertSessionHasNoErrors();
        $this->assertSame('alex@client.example', $person->fresh()->email);
    }

    public function test_an_odd_address_stored_elsewhere_does_not_excuse_the_same_one_here(): void
    {
        $this->person(['email' => self::ODD]);
        $person = $this->person(['email' => 'alex@client.example']);
        $this->actingAs($this->admin)->patch(route('people.update', $person), ['client_id' => $this->client->id, 'email' => self::ODD])
            ->assertSessionHasErrors(['email' => self::SPELLING]);
    }

    public function test_a_persons_own_odd_address_cannot_be_moved_between_the_main_and_an_additional_field(): void
    {
        $person = $this->person(['email' => 'alex@client.example']);
        DB::table('person_emails')->insert(['person_id' => $person->id, 'email' => self::ODD, 'is_primary' => false, 'source' => 'manual']);
        $this->actingAs($this->admin)->patch(route('people.update', $person), ['client_id' => $this->client->id, 'email' => self::ODD])
            ->assertSessionHasErrors(['email' => self::SPELLING]);

        $person = $this->person(['email' => self::ODD]);
        $this->patch(route('people.update', $person), ['client_id' => $this->client->id, 'email' => 'alex@client.example', 'additional_emails' => [['email' => self::ODD]]])
            ->assertSessionHasErrors(['additional_emails.0.email' => self::SPELLING]);
    }

    public function test_an_email_from_an_odd_address_still_links_to_the_contact_that_has_it(): void
    {
        $person = $this->person(['email' => self::ODD]);
        $email = $this->email(self::ODD);
        $this->actingAs($this->admin)->post(route('emails.create-contact', $email), ['client_id' => $this->client->id, 'first_name' => 'J', 'last_name' => 'E', 'email' => self::ODD])
            ->assertSessionHasNoErrors();
        $this->assertSame($person->id, $email->fresh()->person_id);
    }

    public function test_the_forms_show_the_refusal_and_do_not_let_the_browser_change_or_block_an_address(): void
    {
        $person = $this->person(['email' => self::ODD]);
        PersonEmail::create(['person_id' => $person->id, 'email' => 'second@client.example', 'is_primary' => false]);
        $this->actingAs($this->admin);
        $pages = [route('people.edit', $person) => 3, route('settings.staff.edit', $this->admin) => 1, route('emails.show', $this->email('new@client.example')) => 1];
        foreach ($pages as $url => $fields) {
            $html = $this->withSession(['errors' => (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag(['email' => [StrictEmailAddress::SPELLING_REFUSAL], 'additional_emails.0.email' => [StrictEmailAddress::CHARACTERS_REFUSAL]]))])
                ->get($url)->assertOk()->getContent();
            $this->assertStringContainsString(self::SPELLING, $html, $url);
            $this->assertSame($fields === 3, str_contains($html, self::CHARACTERS), $url.': the sentence for an additional address');
            $this->assertStringNotContainsString('type="email"', $html, $url);
            $this->assertSame($fields, substr_count($html, 'type="text" inputmode="email"'), $url);
        }
    }

    public function test_an_odd_address_in_other_capitals_is_a_changed_address(): void
    {
        $sent = '"JORDAN"@Vendor.example';
        $person = $this->person(['email' => '"jordan"@vendor.example']);
        $user = User::factory()->create(['email' => '"jordan"@vendor.example']);

        $this->actingAs($this->admin)->patch(route('people.update', $person), ['client_id' => $this->client->id, 'email' => $sent])
            ->assertSessionHasErrors(['email' => self::SPELLING]);
        $this->patch(route('settings.staff.update', $user), ['name' => 'Riley Example', 'email' => $sent, 'role' => UserRole::Tech->value])
            ->assertSessionHasErrors(['email' => self::SPELLING]);
        $this->assertStringContainsString(self::SPELLING, $this->tool('update_contact', ['contact_id' => $person->id, 'email' => $sent]));

        $this->assertSame('"jordan"@vendor.example', $person->fresh()->email);
        $this->assertSame('"jordan"@vendor.example', $user->fresh()->email);
    }

    #[DataProvider('storedOdd')]
    public function test_the_update_tool_keeps_a_stored_odd_additional_address(string $address): void
    {
        $person = $this->person(['email' => 'alex@client.example']);
        // As PersonEmail stores it: lower-cased, plain outer spaces removed.
        DB::table('person_emails')->insert(['person_id' => $person->id, 'email' => mb_strtolower(trim($address)), 'is_primary' => false, 'source' => 'manual']);
        $stored = $this->stored()[1];

        $this->assertStringContainsString('Contact updated', $this->tool('update_contact', ['contact_id' => $person->id, 'job_title' => 'Changed',
            'additional_emails' => [['email' => $address]]]));

        $this->assertSame($stored, $this->stored()[1]);
        $this->assertSame('Changed', $person->fresh()->job_title);
    }

    public function test_a_refused_address_opens_the_closed_contact_form_of_an_email(): void
    {
        $email = $this->email('new@client.example');
        $email->forceFill(['client_id' => $this->client->id])->save();
        $this->actingAs($this->admin);

        $this->assertMatchesRegularExpression('/<div class="collapse mt-2\s*" id="addContactForm">/', $this->get(route('emails.show', $email))->assertOk()->getContent());

        $html = $this->from(route('emails.show', $email))->followingRedirects()
            ->post(route('emails.create-contact', $email), ['client_id' => $this->client->id, 'first_name' => 'Jordan', 'last_name' => 'Example', 'email' => self::ODD])
            ->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<div class="collapse mt-2\s+show\s*" id="addContactForm">/', $html);
        $this->assertStringContainsString(self::SPELLING, $html);
    }

    /**
     * Sends $address through one form or tool. $before is set to what was stored just before.
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>|string the tool's text for a tool
     */
    private function send(string $surface, string $where, string $address, ?array &$before = null): TestResponse|string
    {
        $person = $this->person(['email' => 'alex@client.example']);
        $staff = User::factory()->create();
        $before = $this->stored();
        $fields = $where === 'main' ? ['email' => $address] : ['email' => 'alex@client.example', 'additional_emails' => [['email' => $address]]];
        if ($surface === 'tool create') {
            return $this->tool('create_contact', ['client_id' => $this->client->id, 'first_name' => 'Jordan', ...$fields]);
        }
        if ($surface === 'tool update') {
            return $this->tool('update_contact', ['contact_id' => $person->id, ...$fields]);
        }
        $this->actingAs($this->admin);

        return match ($surface) {
            'person create' => $this->post(route('people.store'), ['client_id' => $this->client->id, ...$fields]),
            'person edit' => $this->patch(route('people.update', $person), ['client_id' => $this->client->id, ...$fields]),
            'staff create' => $this->post(route('settings.staff.store'), ['name' => 'Riley Example', ...$fields]),
            'staff edit' => $this->patch(route('settings.staff.update', $staff), ['name' => 'Riley Example', 'role' => UserRole::Tech->value, ...$fields]),
            'contact from email' => $this->post(route('emails.create-contact', $this->email($address)), ['client_id' => $this->client->id, 'first_name' => 'Jordan', 'last_name' => 'Example', ...$fields]),
        };
    }

    private function person(array $data): Person
    {
        return Person::create($data + ['client_id' => $this->client->id, 'first_name' => 'Alex', 'last_name' => 'Example', 'is_active' => true]);
    }

    private function email(string $from): Email
    {
        return Email::create(['graph_id' => uniqid('g'), 'direction' => 'inbound', 'from_address' => $from, 'from_name' => 'Jordan Example', 'subject' => 'Example', 'received_at' => now()]);
    }

    /** @return array<int, array<int, string|null>> */
    private function stored(): array
    {
        return array_map(fn (string $table): array => DB::table($table)->orderBy('id')->pluck('email')->all(), ['people', 'person_emails', 'users']);
    }

    private function tool(string $name, array $arguments): string
    {
        Setting::setValue('triage_system_user_id', (string) $this->admin->id);
        $token = McpConfig::rotateStaffToken(allowedTools: [$name], label: 'example-agent');

        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments]])->assertOk()->json('result.content.0.text');
    }
}
