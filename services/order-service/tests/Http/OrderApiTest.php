<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Tests\Http;

use KedaiMikro\Common\Messaging\Event;
use KedaiMikro\Order\Tests\TestKernel;
use PHPUnit\Framework\TestCase;

final class OrderApiTest extends TestCase
{
    use TestKernel;

    protected function setUp(): void
    {
        $this->bootKernel();
    }

    public function testHealth(): void
    {
        self::assertSame('ok', $this->json($this->request('GET', '/health'))['status']);
    }

    public function testCreateOrderReturns202WithPendingStatusAndPriceSnapshot(): void
    {
        $response = $this->request('POST', '/orders', $this->validOrder(), ['X-Correlation-Id' => 'req-42']);

        self::assertSame(202, $response->getStatusCode());
        $order = $this->json($response);
        self::assertSame('PENDING', $order['status']);
        self::assertSame(7280, $order['totalCents']);
        self::assertSame('Kopi Kampung 250g', $order['items'][0]['name']);
        self::assertSame('/orders/' . $order['id'], $response->getHeaderLine('Location'));
        self::assertSame('req-42', $this->bus->publishedOfType('order.created')[0]->correlationId);
    }

    public function testDuplicateLinesAreMerged(): void
    {
        $payload = $this->validOrder();
        $payload['items'] = [['productId' => self::KOPI, 'quantity' => 1], ['productId' => self::KOPI, 'quantity' => 2]];
        $order = $this->json($this->request('POST', '/orders', $payload));

        self::assertCount(1, $order['items']);
        self::assertSame(3, $order['items'][0]['quantity']);
    }

    public function testValidationErrors(): void
    {
        $response = $this->request('POST', '/orders', [
            'customer' => ['name' => '', 'email' => 'not-an-email'],
            'items' => [['productId' => self::KOPI, 'quantity' => 0]],
        ]);

        self::assertSame(422, $response->getStatusCode());
        $errors = $this->json($response)['errors'];
        self::assertArrayHasKey('customer.name', $errors);
        self::assertArrayHasKey('customer.email', $errors);
        self::assertArrayHasKey('items.0.quantity', $errors);
        self::assertCount(0, $this->bus->published, 'nothing is published for invalid orders');
    }

    public function testUnknownProductIsRejected(): void
    {
        $payload = $this->validOrder();
        $payload['items'] = [['productId' => 'does-not-exist', 'quantity' => 1]];
        $response = $this->request('POST', '/orders', $payload);

        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('items.does-not-exist', $this->json($response)['errors']);
    }

    public function testEmptyItemsRejected(): void
    {
        $payload = $this->validOrder();
        $payload['items'] = [];

        self::assertSame(422, $this->request('POST', '/orders', $payload)->getStatusCode());
    }

    public function testListAndShowReflectSagaOutcome(): void
    {
        $this->kernel->registerConsumers();
        $first = $this->json($this->request('POST', '/orders', $this->validOrder()));
        $second = $this->json($this->request('POST', '/orders', $this->validOrder(1, 1)));

        $this->bus->publish(Event::create('stock.reserved', ['orderId' => $first['id']], 'product-service'));
        $this->bus->publish(Event::create('stock.failed', ['orderId' => $second['id'], 'reason' => 'Sold out'], 'product-service'));
        $this->bus->consume();

        self::assertSame('CONFIRMED', $this->json($this->request('GET', '/orders/' . $first['id']))['status']);
        $cancelled = $this->json($this->request('GET', '/orders/' . $second['id']));
        self::assertSame('CANCELLED', $cancelled['status']);
        self::assertSame('Sold out', $cancelled['cancelReason']);

        $list = $this->json($this->request('GET', '/orders?limit=10'))['data'];
        self::assertCount(2, $list);
    }

    public function testUnknownOrderIs404(): void
    {
        $response = $this->request('GET', '/orders/unknown');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('not_found', $this->json($response)['error']);
    }
}
