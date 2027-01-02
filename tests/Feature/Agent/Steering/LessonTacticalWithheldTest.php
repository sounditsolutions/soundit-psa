<?php

namespace Tests\Feature\Agent\Steering;

use App\Enums\WikiFactSource;
use App\Models\Asset;
use App\Models\Setting;
use App\Models\TacticalAsset;
use App\Models\Ticket;
use App\Models\ToolingGap;
use App\Models\User;
use App\Models\WikiFact;
use App\Services\Agent\Steering\CorrectionRecorder;
use App\Services\Agent\Steering\LessonCapture;
use App\Services\Ai\AiClient;
use App\Services\Tactical\TacticalClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A lesson from a correction cannot store a value out of a check's output whose flagged word redaction hides. */
class LessonTacticalWithheldTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function lessons(): array
    {
        $cases = [];
        foreach (['knowledge', 'tooling'] as $type) {
            $cases["{$type}, set to"] = [$type, "pw:is\nnow set to pin= is now\n://@zq0x"];
            $cases["{$type}, is now"] = [$type, "://passphrase is\nnow @zq7x"];
        }

        return $cases;
    }

    #[DataProvider('lessons')]
    public function test_the_lesson_holds_no_such_check_output(string $type, string $stdout): void
    {
        Bus::fake();
        Setting::setValue('wiki_enabled', '1');
        Setting::setValue('tactical_api_url', 'https://tactical.example.com');
        Setting::setEncrypted('tactical_api_key', 'synthetic');
        // The AI copies what stands behind the check's name into the lesson.
        $this->mock(AiClient::class)->shouldReceive('completeJson')->andReturnUsing(function (string $system, string $user) use ($type): array {
            preg_match('/Failing check: Probe \(rc=1\):? ?(.*?)\n=== END/s', $user, $m);

            return ['type' => $type, 'page' => 'infrastructure', 'anchor' => 'assets', 'subject_key' => 'synthetic',
                'statement' => $m[1] ?? 'no check line', 'confidence' => 0.9];
        });

        $this->assertSame('disk is full', $this->lesson($type, 'disk is full'));
        $this->assertSame('(output withheld)', $this->lesson($type, $stdout));
    }

    private function lesson(string $type, string $stdout): ?string
    {
        $asset = Asset::factory()->create(['hostname' => 'BOX-1']);
        $tactical = TacticalAsset::create(['asset_id' => $asset->id, 'agent_id' => "AGENT-{$asset->id}", 'hostname' => 'BOX-1',
            'status' => 'online', 'checks_failing' => 1, 'checks_total' => 1]);
        $asset->update(['tactical_asset_id' => $tactical->id]);
        $ticket = Ticket::factory()->create(['client_id' => $asset->client_id]);
        $ticket->assets()->attach($asset->id);
        $answers = new MockHandler([
            new Response(200, [], json_encode(['status' => 'online', 'maintenance_mode' => false, 'logged_in_username' => 'None', 'needs_reboot' => false])),
            new Response(200, [], json_encode([['name' => 'Probe', 'check_result' => ['status' => 'failing', 'stdout' => $stdout, 'retcode' => 1]]])),
        ]);
        $this->app->instance(TacticalClient::class, new TacticalClient(new Client(['base_uri' => 'https://tactical.example.com/', 'handler' => HandlerStack::create($answers)])));

        $correction = app(CorrectionRecorder::class)->record($ticket, User::factory()->create(), 'Check the device first.');
        app(LessonCapture::class)->capture($ticket->fresh(), $correction);

        return $type === 'knowledge'
            ? WikiFact::where('client_id', $ticket->client_id)->where('source_type', WikiFactSource::Correction)->value('statement')
            : ToolingGap::where('ticket_id', $ticket->id)->value('capability_gap');
    }
}
