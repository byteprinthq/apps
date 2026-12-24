<?php

declare(strict_types=1);

namespace Apps;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** What people hear through Zrzur Bot, when it is there. No line of the console and no address goes along. */
final class Tell
{
    public static function ended(Task $task, Server $server): void
    {
        $data = $task->data;
        if (! in_array($task->kind, ['deploy', 'auto'], true) || ! empty($data['result']['same'])) {
            return;
        }
        $kind = $task->state === 'done' ? 'deploy_done' : 'deploy_failed';
        $words = ['server' => $server->name, 'commit' => (string) ($data['label'] ?? substr((string) ($data['commit'] ?? ''), 0, 7)), 'title' => (string) ($data['result']['message'] ?? '')];
        self::say($kind, $server, User::query()->find($task->user_id), $words);
    }

    public static function crashing(Server $server): void
    {
        self::say('crashing', $server, $server->user, ['server' => $server->name]);
    }

    private static function say(string $kind, Server $server, ?User $person, array $words): void
    {
        try {
            $url = url("/server/{$server->uuidShort}/app");
            if ($person !== null) {
                Zrzur::person($person, $kind, $words, $url);
            }
            Zrzur::event($kind, $server, $words, $url);
        } catch (Throwable $trouble) {
            // A message that does not go out must not end a deploy with a fault.
            report($trouble);
        }
    }
}
