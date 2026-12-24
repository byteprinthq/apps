<?php

declare(strict_types=1);

namespace Apps;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Our own rights, and the panel's rights each of them leans on: nobody may do here what the panel forbids them elsewhere. */
final class Rights
{
    public const array ALL = ['view', 'code', 'settings', 'secrets', 'packages', 'start'];

    private const array NEEDS = [
        'view' => [],
        'code' => ['file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive'],
        'settings' => ['file.read-content', 'file.create', 'file.update'],
        'secrets' => ['file.read-content'],
        'packages' => ['file.create', 'file.update', 'control.start', 'control.stop'],
        'start' => ['startup.read', 'startup.update'],
    ];

    public static function has(?User $user, Server $server, string $right): bool
    {
        if ($user === null || ! $user->can("ext.apps.$right", $server)) {
            return false;
        }

        return array_all(self::NEEDS[$right], fn (string $needs): bool => $user->can($needs, $server));
    }

    public static function need(?User $user, Server $server, string $right): void
    {
        if (! self::has($user, $server, $right)) {
            throw new Refused('right', 403);
        }
        if ($right !== 'view' && $right !== 'secrets' && ($server->isSuspended() || ! $server->isInstalled())) {
            throw new Refused('busy_server', 409);
        }
    }

    /** @return array<string, bool> */
    public static function of(User $user, Server $server): array
    {
        $can = [];
        foreach (self::ALL as $right) {
            $can[$right] = self::has($user, $server, $right);
        }
        foreach (['control.start', 'control.stop', 'control.console'] as $core) {
            $can[explode('.', $core)[1]] = $user->can($core, $server);
        }

        return $can;
    }
}
