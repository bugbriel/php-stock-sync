<?php
declare(strict_types=1);

namespace StockSync;

/**
 * Reads a supplier CSV with the columns sku, quantity and price, in any order.
 * Bad rows are reported with their line number; they never stop the good ones.
 */
final class CsvFeed
{
    private const COLUMNS = ['sku', 'quantity', 'price'];

    /** @var array<string, StockItem> */
    public array $items = [];

    /** @var array<int, string> line number => reason */
    public array $errors = [];

    /** SKUs that appear in the file, including the ones on rejected rows. @var array<string, true> */
    public array $seen = [];

    public static function fromFile(string $path): self
    {
        $handle = is_file($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new \RuntimeException("Cannot open feed: $path");
        }
        try {
            return self::fromStream($handle);
        } finally {
            fclose($handle);
        }
    }

    /** @param resource $handle */
    public static function fromStream($handle): self
    {
        $feed = new self();
        $header = fgetcsv($handle, null, ',', '"', '');
        if (!is_array($header) || $header === [null]) {
            throw new \RuntimeException('The feed is empty.');
        }
        // Excel adds a BOM, which would otherwise hide the first column.
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $header = array_map(static fn ($name) => strtolower(trim((string) $name)), $header);
        $missing = array_diff(self::COLUMNS, $header);
        if ($missing !== []) {
            throw new \RuntimeException('Missing columns: ' . implode(', ', $missing));
        }

        $line = 1;
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== count($header)) {
                $feed->errors[$line] = 'wrong number of columns';
                // The SKU may still be readable. If it is, the item must not be treated as missing.
                $sku = self::sku((string) ($row[array_search('sku', $header, true)] ?? ''));
                if ($sku !== null) {
                    $feed->seen[$sku] = true;
                }
                continue;
            }
            $feed->addRow($line, array_combine($header, $row));
        }
        return $feed;
    }

    /** @param array<string, ?string> $row */
    private function addRow(int $line, array $row): void
    {
        $sku = self::sku((string) $row['sku']);
        if ($sku === null) {
            $this->errors[$line] = 'invalid SKU';
            return;
        }
        if (isset($this->seen[$sku])) {
            // Which of the two is right? Nobody knows, so neither is used.
            unset($this->items[$sku]);
            $this->errors[$line] = "duplicate SKU $sku";
            return;
        }
        $this->seen[$sku] = true;

        $quantity = trim((string) $row['quantity']);
        if (preg_match('/^\d{1,7}$/', $quantity) !== 1) {
            $this->errors[$line] = "invalid quantity for $sku";
            return;
        }
        $cents = self::cents(trim((string) $row['price']));
        if ($cents === null) {
            $this->errors[$line] = "invalid price for $sku";
            return;
        }
        $this->items[$sku] = new StockItem($sku, (int) $quantity, $cents);
    }

    private static function sku(string $value): ?string
    {
        $value = strtoupper(trim($value));
        return preg_match('~^[A-Z0-9][A-Z0-9._/+=-]{0,63}$~', $value) === 1 ? $value : null;
    }

    /** Money is kept in whole cents: (int) (19.99 * 100) is 1998 in PHP. */
    private static function cents(string $value): ?int
    {
        if (preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/', $value, $m) !== 1) {
            return null;
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }
}
