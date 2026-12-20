<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Http;

use KedaiMikro\Common\Http\ApiException;
use KedaiMikro\Common\Http\Json;
use KedaiMikro\Order\Application\PlaceOrder;
use KedaiMikro\Order\Domain\Order;
use KedaiMikro\Order\Domain\OrderRepository;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class OrderController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly OrderRepository $orders,
        private readonly PlaceOrder $placeOrder,
    ) {
    }

    public function health(Request $request, Response $response): Response
    {
        $this->pdo->query('SELECT 1')->fetchColumn();

        return Json::response($response, ['status' => 'ok', 'service' => 'order-service', 'checks' => ['database' => 'ok']]);
    }

    public function index(Request $request, Response $response): Response
    {
        $limit = (int) ($request->getQueryParams()['limit'] ?? 20);

        return Json::response($response, ['data' => array_map(static fn (Order $o) => $o->toArray(), $this->orders->latest($limit))]);
    }

    /** @param array{id: string} $args */
    public function show(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->find($args['id']) ?? throw ApiException::notFound('Order');

        return Json::response($response, $order->toArray());
    }

    /**
     * 202 Accepted: the order exists but its final status is decided asynchronously.
     * Clients poll GET /orders/{id} (or watch notifications) for CONFIRMED / CANCELLED.
     */
    public function create(Request $request, Response $response): Response
    {
        $order = ($this->placeOrder)(Json::body($request));

        return Json::response($response, $order->toArray(), 202)->withHeader('Location', '/orders/' . $order->id);
    }

    public function openApi(Request $request, Response $response): Response
    {
        $response->getBody()->write((string) file_get_contents(__DIR__ . '/../../openapi.yaml'));

        return $response->withHeader('Content-Type', 'application/yaml');
    }
}
