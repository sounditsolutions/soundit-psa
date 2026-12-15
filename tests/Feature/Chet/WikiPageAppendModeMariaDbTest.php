<?php

namespace Tests\Feature\Chet;

use App\Enums\WikiPageKind;
use App\Enums\WikiScope;
use App\Models\Setting;
use App\Models\User;
use App\Models\WikiPage;
use App\Models\WikiPageRevision;
use App\Support\McpConfig;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * wiki_update_page append mode under a real row lock (card 2CI0uMZF). Runs only on a
 * MySQL/MariaDB connection; on SQLite (the default suite) it is skipped, because SQLite
 * has no FOR UPDATE. Uses committed rows (no wrapping test transaction) so a second
 * connection can see and lock them.
 *
 * A forked child opens its own connection, locks the page row, waits until InnoDB
 * shows the MCP append's locked read waiting on another connection (seen twice, 0.5s apart), then adds its own
 * line and commits. The append must then join onto the child's committed body. The
 * order is enforced by the observed lock wait, not by sleeps.
 */
class WikiPageAppendModeMariaDbTest extends TestCase
{
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateMySqlTables;
    }

    private const MARKER = "> AI-authored draft by Chet.\n\n";

    /**
     * Truncation runs only on MySQL/MariaDB. On any other driver this class is
     * skipped, and it must not touch the shared test-database state first: the
     * trait's first run does migrate:fresh and sets RefreshDatabaseState::$migrated
     * without caching the SQLite :memory: connection, so a RefreshDatabase class run
     * after it in the same process would get a fresh, never-migrated :memory: DB
     * ("no such table"). Doing nothing here keeps file order irrelevant.
     */
    protected function truncateDatabaseTables(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->truncateMySqlTables();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Needs MySQL/MariaDB row locks; SQLite has no FOR UPDATE.');
        }
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Needs pcntl and posix to run a second connection.');
        }
        Http::preventStrayRequests();
        Http::fake();
        Setting::setValue('wiki_enabled', '1');
    }

    public function test_second_append_blocks_on_the_row_lock_then_joins_onto_the_first_writers_body(): void
    {
        User::factory()->create(['name' => 'Human First']);
        $chet = User::factory()->create(['name' => 'Chet']);
        Setting::setValue('triage_system_user_id', (string) $chet->id);
        $token = McpConfig::rotateStaffToken(
            allowedTools: ['wiki_create_page', 'wiki_update_page'],
            label: 'chet',
            aiActor: true,
            requireExplicitClientScope: true,
        );
        $page = WikiPage::factory()->create([
            'scope' => WikiScope::Global,
            'client_id' => null,
            'slug' => 'runbooks/locked',
            'title' => 'Large Page',
            'kind' => WikiPageKind::Runbook,
            'body_md' => "## Start\n",
        ]);

        $signal = tempnam(sys_get_temp_dir(), 'wikilock');
        file_put_contents($signal, '');
        $config = DB::connection()->getConfig();
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');
        if ($pid === 0) {
            $this->holdLockThenWrite($config, $page->id, $signal);
        }

        $this->waitFor($signal, 'locked', 15);

        $started = microtime(true);
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'wiki_update_page', 'arguments' => [
                    'slug' => 'runbooks/locked',
                    'title' => 'Large Page',
                    'body_md' => "Second append.\n",
                    'mode' => 'append',
                ]],
            ]);
        $elapsed = microtime(true) - $started;
        pcntl_waitpid($pid, $status);
        $child = (string) file_get_contents($signal);
        @unlink($signal);

        $response->assertOk();
        $text = (string) $response->json('result.content.0.text');
        $this->assertStringContainsString('committed', $child);
        // Body first: if the lock and the compare were both gone, this is where the
        // first writer's line would be seen lost.
        $stored = (string) DB::table('wiki_pages')->where('id', $page->id)->value('body_md');
        $this->assertSame(self::MARKER."## Start\nFirst writer.\nSecond append.\n", $stored, $text);
        $this->assertFalse((bool) $response->json('result.isError'), $text);
        $this->assertStringContainsString('saw_waiter=1', $child, 'the append was seen blocked on the row lock');
        $this->assertSame(1, WikiPageRevision::where('page_id', $page->id)->count());
        $this->assertSame(hash('sha256', $stored), json_decode($text, true)['body_sha256'] ?? null);
        fwrite(STDERR, sprintf("[mariadb-lane] append returned after %.2fs; child: %s\n", $elapsed, trim($child)));
    }

    /** @return array<string, array{0: string}> */
    public static function collationOnlyChanges(): array
    {
        return [
            'letter case only' => ["## START\n"],
            'trailing spaces only' => ["## Start\n   "],
        ];
    }

    /**
     * diff:3. Another writer lands a body that differs from the one this append read
     * ONLY in letter case or trailing spaces, just before the compare-and-swap UPDATE.
     * Under the row lock this cannot happen (no other writer can change the locked row);
     * the hook stands in for a lock that is not taken or not honoured, as the SQLite CAS
     * row does. The column's collation (utf8mb4_unicode_ci, PAD SPACE) treats both
     * bodies as equal, so only the binary compare makes the swap match 0 rows: the
     * append must refuse and write nothing.
     */
    #[DataProvider('collationOnlyChanges')]
    public function test_swap_refuses_a_body_that_changed_only_in_case_or_trailing_spaces(string $other): void
    {
        User::factory()->create(['name' => 'Human First']);
        $chet = User::factory()->create(['name' => 'Chet']);
        Setting::setValue('triage_system_user_id', (string) $chet->id);
        $token = McpConfig::rotateStaffToken(
            allowedTools: ['wiki_create_page', 'wiki_update_page'],
            label: 'chet',
            aiActor: true,
            requireExplicitClientScope: true,
        );
        $page = WikiPage::factory()->create([
            'scope' => WikiScope::Global,
            'client_id' => null,
            'slug' => 'runbooks/collation',
            'title' => 'Large Page',
            'kind' => WikiPageKind::Runbook,
            'body_md' => "## Start\n",
        ]);
        // Precondition: on this lane a plain compare treats the two bodies as equal, so
        // the row can tell the binary compare from a plain one.
        $this->assertSame(1, DB::table('wiki_pages')->where('id', $page->id)->where('body_md', $other)->count(), 'collation treats the change as equal');

        $raced = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($page, $other, &$raced): void {
            if (! $raced && preg_match('/^update `wiki_pages` set `body_md`/', $sql)) {
                $raced = true;
                DB::table('wiki_pages')->where('id', $page->id)->update(['body_md' => $other]);
            }
        });
        // The other writer shares this connection here, so the append's rollback would
        // undo its write too; a real one commits on its own connection. Re-apply it.
        $reapplied = false;
        Event::listen(TransactionRolledBack::class, function () use ($page, $other, &$raced, &$reapplied): void {
            if ($raced && ! $reapplied) {
                $reapplied = true;
                DB::table('wiki_pages')->where('id', $page->id)->update(['body_md' => $other]);
            }
        });

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/mcp/staff', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'wiki_update_page', 'arguments' => [
                    'slug' => 'runbooks/collation',
                    'title' => 'Large Page',
                    'body_md' => "This append.\n",
                    'mode' => 'append',
                ]],
            ]);

        $response->assertOk();
        $text = (string) $response->json('result.content.0.text');
        $this->assertTrue($raced, 'the other write ran just before the swap');
        $this->assertSame($other, (string) DB::table('wiki_pages')->where('id', $page->id)->value('body_md'), $text);
        $this->assertTrue((bool) $response->json('result.isError'), $text);
        $this->assertStringContainsString('The page changed during this call', $text);
        $this->assertSame(0, WikiPageRevision::where('page_id', $page->id)->count());
        fwrite(STDERR, sprintf("[mariadb-lane] diff:3 %s: refused, stored body unchanged\n", json_encode($other)));
    }

    /** Child process: never returns. Ends with SIGKILL so no shared parent resource is torn down. */
    private function holdLockThenWrite(array $config, int $pageId, string $signal): never
    {
        $out = '';
        try {
            $dsn = ! empty($config['unix_socket'])
                ? "mysql:unix_socket={$config['unix_socket']};dbname={$config['database']}"
                : "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}";
            $pdo = new \PDO($dsn, $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $me = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
            $pdo->beginTransaction();
            $body = (string) $pdo->query("SELECT body_md FROM wiki_pages WHERE id = {$pageId} FOR UPDATE")->fetchColumn();
            file_put_contents($signal, 'locked');
            // The append's locked read shows in the processlist on another connection
            // while it waits for this lock. Seen twice, 0.5s apart, it is blocked.
            $blocked = "SELECT ID FROM information_schema.PROCESSLIST WHERE ID <> {$me} AND INFO LIKE 'select%wiki_pages%for update%'";
            $waiter = 0;
            $deadline = microtime(true) + 15;
            while (microtime(true) < $deadline) {
                $first = $pdo->query($blocked)->fetchColumn();
                if ($first !== false) {
                    usleep(500000);
                    $again = $pdo->query($blocked)->fetchColumn();
                    if ($again !== false && (int) $again === (int) $first) {
                        $waiter = 1;
                        break;
                    }
                }
                usleep(50000);
            }
            $stmt = $pdo->prepare('UPDATE wiki_pages SET body_md = ? WHERE id = ?');
            $stmt->execute([$body."First writer.\n", $pageId]);
            $pdo->commit();
            $out = 'locked saw_waiter='.($waiter > 0 ? 1 : 0).' committed';
        } catch (\Throwable $e) {
            $out = 'locked child_error='.$e->getMessage();
        }
        file_put_contents($signal, $out);
        posix_kill(getmypid(), SIGKILL);
        exit(1);
    }

    private function waitFor(string $file, string $needle, int $seconds): void
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            clearstatcache();
            if (str_contains((string) file_get_contents($file), $needle)) {
                return;
            }
            usleep(20000);
        }
        $this->fail("second connection did not report '{$needle}' within {$seconds}s");
    }
}
