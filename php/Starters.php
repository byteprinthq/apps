<?php

declare(strict_types=1);

namespace Apps;

use Pterodactyl\Models\Server;

/** The ready templates: what each one needs, and whether this server can run it. */
final class Starters
{
    /** file to start, what runs it, lowest Node version, the values it asks for, bot or site. In the order they are offered. */
    public const array LIST = [
        'zrzur' => ['index.js', 'node', 22, ['ZRZUR_BOT_TOKEN', 'ZRZUR_BOT_ID'], 'bot'],
        'zrzur-py' => ['bot.py', 'python', 0, ['ZRZUR_BOT_TOKEN'], 'bot'],
        'express' => ['index.js', 'node', 18, [], 'site'],
        'flask' => ['app.py', 'python', 0, [], 'site'],
        'static' => ['index.js', 'node', 0, [], 'site'],
    ];

    /** What the image of the server runs: node, python, another name, or null when it does not say. @return array{0: string|null, 1: int} */
    public static function runtime(Server $server): array
    {
        // yolks write nodejs_22 and python_3.12, the official images node:22 and python:3.12.
        if (preg_match('~(?:^|[/:_-])(nodejs|node|python|bun|deno|golang|go|php|java|dotnet)(?:[_:-]v?(\d+))?~i', $server->image, $found)) {
            $name = strtolower($found[1]);

            $version = (int) ($found[2] ?? 0);

            // A tag such as ":1" is the number of an image, not of a Node: below 8 nothing is known.
            return [$name === 'nodejs' || $name === 'node' ? 'node' : $name, str_starts_with($name, 'node') && $version < 8 ? 0 : $version];
        }
        $start = (string) $server->startup;

        return [preg_match('~\b(?:node|npm)\b~', $start) ? 'node' : (preg_match('~\bpython~', $start) ? 'python' : null), 0];
    }

    /** null when it runs here; otherwise what it needs, for the sentence that says why not. */
    public static function lacks(Server $server, string $name): ?string
    {
        [, $needs, $lowest] = self::LIST[$name];
        [$has, $version] = self::runtime($server);
        if ($has !== null && $has !== $needs) {
            return $needs === 'node' ? 'Node.js' : 'Python';
        }

        return $lowest > 0 && $version > 0 && $version < $lowest && $needs === 'node' ? "Node.js $lowest" : null;
    }

    /** What the page offers: what runs here first. @return list<array{name: string, needs: string|null, asks: list<string>, kind: string}> */
    public static function offered(Server $server): array
    {
        $all = [];
        foreach (self::LIST as $name => [, , , $asks, $kind]) {
            $all[] = ['name' => $name, 'needs' => self::lacks($server, $name), 'asks' => $asks, 'kind' => $kind];
        }
        usort($all, fn (array $a, array $b): int => ($a['needs'] !== null) <=> ($b['needs'] !== null));

        return $all;
    }
}
