<?php

declare(strict_types=1);

namespace KedaiMikro\Product\Tests;

use KedaiMikro\Common\Database\ConnectionFactory;
use KedaiMikro\Common\Database\Migrator;
use KedaiMikro\Common\Messaging\InMemoryEventBus;
use KedaiMikro\Product\Kernel;
use KedaiMikro\Product\Schema;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Builds a fully wired service on an in-memory SQLite database and in-memory event bus. */
trait TestKernel
{
    protected Kernel $kernel;
    protected InMemoryEventBus $bus;

    protected function bootKernel(): void
    {
        $pdo = ConnectionFactory::fromUrl('sqlite::memory:');
        Migrator::run($pdo, Schema::statements());
        $this->bus = new InMemoryEventBus();
        $this->kernel = new Kernel($pdo, $this->bus, new NullLogger());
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

        return $this->kernel->http()->handle($request);
    }

    /** @return array<string, mixed> */
    protected function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
