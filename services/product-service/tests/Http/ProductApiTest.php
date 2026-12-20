<?php

declare(strict_types=1);

namespace KedaiMikro\Product\Tests\Http;

use KedaiMikro\Product\Seeder;
use KedaiMikro\Product\Tests\TestKernel;
use PHPUnit\Framework\TestCase;

final class ProductApiTest extends TestCase
{
    use TestKernel;

    protected function setUp(): void
    {
        $this->bootKernel();
    }

    public function testHealth(): void
    {
        $response = $this->request('GET', '/health');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok', $this->json($response)['status']);
    }

    public function testCreateAndFetchProduct(): void
    {
        $created = $this->request('POST', '/products', [
            'sku' => 'kopi-1kg', 'name' => 'Kopi Kampung 1kg', 'description' => 'Bulk pack', 'priceCents' => 6200, 'stock' => 10,
        ]);

        self::assertSame(201, $created->getStatusCode());
        $product = $this->json($created);
        self::assertSame('KOPI-1KG', $product['sku']);
        self::assertSame('/products/' . $product['id'], $created->getHeaderLine('Location'));

        $fetched = $this->request('GET', '/products/' . $product['id']);
        self::assertSame(200, $fetched->getStatusCode());
        self::assertSame(6200, $this->json($fetched)['priceCents']);
    }

    public function testValidationErrorsAreReturnedPerField(): void
    {
        $response = $this->request('POST', '/products', ['sku' => '!', 'name' => '', 'priceCents' => '12', 'stock' => -1]);

        self::assertSame(422, $response->getStatusCode());
        $body = $this->json($response);
        self::assertSame('validation_failed', $body['error']);
        self::assertSame(['sku', 'name', 'priceCents', 'stock'], array_keys($body['errors']));
    }

    public function testDuplicateSkuIsRejected(): void
    {
        $payload = ['sku' => 'TEH', 'name' => 'Teh', 'priceCents' => 100, 'stock' => 1];
        $this->request('POST', '/products', $payload);
        $response = $this->request('POST', '/products', $payload);

        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('sku', $this->json($response)['errors']);
    }

    public function testListAndRestock(): void
    {
        Seeder::run($this->kernel->products());
        $list = $this->json($this->request('GET', '/products'))['data'];
        self::assertCount(6, $list);

        $honey = array_values(array_filter($list, static fn ($p) => $p['sku'] === 'MADU-KELULUT'))[0];
        self::assertFalse($honey['inStock']);

        $restocked = $this->request('POST', "/products/{$honey['id']}/restock", ['quantity' => 5]);
        self::assertSame(200, $restocked->getStatusCode());
        self::assertSame(5, $this->json($restocked)['stock']);
    }

    public function testUnknownProductAndRouteReturnJson404(): void
    {
        self::assertSame('not_found', $this->json($this->request('GET', '/products/nope'))['error']);
        $response = $this->request('GET', '/does-not-exist');
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
    }

    public function testCorrelationIdIsEchoedOrGenerated(): void
    {
        $echoed = $this->request('GET', '/health', null, ['X-Correlation-Id' => 'abc-123']);
        self::assertSame('abc-123', $echoed->getHeaderLine('X-Correlation-Id'));

        $generated = $this->request('GET', '/health');
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $generated->getHeaderLine('X-Correlation-Id'));
    }

    public function testInvalidJsonBodyIsRejected(): void
    {
        $response = $this->request('POST', '/products', null, ['Content-Type' => 'application/json']);
        self::assertContains($response->getStatusCode(), [400, 422]);
    }
}
