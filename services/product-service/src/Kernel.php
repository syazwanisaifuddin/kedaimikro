<?php

declare(strict_types=1);

namespace KedaiMikro\Product;

use KedaiMikro\Common\Database\ConnectionFactory;
use KedaiMikro\Common\Http\CorrelationIdMiddleware;
use KedaiMikro\Common\Http\JsonErrorMiddleware;
use KedaiMikro\Common\Logging\JsonLogger;
use KedaiMikro\Common\Messaging\EventBus;
use KedaiMikro\Common\Messaging\EventBusFactory;
use KedaiMikro\Product\Application\ReserveStockForOrder;
use KedaiMikro\Product\Domain\ProductRepository;
use KedaiMikro\Product\Http\ProductController;
use PDO;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Factory\AppFactory;

/** Composition root: wires dependencies explicitly (no magic container needed at this size). */
final class Kernel
{
    public const SERVICE = 'product-service';

    public function __construct(
        public readonly PDO $pdo,
        public readonly EventBus $bus,
        public readonly LoggerInterface $logger,
    ) {
    }

    public static function fromEnv(): self
    {
        $logger = JsonLogger::fromEnv(self::SERVICE);
        $pdo = ConnectionFactory::fromUrlWithRetry(getenv('DATABASE_URL') ?: 'sqlite:' . dirname(__DIR__) . '/var/products.sqlite');

        return new self($pdo, EventBusFactory::fromEnv($logger), $logger);
    }

    public function products(): ProductRepository
    {
        return new ProductRepository($this->pdo);
    }

    public function http(): App
    {
        $app = AppFactory::create();
        $controller = new ProductController($this->pdo, $this->products());

        $app->get('/health', $controller->health(...));
        $app->get('/openapi.yaml', $controller->openApi(...));
        $app->get('/products', $controller->index(...));
        $app->post('/products', $controller->create(...));
        $app->get('/products/{id}', $controller->show(...));
        $app->post('/products/{id}/restock', $controller->restock(...));

        // Slim runs middleware last-in-first-out: correlation id → errors → routing → body parsing.
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->add(new JsonErrorMiddleware($app->getResponseFactory(), $this->logger));
        $app->add(new CorrelationIdMiddleware($this->logger));

        return $app;
    }

    /** Register event consumers on the bus (used by bin/worker.php and tests). */
    public function registerConsumers(): void
    {
        $this->bus->subscribe(self::SERVICE, ['order.created'], new ReserveStockForOrder($this->pdo, $this->products(), $this->bus, $this->logger));
    }
}
