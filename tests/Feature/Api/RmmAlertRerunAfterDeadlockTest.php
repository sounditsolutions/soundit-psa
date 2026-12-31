<?php

namespace Tests\Feature\Api;

use App\Models\Alert;
use App\Models\Client;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Concerns\MintsApiToken;
use Tests\TestCase;

/**
 * POST /api/v1/alerts/leif-rmm when the write of the alert ends in a deadlock. A deadlock is run
 * again only with no other transaction open. RefreshDatabase keeps one open, so each test here
 * builds an in-memory database of its own.
 */
class RmmAlertRerunAfterDeadlockTest extends TestCase
{
    use MintsApiToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'These tests build their database again');
        $this->artisan('migrate:fresh')->assertSuccessful();
    }

    /** @return array<string, array{int, int, int, int}> deadlocks, status, runs, alerts */
    public static function deadlocks(): array
    {
        return [
            'one deadlock' => [1, 200, 2, 1],
            'a deadlock in every run' => [PHP_INT_MAX, 500, 3, 0],
        ];
    }

    #[DataProvider('deadlocks')]
    public function test_a_new_alert_that_ends_in_a_deadlock_is_run_at_most_three_times(int $deadlocks, int $status, int $runs, int $alerts): void
    {
        [, $plain] = $this->mintApiToken();
        $client = Client::factory()->create();
        $tries = 0;
        Alert::creating(function () use (&$tries, $deadlocks): void {
            if (++$tries <= $deadlocks) {
                throw new QueryException('test', 'insert', [], new \PDOException('Deadlock found when trying to get lock'));
            }
        });

        $response = $this->postJson('/api/v1/alerts/leif-rmm', [
            'client_id' => $client->id,
            'source_alert_id' => 'synthetic-key',
            'severity' => 'warning',
            'title' => 'Synthetic title',
        ], $this->bearer($plain));

        $this->assertSame([$status, $runs, $alerts], [$response->status(), $tries, Alert::count()]);
    }
}
