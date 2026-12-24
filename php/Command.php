<?php

declare(strict_types=1);

namespace Apps;

/**
 * The command that installs packages inside the server's own container. It is built from fixed words and from names that are
 * checked letter by letter: no name can begin with a dash, and none of the signs a shell reads can stand in one.
 */
final class Command
{
    private const array NAMES = [
        'npm' => '~^(@[a-z0-9][a-z0-9._-]*/)?[a-z0-9][a-z0-9._-]*$~i',
        'pip' => '~^[A-Za-z0-9][A-Za-z0-9._-]*$~',
        'composer' => '~^[a-z0-9]([a-z0-9._-]*)/[a-z0-9]([a-z0-9._-]*)$~',
    ];

    private const string VERSION = '~^[\^]?[0-9][0-9A-Za-z.+-]{0,30}$|^latest$~';

    public static function install(string $manager, string $requirements = 'requirements.txt', bool $hasRequirements = true): ?string
    {
        return match ($manager) {
            'npm' => 'npm install --no-fund --no-audit --no-progress --no-update-notifier',
            'pnpm' => 'pnpm install',
            'yarn' => 'yarn install',
            'bun' => 'bun install',
            'pip' => 'pip install --disable-pip-version-check -U --prefix .local '.($hasRequirements && preg_match('~^[A-Za-z0-9_][A-Za-z0-9._/-]*$~', $requirements) ? "-r $requirements" : '.'),
            'composer' => 'composer install --no-interaction',
            default => null,
        };
    }

    /** @param 'add'|'remove'|'update' $action */
    public static function package(string $manager, string $action, string $name, string $version = ''): string
    {
        $kind = $manager === 'pip' || $manager === 'composer' ? $manager : 'npm';
        if (! preg_match(self::NAMES[$kind], $name) || strlen($name) > 100) {
            throw new Refused('package_name');
        }
        if ($version !== '' && ! preg_match(self::VERSION, $version)) {
            throw new Refused('package_version');
        }
        $spec = $version === '' ? $name : $name.($kind === 'pip' ? "==$version" : ($kind === 'composer' ? ":$version" : "@$version"));
        $latest = $version === '' ? "$name@latest" : $spec;

        return match ($manager) {
            'npm' => match ($action) { 'add' => "npm install --no-fund --no-audit --no-progress --no-update-notifier $spec", 'remove' => "npm uninstall --no-fund --no-audit --no-progress --no-update-notifier $name", 'update' => "npm install --no-fund --no-audit --no-progress --no-update-notifier $latest" },
            'pnpm' => match ($action) { 'add' => "pnpm add $spec", 'remove' => "pnpm remove $name", 'update' => "pnpm update --latest $name" },
            'yarn' => match ($action) { 'add' => "yarn add $spec", 'remove' => "yarn remove $name", 'update' => "yarn add $latest" },
            'bun' => match ($action) { 'add' => "bun add $spec", 'remove' => "bun remove $name", 'update' => "bun add $latest" },
            'pip' => match ($action) {
                'add' => "pip install --disable-pip-version-check --prefix .local $spec",
                'remove' => "env PYTHONUSERBASE=/home/container/.local pip uninstall -y $name",
                'update' => "pip install --disable-pip-version-check -U --prefix .local $spec",
            },
            'composer' => match ($action) { 'add' => "composer require --no-interaction $spec", 'remove' => "composer remove --no-interaction $name", 'update' => "composer update --no-interaction $name" },
            default => throw new Refused('package_name'),
        };
    }

    /** What the tool itself says about known weaknesses; the answer is written into a file that is read afterwards. */
    public static function audit(string $manager): ?string
    {
        return match ($manager) {
            'npm' => 'npm audit --json > .appsx/audit.json',
            'pnpm' => 'pnpm audit --json > .appsx/audit.json',
            'composer' => 'composer audit --format=json --no-interaction > .appsx/audit.json',
            default => null,
        };
    }

    /**
     * The start line of the server for one job. The end of the command is announced with its result, then the container waits
     * to be ended, so that nothing starts again by itself. No backslash and no double braces: the image reads both.
     */
    public static function startLine(string $command, string $nonce): string
    {
        return "cd /home/container && mkdir -p .appsx && $command; echo appsx-done:$nonce:$?; sleep 3600";
    }

    /** After pip add or remove: pip does not write requirements.txt itself. */
    public static function requirements(string $text, string $action, string $name, string $version): string
    {
        $same = fn (string $line): bool => preg_match('/^\s*'.strtr(preg_quote($name, '/'), ['\\-' => '[-_.]', '_' => '[-_.]', '\\.' => '[-_.]']).'\s*(\[[^\]]*\])?\s*([<>=!~;#]|$)/i', $line) === 1;
        $lines = array_values(array_filter(preg_split('/\r?\n/', rtrim($text)) ?: [], fn (string $line): bool => $line !== '' && ! $same($line)));
        if ($action !== 'remove') {
            $lines[] = $version === '' ? $name : "$name==$version";
        }

        return implode("\n", $lines)."\n";
    }
}
