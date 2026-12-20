<?php

declare(strict_types=1);

namespace KedaiMikro\Order;

use KedaiMikro\Common\Database\ConnectionFactory;
use KedaiMikro\Common\Http\CorrelationIdMiddleware;
use KedaiMikro\Common\Http\JsonErrorMiddleware;
use KedaiMikro\Common\Logging\JsonLogger;
use KedaiMikro\Common\Messaging\EventBus;
use KedaiMikro\Common\Messaging\EventBusFactory;
use KedaiMikro\Order\Application\HandleStockOutcome;
use KedaiMikro\Order\Application\PlaceOrder;
use KedaiMikro\Order\Domain\OrderRepository;
use KedaiMikro\Order\Domain\ProductCatalog;
use KedaiMikro\Order\Http\OrderController;
use KedaiMikro\Order\Infrastructure\HttpProductCatalog;
use PDO;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Factory\AppFactory;

/** Composition root for order-service. */
final class Kernel
{
    public const SERVICE = 'order-service';

    public function __construct(
        public readonly PDO $pdo,
        public readonly EventBus $bus,
        public readonly ProductCatalog $catalog,
        public readonly LoggerInterface $logger,
    ) {
    }

    public static function fromEnv(): self
    {
        $logger = JsonLogger::fromEnv(self::SERVICE);
        $pdo = ConnectionFactory::fromUrlWithRetry(getenv('DATABASE_URL') ?: 'sqlite:' . dirname(__DIR__) . '/var/orders.sqlite');
        $catalog = new HttpProductCatalog(getenv('PRODUCT_SERVICE_URL') ?: 'http://127.0.0.1:8081');

        return new self($pdo, EventBusFactory::fromEnv($logger), $catalog, $logger);
    }

    public function orders(): OrderRepository
    {
        return new OrderRepository($this->pdo);
    }

    public function http(): App
    {
        $app = AppFactory::create();
        $controller = new OrderController($this->pdo, $this->orders(), new PlaceOrder($this->orders(), $this->catalog, $this->bus, $this->logger));

        $app->get('/health', $controller->health(...));
        $app->get('/openapi.yaml', $controller->openApi(...));
        $app->get('/orders', $controller->index(...));
        $app->post('/orders', $controller->create(...));
        $app->get('/orders/{id}', $controller->show(...));

        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->add(new JsonErrorMiddleware($app->getResponseFactory(), $this->logger));
        $app->add(new CorrelationIdMiddleware($this->logger));

        return $app;
    }

    public function registerConsumers(): void
    {
        $this->bus->subscribe(self::SERVICE, ['stock.reserved', 'stock.failed'], new HandleStockOutcome($this->pdo, $this->orders(), $this->bus, $this->logger));
    }
}
