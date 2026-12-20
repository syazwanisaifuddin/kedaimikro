<?php

declare(strict_types=1);

namespace KedaiMikro\Product\Http;

use KedaiMikro\Common\Http\ApiException;
use KedaiMikro\Common\Http\Json;
use KedaiMikro\Common\Validation\Validator;
use KedaiMikro\Product\Domain\Product;
use KedaiMikro\Product\Domain\ProductRepository;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ProductController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ProductRepository $products,
    ) {
    }

    public function health(Request $request, Response $response): Response
    {
        $this->pdo->query('SELECT 1')->fetchColumn();

        return Json::response($response, ['status' => 'ok', 'service' => 'product-service', 'checks' => ['database' => 'ok']]);
    }

    public function index(Request $request, Response $response): Response
    {
        return Json::response($response, ['data' => array_map(static fn (Product $p) => $p->toArray(), $this->products->all())]);
    }

    /** @param array{id: string} $args */
    public function show(Request $request, Response $response, array $args): Response
    {
        return Json::response($response, $this->findOrFail($args['id'])->toArray());
    }

    public function create(Request $request, Response $response): Response
    {
        $body = Json::body($request);
        $v = Validator::make($body)
            ->required('sku')->regex('sku', '/^[A-Za-z0-9-]{3,40}$/', 'must be 3-40 letters, digits or dashes')
            ->required('name')->string('name', 2, 120)
            ->string('description', 0, 500)
            ->required('priceCents')->integer('priceCents', 1, 10_000_000)
            ->required('stock')->integer('stock', 0, 1_000_000);
        if ($v->passes() && $this->products->skuExists($body['sku'])) {
            $v->fail('sku', 'has already been taken');
        }
        $v->validate();

        $product = Product::create($body['sku'], $body['name'], (string) ($body['description'] ?? ''), $body['priceCents'], $body['stock']);
        $this->products->add($product);

        return Json::response($response, $product->toArray(), 201)->withHeader('Location', '/products/' . $product->id);
    }

    /** @param array{id: string} $args */
    public function restock(Request $request, Response $response, array $args): Response
    {
        $product = $this->findOrFail($args['id']);
        $body = Json::body($request);
        Validator::make($body)->required('quantity')->integer('quantity', 1, 100_000)->validate();

        $this->products->restock($product->id, $body['quantity']);

        return Json::response($response, $this->findOrFail($product->id)->toArray());
    }

    public function openApi(Request $request, Response $response): Response
    {
        $response->getBody()->write((string) file_get_contents(__DIR__ . '/../../openapi.yaml'));

        return $response->withHeader('Content-Type', 'application/yaml');
    }

    private function findOrFail(string $id): Product
    {
        return $this->products->find($id) ?? throw ApiException::notFound('Product');
    }
}
