# php-stock-sync

Updates a stock table from a supplier's CSV file. Plain PHP 8.2+ and mysqli, no framework and no dependencies.

```
mysql stock < schema.sql
php bin/sync.php --file=examples/feed.csv --supplier=1           # shows what would change
php bin/sync.php --file=examples/feed.csv --supplier=1 --apply   # writes it
```

The connection comes from `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME` and `DB_PORT`.

## How it protects your data

- **Dry run by default.** Nothing is written without `--apply`.
- **All or nothing.** The comparison and the writes share one transaction, with the rows locked.
- **Truncated files are refused.** If more than 20% of the items in stock would drop to zero, it stops. Change the limit with `--max-zero`.
- **A bad row is not a missing item.** Rows with errors are skipped and listed by line number, and the item keeps its stock.
- **Duplicated SKUs are skipped.** The file does not say which row is right, so neither is used.
- **Prices are whole cents**, never floats.

## Tests

```
php tests/run.php
```

Without `DB_HOST` it runs the feed and plan tests. With it, it also tests the writes, the rollback and the refusal of a truncated file. **It drops and recreates the `stock` table, so point it at an empty test database.** GitHub Actions runs everything on MariaDB 11.4 with PHP 8.2 and 8.4.

Exit codes: `0` done, `1` error, `2` stopped by the safety limit, `64` wrong arguments.
