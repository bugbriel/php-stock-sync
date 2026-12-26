<?php
declare(strict_types=1);

use StockSync\CsvFeed;
use StockSync\StockSync;
use StockSync\UnsafePlan;

require __DIR__ . '/../src/autoload.php';

$options = getopt('', ['file:', 'supplier:', 'apply', 'max-zero:']);
$file = $options['file'] ?? null;
$supplier = filter_var($options['supplier'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$maxZero = filter_var($options['max-zero'] ?? 20, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
if (!is_string($file) || !is_int($supplier) || !is_int($maxZero)) {
    fwrite(STDERR, "Usage: php bin/sync.php --file=feed.csv --supplier=1 [--apply] [--max-zero=20]\n");
    exit(64);
}
$apply = isset($options['apply']);

try {
    $feed = CsvFeed::fromFile($file);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(
        getenv('DB_HOST') ?: '127.0.0.1',
        getenv('DB_USER') ?: 'root',
        getenv('DB_PASS') ?: '',
        getenv('DB_NAME') ?: 'stock',
        (int) (getenv('DB_PORT') ?: 3306),
    );
    $db->set_charset('utf8mb4');
    $plan = (new StockSync($db))->run($feed, $supplier, $apply, $maxZero);
} catch (UnsafePlan $e) {
    fwrite(STDERR, 'STOPPED: ' . $e->getMessage() . "\n");
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}

foreach ($feed->errors as $line => $reason) {
    fwrite(STDERR, "line $line skipped: $reason\n");
}
printf(
    "%s: %d new, %d changed, %d to zero, %d rows skipped\n",
    $apply ? 'APPLIED' : 'DRY RUN',
    count($plan->create),
    count($plan->update),
    count($plan->zero),
    count($feed->errors),
);
