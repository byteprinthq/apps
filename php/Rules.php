<?php

declare(strict_types=1);

namespace Apps;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What the owner of the panel decided. */
final class Rules
{
    private const array DEFAULTS = ['install' => true, 'minutes' => 10, 'every' => 15, 'private_origins' => '', 'eggs' => ''];

    private static ?ExtensionSettings $settings = null;

    public static function get(string $key): mixed
    {
        return (self::$settings ?? Extensions::settings('apps'))->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key];
    }

    /** The queue worker keeps what it has read: each piece of work begins with this. */
    public static function readAgain(): void
    {
        self::$settings = new ExtensionSettings('apps');
    }

    /** @return list<Setting> */
    public static function form(): array
    {
        $make = fn (string $key, array $rules): Setting => Setting::make($key, $key, self::DEFAULTS[$key], $rules)
            ->label((string) trans("ext-apps::settings.$key"))->help((string) trans("ext-apps::settings.{$key}_help"));

        return [
            $make('install', ['boolean'])->field('toggle'),
            $make('minutes', ['integer', 'between:2,60'])->field('number'),
            $make('every', ['integer', 'between:5,1440'])->field('number'),
            $make('eggs', ['nullable', 'string', 'max:500']),
            $make('private_origins', ['nullable', 'string', 'max:500']),
        ];
    }
}
