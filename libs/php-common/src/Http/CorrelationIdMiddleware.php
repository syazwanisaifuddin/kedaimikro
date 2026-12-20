<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Http;

use KedaiMikro\Common\Support\RequestContext;
use KedaiMikro\Common\Support\Uuid;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Accepts X-Correlation-Id (or X-Request-Id) from the gateway, or creates one,
 * exposes it to logs/events via RequestContext, echoes it on the response
 * and writes one structured access-log line per request.
 */
final class CorrelationIdMiddleware implements MiddlewareInterface
{
    public const HEADER = 'X-Correlation-Id';

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $incoming = $request->getHeaderLine(self::HEADER) ?: $request->getHeaderLine('X-Request-Id');
        $id = preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $incoming) ? $incoming : Uuid::v4();
        RequestContext::setCorrelationId($id);
        $started = hrtime(true);

        try {
            $response = $handler->handle($request->withAttribute('correlationId', $id));
            $this->logger->info('http_request', [
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'status' => $response->getStatusCode(),
                'durationMs' => round((hrtime(true) - $started) / 1e6, 2),
            ]);

            return $response->withHeader(self::HEADER, $id);
        } finally {
            RequestContext::reset();
        }
    }
}
