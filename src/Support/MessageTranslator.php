<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Bookmarks\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Translation\Translator;

/**
 * The package's exception messages in the current locale, from the bookmarks
 * translation namespace. Without a translator (a value object used outside a
 * Laravel application), the English file is used.
 *
 * Messages are looked up when they are thrown, never cached, so a locale
 * switch in a long-running worker takes effect at once.
 *
 * @internal
 */
final class MessageTranslator
{
    /**
     * @param  array<string, string|int>  $replace
     */
    public static function get(string $key, array $replace = []): string
    {
        $container = Container::getInstance();

        if ($container->bound('translator')) {
            $translator = $container->make('translator');

            if ($translator instanceof Translator) {
                $line = $translator->get('bookmarks::messages.'.$key, $replace);

                if (is_string($line) && $line !== 'bookmarks::messages.'.$key) {
                    return $line;
                }
            }
        }

        return self::fallback($key, $replace);
    }

    /**
     * @param  array<string, string|int>  $replace
     */
    private static function fallback(string $key, array $replace): string
    {
        /** @var array<string, string> $lines */
        $lines = require __DIR__.'/../../resources/lang/en/messages.php';
        $line = $lines[$key] ?? $key;

        // Longest first, as Laravel's translator does, so :key never cuts into :keys.
        uksort($replace, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($replace as $name => $value) {
            $line = str_replace(':'.$name, (string) $value, $line);
        }

        return $line;
    }
}
