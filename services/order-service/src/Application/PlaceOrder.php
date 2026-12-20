<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Application;

use KedaiMikro\Common\Messaging\Event;
use KedaiMikro\Common\Messaging\EventBus;
use KedaiMikro\Common\Validation\Validator;
use KedaiMikro\Order\Domain\Order;
use KedaiMikro\Order\Domain\OrderItem;
use KedaiMikro\Order\Domain\OrderRepository;
use KedaiMikro\Order\Domain\ProductCatalog;
use Psr\Log\LoggerInterface;

/**
 * Use case: validate the request, snapshot prices, persist a PENDING order
 * and publish `order.created` to start the stock-reservation saga.
 */
final class PlaceOrder
{
    public const SOURCE = 'order-service';
    private const MAX_LINES = 20;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ProductCatalog $catalog,
        private readonly EventBus $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @param array<string, mixed> $input */
    public function __invoke(array $input): Order
    {
        $customer = is_array($input['customer'] ?? null) ? $input['customer'] : [];
        $name = $customer['name'] ?? null;
        $email = $customer['email'] ?? null;

        $validator = Validator::make($input);
        if (!is_string($name) || mb_strlen(trim($name)) < 2 || mb_strlen(trim($name)) > 120) {
            $validator->fail('customer.name', 'is required (2-120 characters)');
        }
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $validator->fail('customer.email', 'must be a valid email address');
        }

        $quantities = $this->collectQuantities($input['items'] ?? null, $validator);
        $validator->validate();

        $items = [];
        foreach ($quantities as $productId => $quantity) {
            $product = $this->catalog->find((string) $productId);
            if ($product === null) {
                $validator->fail("items.{$productId}", 'refers to an unknown product');
                continue;
            }
            $items[] = new OrderItem($product->id, $product->name, $product->priceCents, $quantity);
        }
        $validator->validate();

        $order = Order::place($name, $email, $items);
        $this->orders->add($order);

        $this->bus->publish(Event::create('order.created', [
            'orderId' => $order->id,
            'customer' => ['name' => $order->customerName, 'email' => $order->customerEmail],
            'items' => array_map(static fn (OrderItem $i) => ['productId' => $i->productId, 'quantity' => $i->quantity], $order->items),
            'totalCents' => $order->totalCents(),
            'currency' => $order->currency,
        ], self::SOURCE));
        $this->logger->info('Order placed', ['orderId' => $order->id, 'totalCents' => $order->totalCents()]);

        return $order;
    }

    /** @return array<string, int> productId => quantity (duplicate lines are merged) */
    private function collectQuantities(mixed $items, Validator $validator): array
    {
        if (!is_array($items) || $items === [] || !array_is_list($items)) {
            $validator->fail('items', 'must be a non-empty list');

            return [];
        }
        if (count($items) > self::MAX_LINES) {
            $validator->fail('items', sprintf('may contain at most %d lines', self::MAX_LINES));

            return [];
        }
        $quantities = [];
        foreach ($items as $index => $item) {
            $productId = is_array($item) ? ($item['productId'] ?? null) : null;
            $quantity = is_array($item) ? ($item['quantity'] ?? null) : null;
            if (!is_string($productId) || $productId === '') {
                $validator->fail("items.{$index}.productId", 'is required');
                continue;
            }
            if (!is_int($quantity) || $quantity < 1 || $quantity > 100) {
                $validator->fail("items.{$index}.quantity", 'must be an integer between 1 and 100');
                continue;
            }
            $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
        }

        return $quantities;
    }
}
