<?php
declare(strict_types=1);

namespace StockSync;

use mysqli;

final class StockSync
{
    public function __construct(private readonly mysqli $db)
    {
    }

    /** Reads, compares and writes in one transaction. Any error leaves the table as it was. */
    public function run(CsvFeed $feed, int $supplierId, bool $apply, int $maxZeroPercent = 20): SyncPlan
    {
        $this->db->begin_transaction();
        try {
            $plan = SyncPlan::build($feed, $this->current($supplierId, $apply));
            if ($apply) {
                $plan->assertSafe($maxZeroPercent);
                $this->save($supplierId, [...$plan->create, ...$plan->update, ...$plan->zero]);
            }
            $this->db->commit();
            return $plan;
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /** @return array<string, StockItem> */
    private function current(int $supplierId, bool $lock): array
    {
        // The lock keeps a sale from changing a row between the comparison and the write.
        $sql = 'SELECT sku, quantity, price_cents FROM stock WHERE supplier_id = ?' . ($lock ? ' FOR UPDATE' : '');
        $query = $this->db->prepare($sql);
        $query->bind_param('i', $supplierId);
        $query->execute();
        $items = [];
        foreach ($query->get_result() as $row) {
            $items[$row['sku']] = new StockItem($row['sku'], (int) $row['quantity'], (int) $row['price_cents']);
        }
        return $items;
    }

    /** @param list<StockItem> $items */
    private function save(int $supplierId, array $items): void
    {
        $query = $this->db->prepare(
            'INSERT INTO stock (supplier_id, sku, quantity, price_cents) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE quantity = VALUES(quantity), price_cents = VALUES(price_cents)'
        );
        foreach ($items as $item) {
            [$sku, $quantity, $cents] = [$item->sku, $item->quantity, $item->priceCents];
            $query->bind_param('isii', $supplierId, $sku, $quantity, $cents);
            $query->execute();
        }
    }
}
