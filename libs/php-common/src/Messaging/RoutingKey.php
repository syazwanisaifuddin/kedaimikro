<?php

declare(strict_types=1);

namespace KedaiMikro\Common\Messaging;

/** AMQP topic matching: "*" matches exactly one word, "#" matches zero or more words. */
final class RoutingKey
{
    public static function matches(string $pattern, string $routingKey): bool
    {
        return self::match(explode('.', $pattern), explode('.', $routingKey));
    }

    /**
     * @param list<string> $pattern
     * @param list<string> $words
     */
    private static function match(array $pattern, array $words): bool
    {
        if ($pattern === []) {
            return $words === [];
        }
        $head = array_shift($pattern);
        if ($head === '#') {
            for ($i = 0; $i <= count($words); $i++) {
                if (self::match($pattern, array_slice($words, $i))) {
                    return true;
                }
            }

            return false;
        }
        if ($words === []) {
            return false;
        }
        $word = array_shift($words);

        return ($head === '*' || $head === $word) && self::match($pattern, $words);
    }
}
