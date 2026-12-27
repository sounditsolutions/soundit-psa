<?php

namespace Tests\Feature\Vendors;

use App\Services\Vendors\VendorService;
use DomainException;
use Exception;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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
            'deadlock from the commit, which Laravel does not wrap in a QueryException' => [$deadlock->getPrevious(), 1213],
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
        $changed = self::databaseError('HY000', 1020, "Record has changed since last read in table 'vendors'");
        $tableFull = self::databaseError('HY000', 1206, 'The total number of locks exceeds the lock table size');
        $duplicate = self::databaseError('23000', 1062, "Duplicate entry 'typed@v.example' for key 'vendors_example_unique'");
        $lost = self::databaseError('HY000', 2006, 'MySQL server has gone away');

        return [
            'refused value' => [$tooLong, 'code 22001, driver code 1406'],
            'record changed, the same SQLSTATE as a timeout' => [$changed, 'code HY000, driver code 1020'],
            'record changed in a nested transaction' => [self::nested($changed), 'code HY000, driver code 1020'],
            'lock table full, a code between the two' => [$tableFull, 'code HY000, driver code 1206'],
            'duplicate key' => [$duplicate, 'code 23000, driver code 1062'],
            'lost connection, the same SQLSTATE as a timeout' => [$lost, 'code HY000, driver code 2006'],
            'wrapped with no cause' => [new DeadlockException('typed@v.example'), 'code , driver code '],
            'the driver number as the code and no errorInfo' => [new PDOException('typed@v.example', 2002), 'code 2002, driver code '],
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
            $this->post($url, $this->asPosted($method, $input))->assertStatus(500)->assertDontSee(self::SENTENCE)->assertDontSee(self::ADDRESS_END);
            $this->assertSessionKeepsNoAddress($name, null);
            $this->assertCount(1, $this->logged, $name);
            $this->assertStringStartsWith("error A vendor save met a database error ({$codes}). userId=", $this->logged[0], $name);
            $this->assertStringNotContainsString(self::ADDRESS_END, $this->logged[0], $name);
            $this->get($page)->assertOk()->assertDontSee(self::SENTENCE);
        }
    }

    /** @return array<string, array{0: Exception}> */
    public static function otherFaults(): array
    {
        return ['a logic fault' => [new DomainException('Example fault')], 'a runtime fault' => [new RuntimeException('Example fault')]];
    }

    #[DataProvider('otherFaults')]
    public function test_an_exception_that_is_not_from_the_database_passes_through(Exception $fault): void
    {
        $this->withoutExceptionHandling();
        $saves = $this->vendorSaves();
        $this->serviceThrows($fault);

        foreach ($saves as $name => [$method, $url, $input]) {
            try {
                $this->$method($url, $input);
                $thrown = null;
            } catch (Exception $e) {
                $thrown = $e;
            }
            $this->assertSame($fault, $thrown, $name);
        }
    }
}
