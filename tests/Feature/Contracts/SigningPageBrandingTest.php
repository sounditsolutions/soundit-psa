<?php

namespace Tests\Feature\Contracts;

use App\Models\AgreementTemplate;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Setting;
use App\Services\Signing\PdfRenderer;
use App\Services\Signing\SigningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SigningPageBrandingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // #7786: an empty stub list, not a catch-all fake(), so a stray request still throws.
        Http::fake([]);
        Http::preventStrayRequests();
        Storage::fake('local');
        config(['signing.enabled' => true]);
        $this->app->instance(PdfRenderer::class, new class extends PdfRenderer
        {
            public function render(string $html): string
            {
                return '%PDF-example '.$html;
            }
        });
    }

    private function page(string $view, string $tokenChar = 'B', ?\Closure $beforeRequest = null): \Illuminate\Testing\TestResponse
    {
        $token = str_repeat($tokenChar, 48);
        if ($view === 'neutral') {
            return $this->get('/sign/'.$token)->assertOk()->assertViewIs('signing.neutral');
        }
        $kind = in_array($view, ['accept', 'accepted'], true) ? 'proposal' : 'agreement';
        $document = $this->draft($kind);
        $document->update(['status' => 'sent', 'token_hash' => hash('sha256', $token), 'token_expires_at' => now()->addDay()]);
        if ($beforeRequest) {
            $beforeRequest();
        }
        $response = in_array($view, ['accepted', 'signed'], true)
            ? $this->post('/sign/'.$token, ['typed_name' => 'Alex Example', 'pdf_sha256' => $document->pdf_sha256])
            : $this->get('/sign/'.$token);

        return $response->assertOk()->assertViewIs('signing.'.$view);
    }

    /** A generated draft document of the given kind, with one example line. */
    private function draft(string $kind): \App\Models\SignableDocument
    {
        $contract = Contract::withoutEvents(fn () => Contract::create([
            'client_id' => Client::factory()->create()->id, 'name' => 'Example agreement',
            'type' => 'breakfix', 'status' => 'active', 'start_date' => '2026-01-01',
        ]));
        $contract->lines()->create([
            'version' => 1, 'source' => 'example', 'description' => 'Example support',
            'quantity_type' => 'fixed', 'fixed_quantity' => '2.00', 'unit_price' => '125.00',
            'is_taxable' => false, 'sort_order' => 0,
        ]);
        $template = AgreementTemplate::create([
            'name' => 'Example '.$kind, 'kind' => $kind, 'contract_type' => 'breakfix',
            'body' => '<p>Example document</p>{{lines_table}}', 'is_active' => true,
            'requires_countersign' => false, 'signing_steps' => 1,
        ]);

        return app(SigningService::class)->generate($contract, $template, ['name' => 'Alex Example', 'email' => 'alex@example.test']);
    }

    public static function pages(): array
    {
        return ['accept' => ['accept'], 'accepted' => ['accepted'], 'neutral' => ['neutral'], 'public' => ['public'], 'signed' => ['signed']];
    }

    #[DataProvider('pages')]
    public function test_each_signing_page_names_the_msp_without_draft_or_sound_it(string $view): void
    {
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $page = $this->page($view);
        $page->assertSee('Northwind MSP')->assertSee('Document signing');
        $this->assertStringNotContainsString('Sound IT', $page->getContent());
        $this->assertStringNotContainsString('DRAFT', $page->getContent());
    }

    #[DataProvider('pages')]
    public function test_signing_page_escapes_the_msp_name(string $view): void
    {
        Setting::setValue('portal_company_name', '<script>alert(1)</script>');
        $html = $this->page($view)->getContent();
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    /** #7784: on every view the name element sits directly after the header and before main. */
    private function assertNameAfterHeader(string $html, string $name): void
    {
        $this->assertSame(1, preg_match_all(
            '~<body>\s*<header>Document signing</header>\s*<div class="sign-pad">'.preg_quote(e($name), '~').'</div>\s*<main>~',
            $html,
        ), 'name element is not the one element between header and main');
    }

    #[DataProvider('pages')]
    public function test_name_element_sits_between_header_and_main_on_every_view(string $view): void
    {
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $this->assertNameAfterHeader($this->page($view)->getContent(), 'Northwind MSP');
    }

    /** #7788 and #7783: a blank, ASCII-whitespace or Unicode-whitespace name shows the app name on every page. */
    #[DataProvider('pages')]
    public function test_blank_or_whitespace_company_name_shows_the_app_name_on_every_view(string $view): void
    {
        config(['app.name' => 'Example PSA']);
        foreach (['C' => ['blank', ''], 'D' => ['spaces', "  \t "], 'E' => ['no-break spaces', "\u{00A0}\u{00A0}"], 'F' => ['ideographic and em spaces', "\u{3000}\u{2003}\u{202F}"]] as $tokenChar => [$case, $stored]) {
            Setting::setValue('portal_company_name', $stored);
            $html = $this->page($view, $tokenChar)->getContent();
            $this->assertNameAfterHeader($html, 'Example PSA');
            $this->assertStringNotContainsString('<div class="sign-pad"></div>', $html, $case);
        }
    }

    public function test_unicode_padded_sender_name_is_trimmed(): void
    {
        Setting::setValue('portal_company_name', "\u{00A0}\u{2003}Northwind MSP\u{3000}\u{00A0}");
        $this->assertSame('Northwind MSP', SigningService::senderName());
        Setting::setValue('portal_company_name', "\u{00A0}");
        config(['app.name' => 'Example PSA']);
        $this->assertSame('Example PSA', SigningService::senderName());
    }

    /**
     * Make every read of the Branding name fail, as a lost database connection would.
     * $error picks the throwable: an \Error as well as an \Exception must be caught.
     */
    private function failNameReads(string $error = \RuntimeException::class): void
    {
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($error): void {
            if (str_contains($query, 'settings') && in_array('portal_company_name', $bindings, true)) {
                throw new $error('example settings read failure');
            }
        });
    }

    /** #7787: the public and accept pages render, with the app name, when the name read fails. */
    #[DataProvider('reviewPages')]
    public function test_review_page_fails_safe_when_the_name_read_fails(string $view): void
    {
        config(['app.name' => 'Example PSA']);
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $html = $this->page($view, 'B', fn () => $this->failNameReads())->getContent();
        $this->assertNameAfterHeader($html, 'Example PSA');
        $this->assertStringNotContainsString('Northwind MSP', $html);
        $this->assertStringNotContainsString('Link unavailable', $html);
    }

    public static function reviewPages(): array
    {
        return ['accept' => ['accept'], 'public' => ['public']];
    }

    /** #7787: pageSenderName() catches an \Error from the name read too, not only an \Exception. */
    public function test_neutral_page_fails_safe_when_the_name_read_throws_an_error(): void
    {
        config(['app.name' => 'Example PSA']);
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $this->failNameReads(\Error::class);
        $html = $this->get('/sign/'.str_repeat('Z', 48))->assertOk()->assertViewIs('signing.neutral')
            ->assertSee('Link unavailable')->getContent();
        $this->assertNameAfterHeader($html, 'Example PSA');
    }

    /** #7787: mail send() keeps refusing on a failed name read: no mail, the document left as it was. */
    #[DataProvider('kinds')]
    public function test_send_refuses_when_the_name_read_fails(string $kind): void
    {
        config(['app.name' => 'Example PSA']);
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $document = $this->draft($kind);
        $before = $document->fresh()->getAttributes();
        $activities = \App\Models\ContractActivity::count();
        $this->mock(\App\Services\EmailService::class)->shouldReceive('sendNew')->never();
        $this->failNameReads();
        try {
            app(SigningService::class)->send($document);
            $this->fail('send() must refuse when the name read fails');
        } catch (\RuntimeException $error) {
            $this->assertSame('signing_mail_failed', $error->getMessage());
        }
        $this->assertSame($before, $document->fresh()->getAttributes(), 'the document is left as it was');
        $this->assertSame('draft', $document->fresh()->status);
        $this->assertNull($document->fresh()->token_hash);
        $this->assertSame($activities, \App\Models\ContractActivity::count(), 'no sent activity is written');
    }

    public static function kinds(): array
    {
        return ['agreement' => ['agreement'], 'proposal' => ['proposal']];
    }

    /** #7783: line breaks and Unicode spaces around a stored name are trimmed; a name of only those falls back. */
    public function test_line_break_and_unicode_space_padding_is_trimmed(): void
    {
        config(['app.name' => 'Example PSA']);
        Setting::setValue('portal_company_name', "\r\n\u{00A0}\u{2003}Northwind MSP\u{2003}\u{00A0}\n");
        $this->assertSame('Northwind MSP', SigningService::senderName());
        Setting::setValue('portal_company_name', "\n\u{00A0}\u{2003}\r\n");
        $this->assertSame('Example PSA', SigningService::senderName());
        Setting::setValue('portal_company_name', "\v\fNorthwind MSP\f\v");
        $this->assertSame('Northwind MSP', SigningService::senderName());
    }

    /** #7783: a stored name the trim cannot read (invalid UTF-8, a directly written row) falls back to the app name. */
    public function test_unreadable_stored_name_falls_back_to_the_app_name(): void
    {
        config(['app.name' => 'Example PSA']);
        Setting::setValue('portal_company_name', "Northwind \xFF MSP");
        $this->assertSame('Example PSA', SigningService::senderName());
    }

    /** #7787: the neutral fallback still renders, with the app name, when the name read fails. */
    public function test_neutral_page_fails_safe_when_the_name_read_fails(): void
    {
        config(['app.name' => 'Example PSA']);
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $this->failNameReads();
        $html = $this->get('/sign/'.str_repeat('Z', 48))->assertOk()->assertViewIs('signing.neutral')
            ->assertSee('Link unavailable')->assertHeader('Referrer-Policy', 'no-referrer')->getContent();
        $this->assertNameAfterHeader($html, 'Example PSA');
        $this->assertStringNotContainsString('Northwind MSP', $html);
    }

    /** #7787: after the signature commits, a failed name read still shows the confirmation page. */
    #[DataProvider('confirmations')]
    public function test_confirmation_page_fails_safe_when_the_name_read_fails(string $view): void
    {
        config(['app.name' => 'Example PSA']);
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $token = str_repeat('B', 48);
        $page = $this->page($view === 'signed' ? 'public' : 'accept');
        $document = \App\Models\SignableDocument::where('token_hash', hash('sha256', $token))->firstOrFail();
        $this->failNameReads();
        $html = $this->post('/sign/'.$token, ['typed_name' => 'Alex Example', 'pdf_sha256' => $document->pdf_sha256])
            ->assertOk()->assertViewIs('signing.'.$view)->getContent();
        $this->assertNameAfterHeader($html, 'Example PSA');
        $this->assertStringNotContainsString('Northwind MSP', $html);
        $this->assertStringNotContainsString('Link unavailable', $html);
        $this->assertCount(1, $document->fresh()->snapshots, 'the signature stands');
        $this->assertNotNull($page);
    }

    public static function confirmations(): array
    {
        return ['accepted' => ['accepted'], 'signed' => ['signed']];
    }

    /** #7786: positive control that the stray-request guard is live in this class. */
    public function test_stray_request_guard_is_live(): void
    {
        $this->expectException(StrayRequestException::class);
        \Illuminate\Support\Facades\Http::get('https://example.test/stray');
    }

    public function test_whitespace_only_sender_name_falls_back_to_app_name(): void
    {
        config(['app.name' => 'Example PSA']);
        Setting::setValue('portal_company_name', '   ');
        $this->assertSame('Example PSA', SigningService::senderName());
    }

    public function test_padded_sender_name_is_trimmed(): void
    {
        Setting::setValue('portal_company_name', '  Northwind MSP  ');
        $this->assertSame('Northwind MSP', SigningService::senderName());
    }
}
