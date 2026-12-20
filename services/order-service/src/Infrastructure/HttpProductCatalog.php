<?php

declare(strict_types=1);

namespace KedaiMikro\Order\Infrastructure;

use KedaiMikro\Common\Http\ApiException;
use KedaiMikro\Common\Support\RequestContext;
use KedaiMikro\Order\Domain\CatalogProduct;
use KedaiMikro\Order\Domain\ProductCatalog;

/**
 * Synchronous lookup against product-service (internal network, not via the gateway).
 * Only used for the price snapshot; stock is reserved asynchronously via events.
 */
final class HttpProductCatalog implements ProductCatalog
{
    public function __construct(private readonly string $baseUrl, private readonly float $timeoutSeconds = 3.0)
    {
    }

    public function find(string $productId): ?CatalogProduct
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => "Accept: application/json\r\nX-Correlation-Id: " . (RequestContext::correlationId() ?? '') . "\r\n",
            'timeout' => $this->timeoutSeconds,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents(rtrim($this->baseUrl, '/') . '/products/' . rawurlencode($productId), false, $context);
        $status = (int) preg_replace('/^HTTP\/\S+ (\d+).*/', '$1', $http_response_header[0] ?? 'HTTP/1.1 503');

        if ($body === false || $status >= 500) {
            throw new ApiException(503, 'dependency_unavailable', 'Product service is unavailable, please retry.');
        }
        if ($status === 404) {
            return null;
        }
        $data = (array) json_decode($body, true);

        return new CatalogProduct((string) $data['id'], (string) $data['name'], (int) $data['priceCents'], (string) $data['currency']);
    }
}
