<?php

declare(strict_types=1);

namespace Apps;

/** The .env file: read into names and values, written back with comments and order kept. */
final class Env
{
    private const string LINE = '/^[ \t]*(?:export[ \t]+)?([A-Za-z_][A-Za-z0-9_.]*)[ \t]*=[ \t]*("(?:\\\\.|[^"\\\\])*"|\'[^\']*\'|[^\r\n]*?)[ \t]*(?:(?<=["\'])[ \t]*#[^\r\n]*)?\r?$/m';

    /** @return array<string, string> */
    public static function parse(string $text): array
    {
        preg_match_all(self::LINE, $text, $found, PREG_SET_ORDER);
        $values = [];
        foreach ($found as $one) {
            $values[$one[1]] = self::plain($one[2]);
        }

        return $values;
    }

    private static function plain(string $raw): string
    {
        if (strlen($raw) > 1 && $raw[0] === '"' && str_ends_with($raw, '"')) {
            return strtr(substr($raw, 1, -1), ['\\n' => "\n", '\\r' => "\r", '\\"' => '"', '\\\\' => '\\']);
        }
        if (strlen($raw) > 1 && $raw[0] === "'" && str_ends_with($raw, "'")) {
            return substr($raw, 1, -1);
        }

        return trim((string) preg_replace('/[ \t]+#.*$/', '', $raw));
    }

    private static function written(string $value): string
    {
        if (preg_match('~^[A-Za-z0-9_./:@+,=-]*$~', $value)) {
            return $value;
        }
        if (! str_contains($value, "'")) {
            return "'$value'";
        }

        return '"'.strtr($value, ['\\' => '\\\\', '"' => '\\"']).'"';
    }

    /**
     * @param  array<string, string>  $set  names with new values
     * @param  list<string>  $remove
     */
    public static function change(string $text, array $set, array $remove): string
    {
        $done = [];
        $text = (string) preg_replace_callback(self::LINE, function (array $one) use ($set, $remove, &$done): string {
            $name = $one[1];
            if (in_array($name, $remove, true)) {
                return "\x00";
            }
            if (! array_key_exists($name, $set)) {
                return $one[0];
            }
            $done[$name] = true;

            return "$name=".self::written($set[$name]);
        }, $text);
        $text = (string) preg_replace('/\x00\n?/', '', $text);
        foreach (array_diff_key($set, $done) as $name => $value) {
            $text = ($text === '' || str_ends_with($text, "\n") ? $text : "$text\n")."$name=".self::written($value)."\n";
        }

        return $text;
    }

    /** Is this a value one does not show over somebody's shoulder? */
    public static function secret(string $name, string $value): bool
    {
        return preg_match('/TOKEN|SECRET|KEY|PASS|PWD|AUTH|COOKIE|SESSION|CREDENTIAL|DSN|WEBHOOK|PRIVATE|SALT/i', $name) === 1
            || preg_match('~://[^/\s:@]+:[^/\s@]+@~', $value) === 1;
    }

    /** Secret values taken out of text that is shown. @param array<string, string> $values */
    public static function mask(string $text, array $values): string
    {
        foreach ($values as $name => $value) {
            if (strlen($value) >= 4 && self::secret((string) $name, $value)) {
                $text = str_replace($value, '•••', $text);
            }
        }

        // Tokens that look like one, whether they stand in .env or not.
        return (string) preg_replace('~[A-Za-z0-9_-]{23,28}\.[A-Za-z0-9_-]{6}\.[A-Za-z0-9_-]{27,}|gh[pousr]_[A-Za-z0-9]{20,}|glpat-[A-Za-z0-9_-]{16,}|://[^/\s:@]+:[^/\s@]+@~', '•••', $text);
    }
}
