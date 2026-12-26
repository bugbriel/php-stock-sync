<?php
declare(strict_types=1);

namespace StockSync;

/** Works out what has to change. It touches no database, so it is easy to test. */
final class SyncPlan
{
    /**
     * @param list<StockItem> $create
     * @param list<StockItem> $update
     * @param list<StockItem> $zero   in the database with stock, but gone from the feed
     */
    private function __construct(
        public readonly array $create,
        public readonly array $update,
        public readonly array $zero,
        public readonly int $inStock,
    ) {
    }

    /** @param array<string, StockItem> $current */
    public static function build(CsvFeed $feed, array $current): self
    {
        $create = $update = $zero = [];
        foreach ($feed->items as $sku => $item) {
            $old = $current[$sku] ?? null;
            if ($old === null) {
                $create[] = $item;
            } elseif (!$old->equals($item)) {
                $update[] = $item;
            }
        }
        $inStock = 0;
        foreach ($current as $sku => $old) {
            if ($old->quantity === 0) {
                continue;
            }
            $inStock++;
            if (!isset($feed->seen[$sku])) {
                $zero[] = new StockItem($old->sku, 0, $old->priceCents);
            }
        }
        return new self($create, $update, $zero, $inStock);
    }

    public function isEmpty(): bool
    {
        return $this->create === [] && $this->update === [] && $this->zero === [];
    }

    /** A file cut in half looks like hundreds of sold-out items. Stop before believing it. */
    public function assertSafe(int $maxZeroPercent): void
    {
        $count = count($this->zero);
        if ($count > 0 && $count * 100 > $this->inStock * $maxZeroPercent) {
            throw new UnsafePlan(sprintf(
                '%d of %d items in stock would drop to zero (limit %d%%). Is the feed complete?',
                $count,
                $this->inStock,
                $maxZeroPercent,
            ));
        }
    }
}
