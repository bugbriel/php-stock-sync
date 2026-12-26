<?php
declare(strict_types=1);

namespace StockSync;

final class StockItem
{
    public function __construct(
        public readonly string $sku,
        public readonly int $quantity,
        public readonly int $priceCents,
    ) {
    }

    public function equals(self $other): bool
    {
        return $this->sku === $other->sku
            && $this->quantity === $other->quantity
            && $this->priceCents === $other->priceCents;
    }
}
