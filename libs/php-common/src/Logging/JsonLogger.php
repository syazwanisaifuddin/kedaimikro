<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Logging;

use KedaiMikro\Common\Support\Clock;
use KedaiMikro\Common\Support\RequestContext;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * PSR-3 logger that writes one JSON object per line (12-factor style),
 * always tagged with the service name and the current correlation id.
 */
final class JsonLogger extends AbstractLogger
{
    private const LEVELS = [
        LogLevel::DEBUG => 0, LogLevel::INFO => 1, LogLevel::NOTICE => 2, LogLevel::WARNING => 3,
        LogLevel::ERROR => 4, LogLevel::CRITICAL => 5, LogLevel::ALERT => 6, LogLevel::EMERGENCY => 7,
    ];

    /** @var resource|null */
    private $stream;

    /** @param resource|string $stream stream resource or path such as php://stderr */
    public function __construct(
        private readonly string $service,
        $stream = 'php://stderr',
        private readonly string $minLevel = LogLevel::DEBUG,
    ) {
        $this->stream = is_resource($stream) ? $stream : (fopen($stream, 'ab') ?: null);
    }

    public static function fromEnv(string $service): self
    {
        $level = strtolower((string) (getenv('LOG_LEVEL') ?: LogLevel::INFO));
        if (getenv('LOG_SILENT') === '1') {
            return new self($service, 'php://memory', LogLevel::EMERGENCY);
        }

        return new self($service, 'php://stderr', array_key_exists($level, self::LEVELS) ? $level : LogLevel::INFO);
    }

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $level = (string) $level;
        if ($this->stream === null || (self::LEVELS[$level] ?? 0) < self::LEVELS[$this->minLevel]) {
            return;
        }

        $record = [
            'ts' => Clock::now(),
            'level' => $level,
            'service' => $this->service,
            'correlationId' => $context['correlationId'] ?? RequestContext::correlationId(),
            'msg' => (string) $message,
        ];
        unset($context['correlationId']);
        foreach ($context as $key => $value) {
            $record[$key] = $value instanceof \Throwable
                ? ['class' => $value::class, 'message' => $value->getMessage(), 'at' => $value->getFile() . ':' . $value->getLine()]
                : $value;
        }

        fwrite($this->stream, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL);
    }
}
