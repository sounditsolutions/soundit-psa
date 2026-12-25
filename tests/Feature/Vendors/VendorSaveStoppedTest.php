<?php

namespace Tests\Feature\Vendors;

use App\Services\Vendors\VendorService;
use DomainException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

/**
 * What the vendor and contact web saves answer when VendorService throws a database exception.
 * VendorSaveLockTimeoutNativeTest makes the same saves time out on real locks; it covers no deadlock and no other error.
 */
class VendorSaveStoppedTest extends TestCase
{
    use ChecksStoppedVendorSaves;
    use RefreshDatabase;

    private static function databaseError(string $sqlstate, int $driverCode, string $text): QueryException
    {
        $cause = new class($text) extends PDOException
        {
            public function withCodes(string $sqlstate, int $driverCode): self
            {
                $this->code = $sqlstate;
                $this->errorInfo = [$sqlstate, $driverCode, $this->message];

                return $this;
            }
        };

        return new QueryException('mariadb', 'select `id` from `vendors` where `support_email` = ?', ['typed@v.example'], $cause->withCodes($sqlstate, $driverCode));
    }

    /** As Laravel throws it out of a nested transaction. */
    private static function nested(PDOException $e): DeadlockException
    {
        return new DeadlockException($e->getMessage(), 0, $e);
    }

    private function serviceThrows(Throwable $e): void
    {
        $this->mock(VendorService::class)
            ->shouldReceive('createVendor', 'updateVendor', 'createContact', 'updateContact')->andThrow($e);
    }

    /** @return array<string, array{0: PDOException, 1: int}> */
    public static function lockErrors(): array
    {
        $timeout = self::databaseError('HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction');
        $deadlock = self::databaseError('40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction');

        return [
            'timeout' => [$timeout, 1205],
            'timeout in a nested transaction' => [self::nested($timeout), 1205],
            'deadlock' => [$deadlock, 1213],
            'deadlock in two nested transactions' => [self::nested(self::nested($deadlock)), 1213],
        ];
    }

    #[DataProvider('lockErrors')]
    public function test_a_lock_error_is_answered_on_the_page_of_the_form_or_button(PDOException $e, int $driverCode): void
    {
        $saves = $this->vendorSaves();
        $this->serviceThrows($e);
        $this->captureLogs();

        foreach ($saves as $name => $save) {
            $this->assertAnsweredWithTheSentence($name, $save, $driverCode);
        }
    }

    /** @return array<string, array{0: PDOException, 1: string}> */
    public static function otherErrors(): array
    {
        $tooLong = self::databaseError('22001', 1406, "Data too long for column 'support_email' at row 1");
        $lost = self::databaseError('HY000', 2006, 'MySQL server has gone away');

        return [
            'refused value' => [$tooLong, 'code 22001, driver code 1406'],
            'lost connection, the same SQLSTATE as a timeout' => [$lost, 'code HY000, driver code 2006'],
            'wrapped with no cause' => [new DeadlockException('typed@v.example'), 'code , driver code '],
            // PDO throws this itself when a connect fails: the code is the driver's number and errorInfo is empty.
            'no connection' => [new PDOException('typed@v.example', 2002), 'code 2002, driver code '],
        ];
    }

    #[DataProvider('otherErrors')]
    public function test_any_other_database_error_stays_an_error_and_is_logged_without_the_address(PDOException $e, string $codes): void
    {
        // The debug error page prints source code and queries; production does not show it.
        config(['app.debug' => false]);
        $saves = $this->vendorSaves();
        $this->serviceThrows($e);
        $this->captureLogs();

        foreach ($saves as $name => [$method, $url, $input, $page]) {
            $this->logged = [];
            $this->$method($url, $input)->assertStatus(500)->assertDontSee(self::SENTENCE)->assertDontSee(self::ADDRESS_END);
            $this->assertCount(1, $this->logged, $name);
            $this->assertStringStartsWith("error A vendor save met a database error ({$codes})", $this->logged[0], $name);
            $this->assertStringNotContainsString(self::ADDRESS_END, $this->logged[0], $name);
            $this->get($page)->assertOk()->assertDontSee(self::SENTENCE);
        }
    }

    public function test_an_exception_that_is_not_from_the_database_passes_through(): void
    {
        $this->withoutExceptionHandling();
        $saves = $this->vendorSaves();
        $fault = new DomainException('Example fault');
        $this->serviceThrows($fault);

        foreach ($saves as $name => [$method, $url, $input]) {
            try {
                $this->$method($url, $input);
                $this->fail("{$name}: nothing was thrown");
            } catch (DomainException $e) {
                $this->assertSame($fault, $e, $name);
            }
        }
    }
}
