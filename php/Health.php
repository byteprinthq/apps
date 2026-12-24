<?php

declare(strict_types=1);

namespace Apps;

/** The usual reasons why a program does not run, found in the console. The sentence for each is in resources/lang. */
final class Health
{
    private const array RULES = [
        'intents' => '/Used disallowed intents|PrivilegedIntentsRequired|DisallowedIntents|close code:? 4014/i',
        'bot_token' => '/bot token was refused|TokenInvalid|An invalid token was provided|LoginFailure|Improper token has been passed/i',
        'port_used' => '/EADDRINUSE|Address already in use/i',
        'memory' => '/heap out of memory|MemoryError\b|OutOfMemoryError|Cannot allocate memory/',
        'disk_full' => '/ENOSPC|No space left on device/',
        'module' => '/Cannot find (?:module|package) \'([^\']+)\'|No module named \'([^\']+)\'|Class [\'"]([^\'"]+)[\'"] not found/',
        'java_old' => '/UnsupportedClassVersionError/',
        'jar' => '/Unable to access jarfile\s*(\S*)/',
        'no_file' => '/can\'t open file \'([^\']+)\'|ENOENT: no such file or directory, open \'([^\']+)\'|Could not open input file: (\S+)/',
        'env_missing' => '/KeyError: \'([A-Z][A-Z0-9_]+)\'/',
        'syntax' => '/SyntaxError|IndentationError|PHP Parse error|Parse error:/',
        'no_right' => '/EACCES|PermissionError|Permission denied/',
        'network' => '/ENOTFOUND|getaddrinfo|ECONNREFUSED|Connection refused|Temporary failure in name resolution/',
        'tool' => '/(\S+): (?:command )?not found/',
        'error' => '/^(?:\w+\.)*\w*(?:Error|Exception)\b|^Traceback |PHP Fatal error|^panic:|^error:/i',
    ];

    /** The line of a failed install that says why: the first that names a fault, not the path of a log at the end. @param list<string> $lines */
    public static function reason(array $lines): string
    {
        $lines = array_values($lines);
        // A line that names what was not found says the most.
        foreach (['~\b404 Not Found\b|E404 |No matching distribution|Could not find a version|Could not find package|ETARGET|ENOSPC|EACCES~i', '~error(?! code\b| A complete)|fatal|not found|failed~i'] as $pattern) {
            if ($found = preg_grep($pattern, $lines)) {
                return mb_substr((string) reset($found), 0, 400);
            }
        }

        return (string) (end($lines) ?: '');
    }

    /**
     * @param  list<string>  $lines
     * @return array{why: string, what: string, line: string}|null
     */
    public static function look(array $lines): ?array
    {
        $lines = array_slice($lines, -100);
        foreach (self::RULES as $why => $pattern) {
            for ($i = count($lines) - 1; $i >= 0; $i--) {
                // What the node echoes before it starts is the command, not something that happened.
                if (str_starts_with($lines[$i], ':/home/container$') || ! preg_match($pattern, $lines[$i], $found)) {
                    continue;
                }
                $what = implode('', array_slice($found, 1));
                // "Traceback" only announces: the line that says what happened is the last one with a name of an error.
                $line = $lines[$i];
                if ($why === 'error' && str_starts_with($line, 'Traceback')) {
                    foreach (array_slice($lines, $i + 1) as $next) {
                        if (preg_match('/^\w[\w.]*(?:Error|Exception)\b/', $next)) {
                            $line = $next;
                        }
                    }
                }

                return ['why' => $why, 'what' => mb_substr($what, 0, 100), 'line' => mb_substr(trim($line), 0, 300)];
            }
        }

        return null;
    }
}
