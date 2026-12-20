<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

\KedaiMikro\Order\Kernel::fromEnv()->http()->run();
