<?php
declare(strict_types=1);

use StockSync\CsvFeed;
use StockSync\StockItem;
use StockSync\StockSync;
use StockSync\SyncPlan;
use StockSync\UnsafePlan;

require __DIR__ . '/../src/autoload.php';

$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    echo $ok ? '  ok    ' : '  FAIL  ', $name, "\n";
    $failed += $ok ? 0 : 1;
}
function feed(string $csv): CsvFeed
{
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $csv);
    rewind($stream);
    return CsvFeed::fromStream($stream);
}
function throws(string $class, callable $action): bool
{
    try {
        $action();
    } catch (Throwable $e) {
        return $e instanceof $class;
    }
    return false;
}

echo "Feed\n";
$f = feed("\xEF\xBB\xBFPrice,SKU,Quantity\n19.99,abc-1,5\n7.5,abc-2,0\n12,abc-3,1\n");
check('columns in any order, with BOM', count($f->items) === 3 && $f->errors === []);
check('prices are exact cents', [$f->items['ABC-1']->priceCents, $f->items['ABC-2']->priceCents, $f->items['ABC-3']->priceCents] === [1999, 750, 1200]);
$f = feed("sku,quantity,price\nA,-1,5\nB,2,free\n,1,1\nC,1\nD,4,9.99\n");
check('bad rows are reported by line', array_keys($f->errors) === [2, 3, 4, 5]);
check('good rows survive bad ones', array_keys($f->items) === ['D']);
$f = feed("sku,quantity,price\nA,1,5\na,9,5\nA,2,5\n");
check('a duplicated SKU is not used at all', $f->items === [] && count($f->errors) === 2);
check('a missing column is an error', throws(RuntimeException::class, fn () => feed("sku,price\nA,1\n")));
check('an empty file is an error', throws(RuntimeException::class, fn () => feed('')));

echo "Plan\n";
$now = ['A' => new StockItem('A', 5, 100), 'B' => new StockItem('B', 5, 100), 'C' => new StockItem('C', 0, 100)];
$p = SyncPlan::build(feed("sku,quantity,price\nA,5,1.00\nD,1,2.00\n"), $now);
check('new item created, unchanged item left alone', count($p->create) === 1 && $p->update === []);
check('missing item goes to zero, sold-out item does not', count($p->zero) === 1 && $p->zero[0]->sku === 'B');
$p = SyncPlan::build(feed("sku,quantity,price\nA,5,1.00\nB,oops,1.00\n"), $now);
check('an item on a rejected row is not zeroed', $p->zero === []);
$p = SyncPlan::build(feed("sku,quantity,price\nA,5,1.00\nB,5\n"), $now);
check('nor one on a row with missing columns', $p->zero === []);
$p = SyncPlan::build(feed("sku,quantity,price\nA,5,1.00\n"), $now);
check('too many zeros stops the run', throws(UnsafePlan::class, fn () => $p->assertSafe(20)));
$numeric = SyncPlan::build(feed("sku,quantity,price\n12345,5,1.00\n"), ['12345' => new StockItem('12345', 5, 100)]);
check('an all-digit SKU matches itself', $numeric->isEmpty());

if (getenv('DB_HOST') === false) {
    echo "Database: skipped, DB_HOST is not set\n";
} else {
    echo "Database\n";
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(getenv('DB_HOST'), getenv('DB_USER') ?: 'root', getenv('DB_PASS') ?: '', getenv('DB_NAME') ?: 'stock_test', (int) (getenv('DB_PORT') ?: 3306));
    $db->query('DROP TABLE IF EXISTS stock');
    $db->query(file_get_contents(__DIR__ . '/../schema.sql'));
    $rows = static fn () => $db->query('SELECT supplier_id, sku, quantity, price_cents FROM stock ORDER BY supplier_id, sku')->fetch_all();
    $sync = new StockSync($db);
    $first = feed("sku,quantity,price\nA,5,19.99\nB,2,5\nC,1,5\n12345,3,8\n");

    $sync->run($first, 1, false);
    check('dry run writes nothing', $rows() === []);
    $sync->run($first, 1, true);
    $sync->run($first, 2, true);
    check('apply writes every item', count($rows()) === 8);
    check('running it twice changes nothing', $sync->run($first, 1, true)->isEmpty());
    $before = $rows();
    check('a truncated feed is refused', throws(UnsafePlan::class, fn () => $sync->run(feed("sku,quantity,price\nA,9,1\n"), 1, true)));
    check('and leaves the table untouched', $rows() === $before);

    // Make the database reject the second write, after the first one has gone through.
    $db->query("CREATE TRIGGER boom BEFORE INSERT ON stock FOR EACH ROW BEGIN IF NEW.sku = 'BOOM' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'boom'; END IF; END");
    $broken = feed("sku,quantity,price\nNEW-1,1,1\nBOOM,1,1\nA,5,19.99\nB,2,5\nC,1,5\n12345,3,8\n");
    check('a database error is reported', throws(mysqli_sql_exception::class, fn () => $sync->run($broken, 1, true)));
    check('and rolls back the whole run', $rows() === $before);
    $db->query('DROP TRIGGER boom');

    $sync->run(feed("sku,quantity,price\nA,4,19.99\nB,2,5\nC,1,5\n"), 1, true, 25);
    check('missing item set to zero, other supplier untouched', array_slice($rows(), 4) === array_slice($before, 4) && $rows()[0][2] === '0');
}

echo $failed === 0 ? "\nAll passed\n" : "\n$failed failed\n";
exit($failed === 0 ? 0 : 1);
