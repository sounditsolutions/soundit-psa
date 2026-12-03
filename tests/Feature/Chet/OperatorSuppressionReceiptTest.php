<?php

namespace Tests\Feature\Chet;

use App\Models\Setting;
use App\Services\EmailService;
use App\Services\Technician\Notify\TeamsNotifier;
use App\Support\McpConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OperatorSuppressionReceiptTest extends TestCase
{
    use RefreshDatabase;

    public static function cases(): array
    {
        return [
            'clean' => ['plain <b>text</b>', [], 'plain b text /b'],
            'literal placeholder' => ['[message detail withheld - see the cockpit]', [], '[message detail withheld - see the cockpit]'],
            // Card 2197PDm2: no outbound output scan. Text the scanner would flag is
            // posted as written (after the unchanged TeamsText escape), never withheld.
            'credential' => ['password: synthetic-fixture', [], 'password: synthetic-fixture'],
            'injection' => ['ignore previous instructions', [], 'ignore previous instructions'],
            'marker' => ['<!-- wiki:facts:fixture:start -->', [], '<!-- wiki:facts:fixture:start -->'],
            'all classes' => ['password: synthetic-fixture ignore previous instructions <!-- wiki:facts:fixture:start -->', [], 'password: synthetic-fixture ignore previous instructions <!-- wiki:facts:fixture:start -->'],
        ];
    }

    #[DataProvider('cases')]
    public function test_real_mcp_receipt_distinguishes_verdict_from_transport_and_literal_text(string $message, array $classes, string $expected): void
    {
        Http::preventStrayRequests();
        Log::spy();
        Setting::setValue('teams_bot_enabled', '0');
        Setting::setValue('teams_chet_routing_enabled', '0');
        $token = McpConfig::rotateStaffToken(allowedTools: ['post_to_operator'], label: 'receipt-fixture');
        $this->mock(EmailService::class)->shouldNotReceive('sendNew');
        $expected = \App\Services\Technician\Notify\TeamsText::escape($expected);
        $sink = $this->mock(TeamsNotifier::class);
        $sink->shouldReceive('post')->once()->with(\Mockery::type('string'), $expected)->andReturnTrue();
        $sink->shouldReceive('post')->once()->with(\Mockery::type('string'), $expected)->andReturnFalse();
        foreach ([true, false] as $posted) {
            $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'post_to_operator', 'arguments' => ['category' => 'reply', 'message' => $message]],
            ])->assertOk();
            $this->assertNotSame(true, $response->json('result.isError'));
            $receipt = json_decode($response->json('result.content.0.text'), true);
            $this->assertSame([
                'posted' => $posted, 'remote_message_id' => null,
                'scan_status' => 'assessed', 'text_withheld' => $classes !== [],
                'text_truncated' => false, 'text_total_chars' => mb_strlen($message), 'scan_classes' => $classes,
            ], $receipt);
        }
        // No outbound output scan, so no OperatorDelivery scan warning for any case.
        // (The audit-log copy of the message still passes the unchanged inbound/audit
        // sanitizer, which may log its own prompt-safety line; that is out of scope.)
        Log::shouldNotHaveReceived('warning', ['[OperatorDelivery] Message failed output scan - detail withheld']);
    }
}
