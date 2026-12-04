<?php

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Module 3 (Sales and Stock Adjustment): validation, stock checks and the
 * reliability / security helpers. The database is an in-memory SQLite copy of the few
 * columns these functions read, so MySQL does not need to be running.
 *
 * SQAP test cases covered here: TC3-01 (invalid quantity), TC3-03 (sale above stock),
 * TC3-04 (write-off note), TC3-05 (count variance remark), QAS3-01 (cross-location record),
 * REL-1 (rollback after a lost connection).
 */
final class Module3Test extends TestCase
{
    private const TODAY = '2026-12-04';
    private const SKUS  = [1 => 'LUB-001', 2 => 'LUB-002', 5 => 'LUB-005'];

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('CREATE TABLE products (product_id INTEGER PRIMARY KEY, sku TEXT, is_active INTEGER)');
        $this->pdo->exec(
            "INSERT INTO products VALUES (1, 'LUB-001', 1), (2, 'LUB-002', 1), (5, 'LUB-005', 1), (6, 'LUB-006', 0)"
        );
        $this->pdo->exec('CREATE TABLE sales (sale_id INTEGER PRIMARY KEY, location_id INTEGER)');
        $this->pdo->exec('CREATE TABLE stock_adjustments (adjustment_id INTEGER PRIMARY KEY, location_id INTEGER)');
        $this->pdo->exec('INSERT INTO sales VALUES (7, 1)');
        $this->pdo->exec('INSERT INTO stock_adjustments VALUES (3, 1)');
    }

    // ---------- small helpers ----------

    public function testUnitsTextUsesSingularForOne(): void
    {
        $this->assertSame('1 unit', units_text(1));
        $this->assertSame('0 units', units_text(0));
        $this->assertSame('24 units', units_text(24));
    }

    public function testInStrTrimsTextAndRejectsArrays(): void
    {
        $this->assertSame('3', in_str(' 3 '));
        $this->assertSame('', in_str(['3']));
        $this->assertSame('', in_str(null));
    }

    public function testSignedShowsPlusAndMinus(): void
    {
        $this->assertSame('+3', signed(3));
        $this->assertSame('-2', signed(-2));
        $this->assertSame('0', signed(0));
    }

    public function testStockTextSkipsUnchangedProducts(): void
    {
        $this->assertSame('LUB-001 +2, LUB-005 -5', stock_text([1 => 2, 2 => 0, 5 => -5], self::SKUS));
    }

    public function testDocCodePadsTheNumber(): void
    {
        $this->assertSame('SAL-007', doc_code('SAL', 7));
        $this->assertSame('ADJ-1234', doc_code('ADJ', 1234));
    }

    public function testPickFiltersKeepsOnlyKnownTextFilters(): void
    {
        $in = ['loc' => 'PHG', 'q' => '', 'evil' => 'x', 'tab' => ['adj'], 'type' => 'damaged'];
        $this->assertSame(['loc' => 'PHG', 'type' => 'damaged'], pick_filters($in));
    }

    // ---------- TC3-01: sale lines ----------

    public function testValidSaleLinesAreAccepted(): void
    {
        $rows = [
            ['product_id' => '1', 'qty' => '2'],
            ['product_id' => '', 'qty' => ''],          // blank line: ignored
            ['product_id' => '5', 'qty' => '3'],
        ];
        $this->assertSame([null, [1 => 2, 5 => 3]], validate_sale_lines($this->pdo, $rows));
    }

    public function testZeroQuantityIsRejectedWithTheSqapMessage(): void
    {
        // SQAP TC3-01: Rejected: "Quantity must be at least 1"
        foreach (['0', '-2', ''] as $qty) {
            [$err] = validate_sale_lines($this->pdo, [['product_id' => '5', 'qty' => $qty]]);
            $this->assertSame('Quantity must be at least 1 for LUB-005.', $err, "qty '$qty'");
        }
    }

    public function testDecimalAndTextQuantitiesAreRejected(): void
    {
        foreach (['1.5', 'abc', '1e3'] as $qty) {
            [$err] = validate_sale_lines($this->pdo, [['product_id' => '5', 'qty' => $qty]]);
            $this->assertSame('Quantity must be a whole number for LUB-005.', $err, "qty $qty");
        }
        [$err] = validate_sale_lines($this->pdo, [['product_id' => '5', 'qty' => '1000000']]);
        $this->assertSame('Quantity must be 999999 or less for LUB-005.', $err);
    }

    public function testQtyErrorAcceptsWholeNumbersFrom1(): void
    {
        $this->assertNull(qty_error('1'));
        $this->assertNull(qty_error('999999'));
        $this->assertSame('Quantity must be at least 1.', qty_error('0'));
    }

    public function testTheSameProductTwiceIsRejected(): void
    {
        $rows = [['product_id' => '1', 'qty' => '1'], ['product_id' => '1', 'qty' => '2']];
        [$err] = validate_sale_lines($this->pdo, $rows);
        $this->assertSame('LUB-001 appears twice. Combine it into one line.', $err);
    }

    public function testInactiveProductOnlyAllowedWhenAlreadyOnTheSale(): void
    {
        [$err] = validate_sale_lines($this->pdo, [['product_id' => '6', 'qty' => '1']]);
        $this->assertSame('Select a product on every line, or remove the empty line.', $err);
        $kept = validate_sale_lines($this->pdo, [['product_id' => '6', 'qty' => '1']], [6]);
        $this->assertSame([null, [6 => 1]], $kept);
    }

    public function testASaleNeedsAtLeastOneLine(): void
    {
        [$err] = validate_sale_lines($this->pdo, 'not an array');
        $this->assertSame('Add at least one product to the sale.', $err);
    }

    public function testSaleDateInTheFutureIsRejected(): void
    {
        $in = ['sale_date' => '2026-12-05', 'location_id' => '1', 'items' => [['product_id' => '1', 'qty' => '1']]];
        [$err] = validate_sale($this->pdo, $in, [1, 2], null, [], self::TODAY);
        $this->assertSame(['sale_date' => 'Sale date cannot be in the future.'], $err);
    }

    public function testStaffCannotChooseAnotherLocation(): void
    {
        // staff are only allowed their own location (2); the posted location is ignored
        $in = ['sale_date' => self::TODAY, 'location_id' => '1', 'items' => [['product_id' => '1', 'qty' => '1']]];
        [$err, $v] = validate_sale($this->pdo, $in, [2], null, [], self::TODAY);
        $this->assertSame([], $err);
        $this->assertSame(2, $v['location_id']);
    }

    public function testAdminMustPickAnExistingLocation(): void
    {
        $in = ['sale_date' => self::TODAY, 'location_id' => '9', 'items' => [['product_id' => '1', 'qty' => '1']]];
        [$err] = validate_sale($this->pdo, $in, [1, 2], null, [], self::TODAY);
        $this->assertSame(['location_id' => 'Select the location where the sale was made.'], $err);
    }

    // ---------- TC3-03: sale above stock ----------

    public function testSaleAboveStockNamesProductAndLocation(): void
    {
        $msg = check_sale_stock([5 => 24], [5 => 30], [], self::SKUS, 'Kota Bharu');
        $this->assertSame('Only 24 units of LUB-005 are in stock at Kota Bharu. Reduce the quantity.', $msg);
    }

    public function testSaleOfExactlyTheStockIsAllowed(): void
    {
        $this->assertNull(check_sale_stock([5 => 24], [5 => 24], [], self::SKUS, 'Kota Bharu'));
    }

    public function testEditCountsTheUnitsTheSaleAlreadyTook(): void
    {
        // 1 left on the shelf + 3 already on this sale = 4 available
        $this->assertNull(check_sale_stock([1 => 1], [1 => 4], [1 => 3], self::SKUS, 'Kuantan'));
        $msg = check_sale_stock([1 => 0], [1 => 2], [1 => 1], self::SKUS, 'Kuantan');
        $this->assertSame('Only 1 unit of LUB-001 is available at Kuantan. Reduce the quantity.', $msg);
    }

    // ---------- TC3-04: damaged / expired write-off ----------

    public function testWriteOffNeedsANote(): void
    {
        $in = ['location_id' => '1', 'adj_date' => self::TODAY, 'reason' => 'damaged', 'product_id' => '1',
               'qty' => '2'];
        [$err] = validate_writeoff($this->pdo, $in, [1, 2], self::TODAY);
        $this->assertSame(['note' => 'Enter a note explaining the damage or expiry.'], $err);
    }

    public function testWriteOffNoteLongerThan120IsRejected(): void
    {
        $in = ['location_id' => '1', 'adj_date' => self::TODAY, 'reason' => 'expired', 'product_id' => '1',
               'qty' => '2', 'note' => str_repeat('é', 121)];
        [$err] = validate_writeoff($this->pdo, $in, [1, 2], self::TODAY);
        $this->assertSame(['note' => 'The note must be 120 characters or less.'], $err);
    }

    public function testWriteOffRejectsCountAsReasonAndInactiveProduct(): void
    {
        $in = ['location_id' => '1', 'adj_date' => self::TODAY, 'reason' => 'count', 'product_id' => '6',
               'qty' => '0', 'note' => 'x'];
        [$err] = validate_writeoff($this->pdo, $in, [1, 2], self::TODAY);
        $this->assertSame(['reason', 'product_id', 'qty'], array_keys($err));
        $this->assertSame('Quantity must be at least 1.', $err['qty']);
    }

    public function testValidWriteOffIsCleaned(): void
    {
        $in = ['location_id' => '1', 'adj_date' => self::TODAY, 'reason' => 'damaged', 'product_id' => '5',
               'qty' => ' 2 ', 'note' => ' Leaking pack '];
        [$err, $v] = validate_writeoff($this->pdo, $in, [1, 2], self::TODAY);
        $this->assertSame([], $err);
        $this->assertSame(2, $v['qty']);
        $this->assertSame('LUB-005', $v['sku']);
        $this->assertSame('Leaking pack', $v['note']);
    }

    // ---------- TC3-05: physical count ----------

    public function testCountSkipsBlankProductsAndNeedsAtLeastOne(): void
    {
        $in = ['location_id' => '1', 'count_date' => self::TODAY, 'counts' => [1 => '', 2 => ' ']];
        [$err] = validate_count($this->pdo, $in, [1, 2], self::TODAY);
        $this->assertSame(['Enter the physical count for at least one product.'], $err['items']);
    }

    public function testCountMustBeAWholeNumber(): void
    {
        $in = ['location_id' => '1', 'count_date' => self::TODAY, 'counts' => [1 => '-1', 2 => '4']];
        [$err, $v] = validate_count($this->pdo, $in, [1, 2], self::TODAY);
        $this->assertSame(['Physical count for LUB-001 must be a whole number of 0 or more.'], $err['items']);
        $this->assertSame([1 => 'count'], $err['bad']);
        $this->assertArrayHasKey(2, $v['lines']);
    }

    public function testVarianceNeedsARemark(): void
    {
        $lines = [1 => ['count' => 8, 'sys' => 10, 'remark' => ''], 2 => ['count' => 5, 'sys' => 5, 'remark' => '']];
        [$msgs, $bad] = check_count_lines($lines, [1 => 10, 2 => 5], self::SKUS);
        $this->assertSame(['Explain the variance of -2 for LUB-001 in the remark.'], $msgs);
        $this->assertSame([1 => 'remark'], $bad);
    }

    public function testCountIsRefusedWhenStockChangedWhileCounting(): void
    {
        $lines = [5 => ['count' => 20, 'sys' => 24, 'remark' => 'two broken']];
        [$msgs, $bad] = check_count_lines($lines, [5 => 23], self::SKUS);
        $this->assertSame(
            ['The system balance of LUB-005 changed to 23 while you were counting. Check the count and confirm again.'],
            $msgs
        );
        $this->assertSame([5 => 'count'], $bad);
    }

    // ---------- QAS3-01 / SEC-1: another location's record ----------

    public function testChangedIdInAFormSaysNoLongerExistsAndIsLogged(): void
    {
        // SQAD SEC-1: a delete posted with another location's sale ID
        $log = $this->captureErrorLog(function () use (&$msg) {
            $staff = ['user_id' => 4, 'email' => 'staff@ktn', 'role' => 'staff', 'location_code' => 'KTN'];
            $msg = not_found_msg($this->pdo, $staff, 'sale', 7, 'delete');
        });
        $this->assertSame('That sale no longer exists.', $msg);
        $this->assertStringContainsString('IPTB-LSMS access denied: user 4 (staff@ktn, staff, location KTN)', $log);
        $this->assertStringContainsString('tried to delete SAL-007 of location 1', $log);
    }

    public function testSaleIdChangedInTheAddressIsAccessDeniedAndLogged(): void
    {
        // SQAP QAS3-01: "Access denied" shown; attempt logged
        $log = $this->captureErrorLog(function () use (&$msg) {
            $msg = not_found_msg($this->pdo, ['user_id' => 4], 'sale', 7, 'view', true);
        });
        $this->assertSame('Access denied: SAL-007 belongs to another location.', $msg);
        $this->assertStringContainsString('tried to view SAL-007 of location 1', $log);
    }

    public function testDeletedRecordSaysItNoLongerExists(): void
    {
        $this->assertSame('That sale no longer exists.', not_found_msg($this->pdo, [], 'sale', 99, 'edit'));
        $this->assertSame('That sale no longer exists.', not_found_msg($this->pdo, [], 'sale', 99, 'view', true));
        $this->assertSame('That adjustment no longer exists.', not_found_msg($this->pdo, [], 'adj', 99, 'delete'));
    }

    public function testLogLineCannotBeSplitWithLineBreaks(): void
    {
        $line = '';
        $this->captureErrorLog(function () use (&$line) {
            $line = log_denied(['user_id' => 4], "view location X\nIPTB-LSMS fake entry");
        });
        $this->assertStringNotContainsString("\n", $line);
        $this->assertStringContainsString('view location X?IPTB-LSMS fake entry', $line);
    }

    // ---------- REL-1: lost connection during a save ----------

    public function testRollbackQuietlyUndoesAnOpenTransaction(): void
    {
        $this->pdo->beginTransaction();
        $this->pdo->exec('DELETE FROM sales');
        rollback_quietly($this->pdo);
        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn());
    }

    public function testRollbackQuietlyWithoutTransactionDoesNothing(): void
    {
        rollback_quietly($this->pdo);
        $this->assertFalse($this->pdo->inTransaction());
    }

    public function testRollbackQuietlySurvivesADeadConnection(): void
    {
        // rollBack() on a lost MySQL connection throws "MySQL server has gone away"
        $dead = new class ('sqlite::memory:') extends PDO {
            public function inTransaction(): bool
            {
                return true;
            }

            public function rollBack(): bool
            {
                throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        };
        rollback_quietly($dead);           // must not throw
        $this->assertTrue(true);
    }

    public function testTriggerMessageOnlyForSignal45000(): void
    {
        $signal = new PDOException('x');
        $this->setException($signal, '45000', [null, null, 'Stock would drop below 0']);
        $this->assertSame('Stock would drop below 0', trigger_msg($signal, 'fallback'));

        $gone = new PDOException('gone');
        $this->setException($gone, 'HY000', ['HY000', 2006, 'MySQL server has gone away']);
        $this->assertNull(trigger_msg($gone, 'fallback'));
    }

    public function testFlattenFieldsKeepsTheTypedFormForTryAgain(): void
    {
        $post = [
            'action' => 'sale_create',
            'items'  => [['product_id' => '1', 'qty' => '2'], ['product_id' => '5', 'qty' => '3']],
            'evil'   => ['nested' => [1, 2]],     // not text: dropped
        ];
        $this->assertSame([
            'action'              => 'sale_create',
            'items[0][product_id]' => '1',
            'items[0][qty]'       => '2',
            'items[1][product_id]' => '5',
            'items[1][qty]'       => '3',
        ], flatten_fields($post));
    }

    public function testOldInputKeepsEveryTypedLine(): void
    {
        $post = ['action' => 'sale_create', 'sale_date' => self::TODAY, 'items' => [
            ['product_id' => '1', 'qty' => '2'],
            ['product_id' => '5', 'qty' => 'x'],
            ['product_id' => '2', 'qty' => '1'],
        ]];
        $old = old_input($post);
        $this->assertCount(3, $old['items']);
        $this->assertSame(['product_id' => '5', 'qty' => 'x'], $old['items'][1]);
    }

    // ---------- security headers ----------

    public function testCspNonceIsRandomBase64AndStableForOneResponse(): void
    {
        $n = csp_nonce();
        $this->assertSame($n, csp_nonce());
        $this->assertSame(16, strlen((string)base64_decode($n, true)));
    }

    // ---------- helpers for the tests ----------

    /** Run $fn with error_log() writing to a temporary file, and return what was written. */
    private function captureErrorLog(callable $fn): string
    {
        $file = tempnam(sys_get_temp_dir(), 'lsms');
        $before = ini_set('error_log', $file);
        try {
            $fn();
        } finally {
            ini_set('error_log', (string)$before);
        }
        $out = (string)file_get_contents($file);
        unlink($file);
        return $out;
    }

    private function setException(PDOException $ex, string $code, array $info): void
    {
        $prop = new ReflectionProperty(Exception::class, 'code');
        $prop->setValue($ex, $code);
        $ex->errorInfo = $info;
    }
}
