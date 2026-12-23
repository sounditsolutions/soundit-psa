<?php

namespace Tests\Feature\Contracts;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SigningCopyTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_views_render_byte_identically_to_branding_fixtures(): void
    {
        Http::fake([]);
        Http::preventStrayRequests();
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $data = ['token' => str_repeat('A', 48), 'hash' => str_repeat('b', 64)];
        $base = <<<'BASE'
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Review and sign</title>@include('signing._style')</head>
<body>
<header>Document signing</header>
<div class="sign-pad">Northwind MSP</div>
<main>
    <h1>Review and sign</h1>
    <p>Review the document before entering your name.</p>
    <section class="sign-card"><div class="sign-bar">DOCUMENT</div><div class="sign-pad">
    <object data="{{ route('signing.pdf', $token) }}" type="application/pdf" width="100%" height="600" aria-label="Agreement PDF">
        <p>Use the PDF link below if the document does not appear.</p>
    </object>
    <p><a class="sign-link" href="{{ route('signing.pdf', $token) }}" rel="noreferrer">Open PDF</a></p>
    </div></section>
    <section class="sign-card"><div class="sign-pad">
    <form method="post" action="{{ route('signing.public', $token) }}">
        <input type="hidden" name="pdf_sha256" value="{{ $hash }}">
        <label for="typed-name">Full name</label>
        <input id="typed-name" name="typed_name" maxlength="255" required autocomplete="off">
        <p>By selecting “Sign agreement”, I agree to the document shown above and intend my typed name to be my electronic signature.</p>
        <button type="submit">Sign agreement</button>
    </form>
    </div></section>
</main>
</body></html>
BASE;
        $this->assertSame(Blade::render($base."\n", $data), view('signing.public', $data)->render());
        $base = <<<'BASE'
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Link unavailable</title>@include('signing._style')</head>
<body><header>Document signing</header><div class="sign-pad">Northwind MSP</div><main><section class="sign-card"><div class="sign-pad"><h1>Link unavailable</h1><p>This signing link cannot be used. Contact the sender if you need help.</p></div></section></main></body></html>
BASE;
        $this->assertSame(Blade::render($base."\n", $data), view('signing.neutral', $data)->render());
        $base = <<<'BASE'
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Signature recorded</title>@include('signing._style')</head>
<body><header>Document signing</header><div class="sign-pad">Northwind MSP</div><main><section class="sign-card"><div class="sign-pad"><h1>Signature recorded</h1><p>Your signature has been recorded. This link has now been used and will not open the document again. Contact the sender if you need a copy of the agreement.</p></div></section></main></body></html>
BASE;
        $this->assertSame(Blade::render($base."\n", $data), view('signing.signed', $data)->render());
    }

    /** #7781: the accept and accepted views are pinned byte for byte too. */
    public function test_proposal_views_render_byte_identically_to_branding_fixtures(): void
    {
        Http::fake([]);
        Http::preventStrayRequests();
        Setting::setValue('portal_company_name', 'Northwind MSP');
        $data = ['token' => str_repeat('A', 48), 'hash' => str_repeat('b', 64)];
        $base = <<<'BASE'
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Review your proposal</title>@include('signing._style')</head>
<body>
<header>Document signing</header>
<div class="sign-pad">Northwind MSP</div>
<main>
<h1>Review your proposal</h1>
<p>Review the selections and pricing below before entering your name.</p>
<section class="sign-card"><div class="sign-bar">PROPOSAL</div><div class="sign-pad">
<object data="{{ route('signing.pdf', $token) }}" type="application/pdf" width="100%" height="600" aria-label="Proposal PDF"><p>Use the PDF link below if the proposal does not appear.</p></object>
<p><a class="sign-link" href="{{ route('signing.pdf', $token) }}" rel="noreferrer">Open PDF</a></p>
</div></section>
<section class="sign-card"><div class="sign-pad">
<form method="post" action="{{ route('signing.public', $token) }}">
<input type="hidden" name="pdf_sha256" value="{{ $hash }}">
<label for="typed-name">Full name</label>
<input id="typed-name" name="typed_name" maxlength="255" required autocomplete="off">
<p>Accepting confirms the selections and pricing shown above. It is not a contract and starts no billing. The agreement follows separately for signature.</p>
<button type="submit">Accept selections and pricing</button>
</form>
</div></section>
</main>
</body></html>
BASE;
        $this->assertSame(Blade::render($base."\n", $data), view('signing.accept', $data)->render());
        $base = <<<'BASE'
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Selections accepted</title>@include('signing._style')</head>
<body><header>Document signing</header><div class="sign-pad">Northwind MSP</div><main><section class="sign-card"><div class="sign-pad"><h1>Selections accepted</h1><p>Thank you. Your accepted selections and pricing have been recorded. The agreement will be sent to you separately for signature. This link has now been used.</p></div></section></main></body></html>
BASE;
        $this->assertSame(Blade::render($base."\n", $data), view('signing.accepted', $data)->render());
    }

    /**
     * #7781: every client signing string, pinned in full. A change to any sentence a client
     * reads fails here first; that copy is Charlie's, so the expected value moves only with his word.
     */
    public function test_every_signing_string_is_pinned_in_full(): void
    {
        $this->assertSame([
            'agreement' => [
                'title' => 'Review and sign',
                'header' => 'Document signing',
                'intro' => 'Review the document before entering your name.',
                'document_bar' => 'DOCUMENT',
                'pdf_label' => 'Agreement PDF',
                'pdf_fallback' => 'Use the PDF link below if the document does not appear.',
                'open_pdf' => 'Open PDF',
                'name_label' => 'Full name',
                'consent' => 'By selecting “Sign agreement”, I agree to the document shown above and intend my typed name to be my electronic signature.',
                'button' => 'Sign agreement',
            ],
            'neutral' => [
                'title' => 'Link unavailable',
                'body' => 'This signing link cannot be used. Contact the sender if you need help.',
            ],
            'signed' => [
                'title' => 'Signature recorded',
                'body' => 'Your signature has been recorded. This link has now been used and will not open the document again. Contact the sender if you need a copy of the agreement.',
            ],
            'proposal' => [
                'title' => 'Review your proposal',
                'intro' => 'Review the selections and pricing below before entering your name.',
                'document_bar' => 'PROPOSAL',
                'pdf_label' => 'Proposal PDF',
                'pdf_fallback' => 'Use the PDF link below if the proposal does not appear.',
                'open_pdf' => 'Open PDF',
                'name_label' => 'Full name',
                'non_binding' => 'Accepting confirms the selections and pricing shown above. It is not a contract and starts no billing. The agreement follows separately for signature.',
                'button' => 'Accept selections and pricing',
            ],
            'accepted' => [
                'title' => 'Selections accepted',
                'body' => 'Thank you. Your accepted selections and pricing have been recorded. The agreement will be sent to you separately for signature. This link has now been used.',
            ],
            'mail' => [
                'agreement' => [
                    'subject' => 'Agreement from :company ready for review',
                    'body' => "Review your agreement using this link:\n:url",
                ],
                'proposal' => [
                    'subject' => 'Proposal from :company ready for review',
                    'body' => "Review your proposal using this link:\n:url",
                ],
            ],
            'change_order' => [
                'title' => 'Change order :number to agreement v:version',
                'intro' => 'This changes your signed agreement of :date (agreement v:version). Only the lines below change.',
                'rest' => 'Everything else stays as signed.',
                'line' => 'Line',
                'what_changes' => 'What changes',
                'was' => 'Was',
                'becomes' => 'Becomes',
                'added' => 'Added line',
                'removed' => 'Removed line',
                'pricing' => 'Pricing',
                'pricing_graduated' => 'each band at its own rate',
                'pricing_volume' => 'the whole quantity at one rate',
            ],
            'rate_card' => [
                'volume_heading' => 'Volume pricing, every GB at one rate:',
                'volume_band' => 'up to :limit GB: :price',
                'volume_unlimited_band' => 'above that: :price',
                'volume_single_band' => 'any amount: :price',
                'diff_sku_volume_tiers' => 'Product volume rate card',
                'description' => 'Description',
                'basis' => 'Quantity basis',
                'quantity' => 'Quantity',
                'rate' => 'Rate',
                'taxable' => 'Taxable',
                'option_group' => 'Option group',
                'term' => 'Term',
                'band' => 'Up to :limit: :price',
                'unlimited_band' => 'Up to unlimited: :price',
                'variable' => 'variable',
                'yes' => 'Yes',
                'no' => 'No',
                'fixed' => 'Fixed',
                'per_workstation' => 'Per Workstation',
                'per_server' => 'Per Server',
                'per_workstation_and_server' => 'All Workstations + Servers',
                'per_user' => 'Per User',
                'per_license' => 'Per License (all)',
                'per_license_type' => 'Per License Type',
                'per_reseller_license_type' => 'Per Reseller License Type',
                'overage' => 'Overage',
                'per_backup_storage_gb' => 'Backup Storage (GB)',
            ],
        ], require base_path('lang/en/signing.php'));
    }

    /** #7781: both subjects and both bodies, bound, through the translator the mailer uses. */
    public function test_both_mail_subjects_and_bodies_bind_their_values(): void
    {
        $url = 'https://example.test/sign/example';
        $this->assertSame('Agreement from Northwind MSP ready for review', __('signing.mail.agreement.subject', ['company' => 'Northwind MSP']));
        $this->assertSame('Proposal from Northwind MSP ready for review', __('signing.mail.proposal.subject', ['company' => 'Northwind MSP']));
        $this->assertSame("Review your agreement using this link:\n".$url, __('signing.mail.agreement.body', ['url' => $url]));
        $this->assertSame("Review your proposal using this link:\n".$url, __('signing.mail.proposal.body', ['url' => $url]));
    }

    public function test_no_copy_leaf_is_draft_and_agreement_mail_is_approved(): void
    {
        Http::fake([]);
        Http::preventStrayRequests();
        $copy = require base_path('lang/en/signing.php');
        array_walk_recursive($copy, function ($value): void {
            $this->assertStringNotContainsString('DRAFT', $value);
        });
        $this->assertSame('Agreement from :company ready for review', __('signing.mail.agreement.subject'));
        $this->assertSame("Review your agreement using this link:\nhttps://example.test/sign/example", __('signing.mail.agreement.body', ['url' => 'https://example.test/sign/example']));
    }
}
