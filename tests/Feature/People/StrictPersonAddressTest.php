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

    private const SPELLING = 'Enter one plain, complete address, such as name@company.example. Quotes, brackets, spaces and comments are not accepted here, even where mail systems allow them.';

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
        $fields = ['person create, main', 'person create, additional', 'person edit, main', 'person edit, additional',
            'staff create', 'staff edit', 'tool create, main', 'tool create, additional', 'tool update, main', 'tool update, additional', 'contact from email'];
        $cases = [];
        foreach ($fields as $field) {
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
        $person = $this->person(['email' => 'alex@client.example']);
        $staff = User::factory()->create();
        $before = $this->stored();
        $fields = $where === 'main' ? ['email' => $address] : ['email' => 'alex@client.example', 'additional_emails' => [['email' => $address]]];
        $key = $where === 'main' ? 'email' : 'additional_emails.0.email';

        if (str_starts_with($surface, 'tool')) {
            $answer = $surface === 'tool create'
                ? $this->tool('create_contact', ['client_id' => $this->client->id, ...$fields])
                : $this->tool('update_contact', ['contact_id' => $person->id, ...$fields]);
            $this->assertStringContainsString($sentence, $answer);
        } else {
            $this->actingAs($this->admin);
            $response = match ($surface) {
                'person create' => $this->post(route('people.store'), ['client_id' => $this->client->id, ...$fields]),
                'person edit' => $this->patch(route('people.update', $person), ['client_id' => $this->client->id, ...$fields]),
                'staff create' => $this->post(route('settings.staff.store'), ['name' => 'Riley Example', ...$fields]),
                'staff edit' => $this->patch(route('settings.staff.update', $staff), ['name' => 'Riley Example', 'role' => UserRole::Tech->value, ...$fields]),
                'contact from email' => $this->post(route('emails.create-contact', $this->email($address)), ['client_id' => $this->client->id, 'first_name' => 'Jordan', 'last_name' => 'Example', ...$fields]),
            };
            $response->assertSessionHasErrors([$key => $sentence]);
        }
        $this->assertSame($before, $this->stored(), 'a refused save must store nothing');
    }

    public function test_plain_addresses_are_accepted_on_every_form(): void
    {
        $this->actingAs($this->admin);
        $this->post(route('people.store'), ['client_id' => $this->client->id, 'email' => "o'brien+x@Client.example", 'additional_emails' => [['email' => 'Second@client.example']]])->assertSessionHasNoErrors();
        $this->post(route('settings.staff.store'), ['name' => 'Riley Example', 'email' => 'riley@staff.example'])->assertSessionHasNoErrors();

        $person = Person::where('email', "o'brien+x@Client.example")->sole();
        $this->assertSame(['second@client.example'], $person->additionalEmailAddresses()->pluck('email')->all());
        $this->assertTrue(User::where('email', 'riley@staff.example')->exists());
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
            $html = $this->withSession(['errors' => (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag(['email' => [StrictEmailAddress::SPELLING_REFUSAL]]))])
                ->get($url)->assertOk()->getContent();
            $this->assertStringContainsString(self::SPELLING, $html, $url);
            $this->assertStringNotContainsString('type="email"', $html, $url);
            $this->assertSame($fields, substr_count($html, 'type="text" inputmode="email"'), $url);
        }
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
