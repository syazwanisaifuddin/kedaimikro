<?php

declare(strict_types=1);

// Usage: php bin/migrate.php [--seed]

require __DIR__ . '/../vendor/autoload.php';

use KedaiMikro\Common\Database\Migrator;
use KedaiMikro\Product\Kernel;
use KedaiMikro\Product\Schema;
use KedaiMikro\Product\Seeder;

$kernel = Kernel::fromEnv();
Migrator::run($kernel->pdo, Schema::statements());
$kernel->logger->info('Migrations complete');

if (in_array('--seed', $argv, true)) {
    $count = Seeder::run($kernel->products());
    $kernel->logger->info('Seeding complete', ['inserted' => $count]);
}
