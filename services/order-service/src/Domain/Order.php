<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Domain;

use KedaiMikro\Common\Support\Clock;
use KedaiMikro\Common\Support\Uuid;

/**
 * Order aggregate. Lifecycle (driven by the stock-reservation saga):
 *
 *   PENDING ──stock.reserved──▶ CONFIRMED
 *      └─────stock.failed────▶ CANCELLED
 *
 * Re-applying the same transition is a no-op (idempotent); any other move out of a final state is rejected.
 */
final class Order
{
    /** @param list<OrderItem> $items */
    private function __construct(
        public readonly string $id,
        public readonly string $customerName,
        public readonly string $customerEmail,
        private OrderStatus $status,
        public readonly array $items,
        public readonly string $currency,
        private ?string $cancelReason,
        public readonly string $createdAt,
        private string $updatedAt,
    ) {
    }

    /** @param list<OrderItem> $items */
    public static function place(string $customerName, string $customerEmail, array $items, string $currency = 'MYR'): self
    {
        if ($items === []) {
            throw new \DomainException('An order needs at least one item.');
        }
        $now = Clock::now();

        return new self(Uuid::v4(), trim($customerName), strtolower(trim($customerEmail)), OrderStatus::Pending, $items, $currency, null, $now, $now);
    }

    /**
     * @param array<string, mixed>       $row
     * @param list<array<string, mixed>> $itemRows
     */
    public static function fromRows(array $row, array $itemRows): self
    {
        return new self(
            (string) $row['id'], (string) $row['customer_name'], (string) $row['customer_email'],
            OrderStatus::from((string) $row['status']),
            array_map(static fn (array $i) => new OrderItem((string) $i['product_id'], (string) $i['name'], (int) $i['unit_price_cents'], (int) $i['quantity']), $itemRows),
            (string) $row['currency'], $row['cancel_reason'] !== null ? (string) $row['cancel_reason'] : null,
            (string) $row['created_at'], (string) $row['updated_at'],
        );
    }

    /** @return bool true if the status changed */
    public function confirm(): bool
    {
        return $this->transitionTo(OrderStatus::Confirmed);
    }

    /** @return bool true if the status changed */
    public function cancel(string $reason): bool
    {
        $changed = $this->transitionTo(OrderStatus::Cancelled);
        if ($changed) {
            $this->cancelReason = $reason;
        }

        return $changed;
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function cancelReason(): ?string
    {
        return $this->cancelReason;
    }

    public function updatedAt(): string
    {
        return $this->updatedAt;
    }

    public function totalCents(): int
    {
        return array_sum(array_map(static fn (OrderItem $i) => $i->lineTotalCents(), $this->items));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'customer' => ['name' => $this->customerName, 'email' => $this->customerEmail],
            'items' => array_map(static fn (OrderItem $i) => $i->toArray(), $this->items),
            'totalCents' => $this->totalCents(),
            'currency' => $this->currency,
            'cancelReason' => $this->cancelReason,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }

    private function transitionTo(OrderStatus $target): bool
    {
        if ($this->status === $target) {
            return false;
        }
        if ($this->status->isFinal()) {
            throw InvalidOrderTransition::between($this->status, $target);
        }
        $this->status = $target;
        $this->updatedAt = Clock::now();

        return true;
    }
}
