<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Http;

use KedaiMikro\Common\Validation\ValidationException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Converts every exception into a consistent JSON error body:
 *   { "error": "validation_failed", "message": "...", "errors": { "field": "..." } }
 */
final class JsonErrorMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (ValidationException $e) {
            return $this->error(422, 'validation_failed', $e->getMessage(), ['errors' => $e->errors()]);
        } catch (ApiException $e) {
            return $this->error($e->status, $e->errorCode, $e->getMessage());
        } catch (\Slim\Exception\HttpSpecializedException $e) {
            return $this->error($e->getCode(), strtolower(str_replace(' ', '_', $e->getTitle())), $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('Unhandled exception', ['exception' => $e]);

            return $this->error(500, 'internal_error', 'Something went wrong. Please try again later.');
        }
    }

    /** @param array<string, mixed> $extra */
    private function error(int $status, string $code, string $message, array $extra = []): ResponseInterface
    {
        return Json::response($this->responses->createResponse(), ['error' => $code, 'message' => $message] + $extra, $status);
    }
}
