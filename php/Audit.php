<?php

declare(strict_types=1);

namespace Apps;

/** The answer of npm, pnpm or composer about known weaknesses, in one shape. */
final class Audit
{
    /** @return array{found: list<array{name: string, level: string, title: string}>, total: int}|null null when it could not be read */
    public static function read(string $json): ?array
    {
        $data = json_decode($json, true);
        if (! is_array($data) || (! isset($data['vulnerabilities']) && ! isset($data['advisories']))) {
            return null;
        }
        $found = [];
        foreach ($data['vulnerabilities'] ?? [] as $name => $one) {
            $via = array_find((array) ($one['via'] ?? []), fn (mixed $v): bool => is_array($v));
            $found[] = ['name' => (string) $name, 'level' => (string) ($one['severity'] ?? ''), 'title' => (string) ($via['title'] ?? '')];
        }
        foreach ($data['advisories'] ?? [] as $key => $one) {
            foreach (isset($one['title']) || isset($one['module_name']) ? [$one] : (array) $one as $advisory) {
                $found[] = ['name' => (string) ($advisory['module_name'] ?? $advisory['packageName'] ?? $key), 'level' => (string) ($advisory['severity'] ?? ''), 'title' => (string) ($advisory['title'] ?? '')];
            }
        }

        return ['found' => array_map(fn (array $one): array => array_map(fn (string $text): string => mb_substr($text, 0, 160), $one), array_slice($found, 0, 50)), 'total' => count($found)];
    }
}
