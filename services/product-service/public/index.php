<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

\KedaiMikro\Product\Kernel::fromEnv()->http()->run();
