<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'StockSync\\')) {
        require __DIR__ . '/' . substr($class, 10) . '.php';
    }
});
