<?php

declare(strict_types=1);

// Usage: php bin/migrate.php

require __DIR__ . '/../vendor/autoload.php';

use KedaiMikro\Common\Database\Migrator;
use KedaiMikro\Order\Kernel;
use KedaiMikro\Order\Schema;

$kernel = Kernel::fromEnv();
Migrator::run($kernel->pdo, Schema::statements());
$kernel->logger->info('Migrations complete');
