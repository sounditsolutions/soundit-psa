<?php

namespace Tests\Feature\Web;

use App\Enums\CallDirection;
use App\Enums\CallStatus;
use App\Enums\PersonType;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Email;
use App\Models\Person;
use App\Models\PhoneCall;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Stored text (an address, a name, a phone number) is copied or shown as it is
 * stored, whatever characters it holds. Three buttons keep it in a data attribute;
 * the call pop-up and two client searches set it as text; the invoice preview
 * escapes it.
 *
 * Attributes are read through an HTML parser, so those tests see the decoded text.
 */
class StoredTextInClickCodeTest extends TestCase
{
    use RefreshDatabase;

    private const QUOTED = "O'Brien');go();//";

    private function element(string $url, string $xpath): \DOMElement
    {
        $html = $this->actingAs(User::factory()->create())->get($url)->assertOk()->getContent();

        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $found = (new \DOMXPath($dom))->query($xpath);
        $this->assertSame(1, $found->length, $xpath);

        return $found->item(0);
    }

    public function test_copy_sender_address_keeps_the_address_out_of_the_click_code(): void
    {
        $address = '"'.self::QUOTED.'"@client.example';
        $email = Email::create([
            'direction' => 'inbound',
            'from_address' => $address,
            'to_address' => 'support@msp.test',
            'subject' => 'Printer is offline again',
            'body' => 'The printer stopped responding.',
            'received_at' => now(),
        ]);

        $button = $this->element(
            route('emails.show', $email),
            '//button[contains(normalize-space(.), "Copy Sender Address")]',
        );

        $this->assertStringNotContainsString('go()', $button->getAttribute('onclick'));
        $this->assertStringStartsWith(
            'navigator.clipboard.writeText(this.dataset.address).then(',
            $button->getAttribute('onclick'),
        );
        $this->assertSame($address, $button->getAttribute('data-address'));
    }

    public function test_remove_device_user_keeps_the_name_out_of_the_submit_code(): void
    {
        $client = Client::factory()->create();
        $asset = Asset::factory()->create(['client_id' => $client->id]);
        $person = Person::create([
            'client_id' => $client->id,
            'person_type' => PersonType::User,
            'first_name' => 'Sam',
            'last_name' => self::QUOTED,
        ]);
        $asset->users()->attach($person);

        $form = $this->element(
            route('assets.show', $asset),
            '//form[@action="'.route('assets.remove-user', [$asset, $person]).'"]',
        );

        $this->assertSame('return confirm(this.dataset.confirm)', $form->getAttribute('onsubmit'));
        $this->assertSame('Remove Sam '.self::QUOTED.' from this device?', $form->getAttribute('data-confirm'));
    }

    public function test_block_caller_keeps_an_unparsed_number_out_of_the_submit_code(): void
    {
        $call = PhoneCall::create([
            'call_uuid' => 'stored-text-in-click-code',
            'direction' => CallDirection::Inbound,
            'from_number' => self::QUOTED,
            'status' => CallStatus::Completed,
            'started_at' => now(),
        ]);

        $form = $this->element(
            route('calls.show', $call),
            '//form[@action="'.route('calls.block-caller', $call).'"]',
        );

        $this->assertSame('return confirm(this.dataset.confirm)', $form->getAttribute('onsubmit'));
        $this->assertSame(
            'Block '.self::QUOTED.' from calling our number?',
            $form->getAttribute('data-confirm'),
        );
    }

    public function test_the_call_pop_up_sets_its_text_and_link_without_building_html_from_them(): void
    {
        $js = file_get_contents(public_path('js/softphone-parent.js'));

        $this->assertStringContainsString("callToastEl.querySelector('.call-toast-text').textContent = message;", $js);
        $this->assertStringContainsString("callToastEl.querySelector('a').href = popUrl;", $js);
        $this->assertStringContainsString("toast.querySelector('.toast-body').textContent = message;", $js);
        $this->assertDoesNotMatchRegularExpression('/\+\s*(message|popUrl)\b|\b(message|popUrl)\s*\+/', $js);
    }

    #[DataProvider('mappingPages')]
    public function test_the_client_search_on_a_mapping_page_sets_each_name_as_text(string $view): void
    {
        $source = file_get_contents(resource_path("views/settings/{$view}.blade.php"));

        $this->assertStringContainsString('item.textContent = c.name;', $source);
        $this->assertSame(1, substr_count($source, 'c.name'));
    }

    public function test_the_invoice_preview_escapes_the_client_name(): void
    {
        $source = file_get_contents(resource_path('views/profiles/show.blade.php'));

        $this->assertStringContainsString('${esc(data.client)}', $source);
        $this->assertSame(1, substr_count($source, 'data.client'));
    }

    public static function mappingPages(): array
    {
        return [
            'Ninja' => ['ninja-orgs'],
            'Level' => ['level-groups'],
        ];
    }
}
