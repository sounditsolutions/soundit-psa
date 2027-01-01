<?php

namespace Tests\Feature\Signing;

use App\Models\ContractActivity;
use App\Models\Email;
use App\Models\Setting;
use App\Models\SignableDocument;
use App\Services\EmailService;
use App\Services\Graph\GraphClient;
use App\Services\Graph\GraphClientException;
use App\Services\Signing\BillingApplyOnSign;
use App\Services\Signing\SigningService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** send() commits first and mails after (#8788, #7501). Synthetic data only. */
class SigningMailAfterCommitTest extends TestCase
{
    use BuildsChangeOrders;
    use RefreshDatabase;

    private array $history = [];

    private SignableDocument $document;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildContract();
        $this->actingAs($this->admin);
        Setting::updateOrCreate(['key' => 'graph_mailbox'], ['value' => 'sender@example.test']);
        Sleep::fake();
        $document = app(SigningService::class)->generate($this->contract, $this->template, $this->recipient());
        // An id of its own, so a test fails when the contract's id is used for the document's.
        DB::table('signable_documents')->where('id', $document->id)->update(['id' => $document->id + 30]);
        $this->document = SignableDocument::findOrFail($document->id + 30);
        $this->assertNotSame($this->contract->id, $this->document->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The real mail client with these answers from Microsoft. */
    private function graph(array $answers, bool $token = true): void
    {
        $handler = HandlerStack::create(new MockHandler($answers));
        $handler->push(Middleware::history($this->history));
        $cache = new Repository(new ArrayStore);
        if ($token) {
            $cache->put('graph_api_token', 'synthetic-test-token', 3600);
        }
        $this->app->instance(GraphClient::class, new GraphClient([
            'tenant_id' => 'example', 'client_id' => 'example', 'client_secret' => 'example',
            'request_timeout' => 1, 'token_timeout' => 1, 'handler' => $handler,
        ], $cache));
        $this->app->forgetInstance(EmailService::class);
    }

    /** A mail step that runs $act with the link's token. */
    private function mailStep(callable $act): void
    {
        $this->mock(EmailService::class)->shouldReceive('sendNew')->once()->andReturnUsing(function ($to, $subject, $body) use ($act) {
            preg_match('~/sign/([A-Za-z0-9]{48})~', $body, $matches);
            $act($matches[1]);

            return new Email;
        });
    }

    private function send(): string
    {
        try {
            app(SigningService::class)->send($this->document);
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }

        return 'sent';
    }

    /** The tokens in the mails handed to Microsoft, in order. */
    private function mailedTokens(): array
    {
        preg_match_all('~/sign/([A-Za-z0-9]{48})~', implode("\n", array_map(
            fn (array $call) => json_decode((string) $call['request']->getBody(), true)['message']['body']['content'] ?? '', $this->history,
        )), $matches);

        return array_values(array_unique($matches[1]));
    }

    private function sentRows(): array
    {
        return ContractActivity::where('action', BillingApplyOnSign::SENT)->get()->map(fn ($row) => $row->changes['mail_confirmed'])->all();
    }

    private function assertDraftAgain(): void
    {
        $now = $this->document->fresh();
        $this->assertSame(['draft', null, null, null], [$now->status, $now->sent_at, $now->token_hash, $now->token_expires_at]);
        $this->assertSame([], $this->sentRows());
    }

    private function assertStillSentUnconfirmed(string $token): void
    {
        $now = $this->document->fresh();
        $this->assertSame(['sent', hash('sha256', $token)], [$now->status, $now->token_hash]);
        $this->assertSame([false], $this->sentRows());
        $this->get('/sign/'.$token)->assertOk()->assertViewIs('signing.public');
    }

    public function test_the_send_is_committed_before_the_mail_goes_out(): void
    {
        $level = DB::transactionLevel();
        $this->mailStep(function (string $token) use ($level): void {
            $this->assertSame($level, DB::transactionLevel(), 'No transaction is open while the mail goes out');
            $this->assertSame(['sent', hash('sha256', $token)], [$this->document->fresh()->status, $this->document->fresh()->token_hash]);
            $this->assertSame([false], $this->sentRows(), 'A send that stops here can be told from a confirmed one');
            $this->assertStringNotContainsString($token, json_encode(DB::table('contract_activities')->get()), 'The record of a send does not hold the link');
        });
        $this->assertSame('sent', $this->send());
        $this->assertSame([true], $this->sentRows());
        $this->get(route('contracts.show', $this->contract))->assertOk()->assertDontSee('email not confirmed');
    }

    public static function refusals(): array
    {
        $sets = [];
        foreach ([400, 403, 404, 413] as $status) {
            $sets[(string) $status] = [fn () => [new Response($status)], 1];
        }
        $sets['401 twice'] = [fn () => [new Response(401), new Response(200, [], '{"access_token":"synthetic-second-token","expires_in":3600}'), new Response(401)], 3];
        $sets['401 and no new token'] = [fn () => [new Response(401), new Response(400)], 2];
        $sets['429'] = [fn () => [new Response(429), new Response(202)], 1];
        $sets['429 with a Retry-After'] = [fn () => [new Response(429, ['Retry-After' => '7']), new Response(202)], 1];
        $sets['401, a new token, then 429'] = [fn () => [new Response(401), new Response(200, [], '{"access_token":"synthetic-second-token","expires_in":3600}'), new Response(429), new Response(202)], 3];

        return $sets;
    }

    #[DataProvider('refusals')]
    public function test_a_refused_mail_puts_the_document_back_to_draft(callable $answers, int $calls): void
    {
        $this->graph($answers());
        $this->post(route('signing.action', [$this->contract, $this->document, 'send']))->assertStatus(409)
            ->assertSee('The email send failed; the document stays a draft and its link was cancelled.');
        $this->assertCount($calls, $this->history, 'Only a 401 is tried again, once');
        Sleep::assertNeverSlept();
        $this->assertDraftAgain();
    }

    public function test_any_other_mail_still_waits_on_a_429_and_tries_again(): void
    {
        $this->graph([new Response(429), new Response(429, ['Retry-After' => '7']), new Response(202)]);
        try {
            app(EmailService::class)->sendNew('other@example.test', 'Synthetic subject', 'Synthetic body');
            $result = 'sent';
        } catch (GraphClientException $error) {
            $result = 'refused with '.$error->getHttpStatus();
        }
        $this->assertSame(['sent', 3], [$result, count($this->history)]);
        Sleep::assertSequence([Sleep::for(10)->seconds(), Sleep::for(7)->seconds()]);
    }

    public function test_a_mail_that_was_never_asked_for_puts_the_document_back_to_draft(): void
    {
        $this->graph([new Response(400)], token: false);
        $this->assertSame('signing_mail_failed', $this->send());
        $this->assertDraftAgain();

        Setting::where('key', 'graph_mailbox')->delete();
        $this->graph([]);
        $this->assertSame('signing_mail_failed', $this->send());
        $this->assertDraftAgain();
    }

    public static function unknowns(): array
    {
        return [
            'no answer' => [fn () => new ConnectException('synthetic timeout', new Request('POST', 'sendMail'))],
            '302' => [fn () => new Response(302)],
            '408' => [fn () => new Response(408)],
            '409' => [fn () => new Response(409)],
            '500' => [fn () => new Response(500)],
            '502' => [fn () => new Response(502)],
            '503' => [fn () => new Response(503)],
            '504' => [fn () => new Response(504)],
            '202 with a body that cannot be read' => [fn () => new Response(202, [], 'not json')],
        ];
    }

    #[DataProvider('unknowns')]
    public function test_an_unknown_outcome_leaves_the_document_sent_with_a_working_link(callable $answer): void
    {
        $this->graph([$answer()]);
        $warnings = [];
        Log::listen(function (MessageLogged $record) use (&$warnings): void {
            if ($record->message === 'signing_mail_unconfirmed') {
                $warnings[] = [$record->level, $record->context];
            }
        });
        $page = route('contracts.show', $this->contract);
        $this->post(route('signing.action', [$this->contract, $this->document, 'send']))->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('email not confirmed: ask the client, or void this and generate a new one')
            ->assertSee('The PSA could not confirm that the email with the signing link went out. Look at the document\'s status below. If it is sent or viewed, its link works: ask the client whether the email arrived, or void it and generate a new one. If it is draft, send it again.');
        $this->assertSame([['warning', ['exception_class' => GraphClientException::class, 'document_id' => $this->document->id]]], $warnings);
        $this->assertCount(1, $this->history);
        $this->assertStillSentUnconfirmed($this->mailedTokens()[0]);
    }

    public function test_a_failure_after_the_mail_was_accepted_leaves_a_link_that_works(): void
    {
        $this->graph([new Response(202)]);
        Email::creating(fn () => throw new RuntimeException('synthetic_record_failure'));
        $this->assertSame('signing_mail_unconfirmed', $this->send());
        $this->assertStillSentUnconfirmed($this->mailedTokens()[0]);
    }

    public function test_a_second_send_after_a_refusal_makes_a_new_link_and_the_old_one_stays_dead(): void
    {
        $this->graph([new Response(403), new Response(202)]);
        $this->assertSame('signing_mail_failed', $this->send());
        $this->assertSame('sent', $this->send());
        [$old, $new] = $this->mailedTokens();
        $this->assertSame([true], $this->sentRows(), 'One record of a send, as the billing apply requires');
        $this->get('/sign/'.$old)->assertOk()->assertViewIs('signing.neutral');
        $this->get('/sign/'.$new)->assertOk()->assertViewIs('signing.public');
    }

    public static function moves(): array
    {
        return [
            'voided' => ['void', fn (SignableDocument $document, string $token) => app(SigningService::class)->void($document)],
            'viewed' => ['viewed', fn (SignableDocument $document, string $token) => app(SigningService::class)->view($token)],
            'signed' => ['signed', fn (SignableDocument $document, string $token) => app(SigningService::class)->sign($token, 'Alex Example', $document->pdf_sha256, '127.0.0.1', 'Example')],
            'another token' => ['sent', fn (SignableDocument $document, string $token) => DB::table('signable_documents')->where('id', $document->id)->update(['token_hash' => str_repeat('a', 64)])],
        ];
    }

    #[DataProvider('moves')]
    public function test_a_refusal_leaves_a_document_that_has_moved_alone(string $status, callable $move): void
    {
        $moved = null;
        $this->mailStep(function (string $token) use ($move, &$moved): void {
            $move($this->document, $token);
            $moved = $this->document->fresh()->getAttributes();
            throw new GraphClientException('synthetic refusal', 403);
        });
        $this->assertSame('signing_mail_unconfirmed', $this->send());
        $this->assertSame($status, $moved['status']);
        $this->assertSame($moved, $this->document->fresh()->getAttributes());
        $this->assertSame([false], $this->sentRows());
    }

    public function test_the_undo_locks_the_contract_and_then_the_document_in_one_transaction(): void
    {
        $connection = DB::connection();
        $original = $connection->getQueryGrammar();
        $grammar = new class($connection) extends SQLiteGrammar
        {
            public array $locked = [];

            public int $transactions = 0;

            public function compileSelect(Builder $query)
            {
                if ($query->lock) {
                    $this->locked[] = [$query->from, $query->getBindings(), $this->transactions];
                }

                return parent::compileSelect($query);
            }
        };
        $this->mailStep(function () use ($connection, $grammar): void {
            $connection->setQueryGrammar($grammar);
            Event::listen(function (TransactionBeginning $event) use ($grammar): void {
                $grammar->transactions++;
            });
            throw new GraphClientException('synthetic refusal', 403);
        });
        try {
            $this->assertSame('signing_mail_failed', $this->send());
        } finally {
            $connection->setQueryGrammar($original);
        }
        $this->assertSame([['contracts', [$this->contract->id], 1], ['signable_documents', [$this->document->id], 1]], $grammar->locked, 'Each row by its own id, both in the first transaction of the undo');
        $this->assertSame(1, $grammar->transactions);
        $this->assertDraftAgain();
    }

    public function test_an_undo_that_fails_leaves_the_document_sent(): void
    {
        $token = null;
        $this->mailStep(function (string $mailed) use (&$token): void {
            $token = $mailed;
            ContractActivity::deleting(fn () => throw new RuntimeException('synthetic_undo_failure'));
            throw new GraphClientException('synthetic refusal', 403);
        });
        $this->assertSame('signing_mail_unconfirmed', $this->send());
        $this->assertStillSentUnconfirmed($token);
    }

    public function test_the_note_on_the_contract_page_is_for_that_document_and_only_while_it_is_sent(): void
    {
        $this->graph([new Response(503)]);
        $this->assertSame('signing_mail_unconfirmed', $this->send());
        $document = $this->document->fresh();
        // A proposal: a second agreement would void the first.
        $proposal = $this->template->replicate()->fill(['kind' => 'proposal', 'apply_billing_on_sign' => false]);
        $proposal->save();
        $other = app(SigningService::class)->generate($this->contract, $proposal, $this->recipient());
        $this->markSent($other);
        $this->assertTrue(SigningService::mailUnconfirmed($document));
        $this->assertFalse(SigningService::mailUnconfirmed($other->fresh()), 'Another document of the contract');
        $page = $this->get(route('contracts.show', $this->contract))->assertOk()->getContent();
        preg_match_all('~<tr><td>(Agreement|Proposal)</td>.*?</tr>~s', $page, $rows, PREG_SET_ORDER);
        $this->assertSame(['Agreement' => true, 'Proposal' => false], array_map(
            fn (array $row) => str_contains($row[0], 'email not confirmed'), array_column($rows, null, 1),
        ), 'The note is in the row of its own document only');
        app(SigningService::class)->view($this->mailedTokens()[0]);
        $this->assertFalse(SigningService::mailUnconfirmed($document->fresh()), 'A client who opened the link has the mail');
    }
}
