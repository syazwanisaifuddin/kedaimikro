<?php

declare(strict_types=1);

// Long-running event consumer: php bin/worker.php

require __DIR__ . '/../vendor/autoload.php';

use KedaiMikro\Order\Kernel;

$kernel = Kernel::fromEnv();
$kernel->registerConsumers();

$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop) { $stop = true; });
    pcntl_signal(SIGINT, static function () use (&$stop) { $stop = true; });
}

$kernel->logger->info('Worker started', ['queue' => Kernel::SERVICE, 'bindings' => ['stock.reserved', 'stock.failed']]);
$kernel->bus->consume(static fn (): bool => $stop);
$kernel->logger->info('Worker stopped');
