<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Questions to the outside. An address a person can choose never leads back into the owner's own network. */
final class Outside
{
    /** A request to this address only: checked, bound to the address that was checked, without being sent on. */
    public static function to(string $url, int $seconds = 20): PendingRequest
    {
        [$host, $port, $address] = self::check($url);

        return Http::withHeaders(['User-Agent' => 'git/2.40 (Byteprint-Apps)'])
            ->timeout($seconds)
            ->connectTimeout(8)
            ->withOptions([
                'allow_redirects' => false,
                // The name is not looked up a second time, so it cannot change its mind in between.
                'curl' => [CURLOPT_RESOLVE => ["$host:$port:".(str_contains($address, ':') ? "[$address]" : $address)]],
                'proxy' => '',
            ]);
    }

    /** @return array{string, int, string} host, port and the address the name leads to */
    public static function check(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        $port = $parts['port'] ?? ($scheme === 'http' ? 80 : 443);
        // Only the owner of the panel can name places in private networks, origin by origin.
        $allowed = in_array("$scheme://$host:$port", self::own(), true);
        if (! in_array($scheme, $allowed ? ['https', 'http'] : ['https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new Refused('address');
        }
        if (! preg_match('/^[a-z0-9._-]+$|^[0-9a-f:.]+$/', $host)) {
            throw new Refused('address');
        }
        $all = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
            array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        );
        if ($all === [] && $allowed && ($found = gethostbyname($host)) !== $host) {
            $all = [$found];
        }
        foreach ($allowed ? [] : $all as $address) {
            if (! self::isPublic($address)) {
                throw new Refused('address_private');
            }
        }

        return [$host, $port, $all[0] ?? throw new Refused('address_unknown')];
    }

    /** @return list<string> */
    private static function own(): array
    {
        $list = [];
        foreach (preg_split('/[\s,]+/', strtolower((string) Rules::get('private_origins')), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $origin) {
            $parts = parse_url($origin) ?: [];
            if (isset($parts['scheme'], $parts['host'])) {
                $list[] = "{$parts['scheme']}://{$parts['host']}:".($parts['port'] ?? ($parts['scheme'] === 'http' ? 80 : 443));
            }
        }

        return $list;
    }

    public static function isPublic(string $address): bool
    {
        $raw = inet_pton($address);
        // An IPv4 address in an IPv6 coat: ::ffff:a.b.c.d, 64:ff9b::a.b.c.d and 2002:abcd::.
        if ($raw !== false && strlen($raw) === 16) {
            $inner = match (true) {
                str_starts_with($raw, str_repeat("\0", 10)."\xff\xff"), str_starts_with($raw, "\x00\x64\xff\x9b".str_repeat("\0", 8)) => substr($raw, 12),
                str_starts_with($raw, "\x20\x02") => substr($raw, 2, 4),
                default => null,
            };
            if ($inner !== null) {
                return self::isPublic((string) inet_ntop($inner));
            }
        }
        // Addresses of whole groups, in both kinds.
        if ($raw !== false && (strlen($raw) === 4 ? ord($raw[0]) >= 224 : $raw[0] === "\xff")) {
            return false;
        }
        // 100.64.0.0/10 belongs to providers and private meshes; PHP counts it as public.
        if (str_starts_with($address, '100.') && ($second = (int) explode('.', $address)[1]) >= 64 && $second < 128) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
