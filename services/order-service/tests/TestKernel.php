<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Tests;

use KedaiMikro\Common\Database\ConnectionFactory;
use KedaiMikro\Common\Database\Migrator;
use KedaiMikro\Common\Messaging\InMemoryEventBus;
use KedaiMikro\Order\Domain\CatalogProduct;
use KedaiMikro\Order\Infrastructure\InMemoryProductCatalog;
use KedaiMikro\Order\Kernel;
use KedaiMikro\Order\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;

trait TestKernel
{
    protected const KOPI = '11111111-1111-4111-8111-111111111111';
    protected const DODOL = '22222222-2222-4222-8222-222222222222';

    protected Kernel $kernel;
    protected InMemoryEventBus $bus;

    protected function bootKernel(): void
    {
        $pdo = ConnectionFactory::fromUrl('sqlite::memory:');
        Migrator::run($pdo, Schema::statements());
        $catalog = (new InMemoryProductCatalog())
            ->add(new CatalogProduct(self::KOPI, 'Kopi Kampung 250g', 1890, 'MYR'))
            ->add(new CatalogProduct(self::DODOL, 'Dodol Durian 500g', 3500, 'MYR'));
        $this->bus = new InMemoryEventBus();
        $this->kernel = new Kernel($pdo, $this->bus, $catalog, new NullLogger());
    }

    /** @param array<string, mixed>|null $json */
    protected function request(string $method, string $uri, ?array $json = null, array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $uri);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($json !== null) {
            $request->getBody()->write(json_encode($json, JSON_THROW_ON_ERROR));
            $request = $request->withHeader('Content-Type', 'application/json');
        }
        if (str_contains($uri, '?')) {
            parse_str(parse_url($uri, PHP_URL_QUERY) ?: '', $query);
            $request = $request->withQueryParams($query);
        }

        return $this->kernel->http()->handle($request);
    }

    /** @return array<string, mixed> */
    protected function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    protected function validOrder(int $kopi = 2, int $dodol = 1): array
    {
        return [
            'customer' => ['name' => 'Aisyah Rahman', 'email' => 'Aisyah@Example.com'],
            'items' => [
                ['productId' => self::KOPI, 'quantity' => $kopi],
                ['productId' => self::DODOL, 'quantity' => $dodol],
            ],
        ];
    }
}
