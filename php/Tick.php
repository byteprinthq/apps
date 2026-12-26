<?php

declare(strict_types=1);

namespace Apps;

use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** Every minute: tasks that were lost are taken up again, timed deploys are looked for, and restarts are counted. */
final class Tick
{
    /** One cheap question inside the scheduler: with nothing to watch and nothing under way, nothing is done. */
    public static function waits(): bool
    {
        try {
            return Task::query()->where('state', 'running')->exists() || self::watched()->exists();
        } catch (Throwable) {
            // The tables are not there: during an update or a removal.
            return false;
        }
    }

    /** One small question before the nightly tidying: is anything kept at all? */
    public static function holds(): bool
    {
        try {
            return Task::query()->exists() || App::query()->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** Apps that have something to look after: code from a repository, or a template that was set up. */
    private static function watched(): \Illuminate\Database\Eloquent\Builder
    {
        return App::query()->where(fn ($query) => $query->whereNotNull('address')->orWhereNotNull('watch'));
    }

    /** What was done on a server that is gone goes with it: it holds lines of that server's console. Once a day also with nothing to watch. */
    public static function tidy(): void
    {
        Task::query()->whereNotIn('server_id', Server::query()->select('id'))->delete();
        App::query()->whereNotIn('server_id', Server::query()->select('id'))->delete();
    }

    public static function run(?float $until = null): void
    {
        $until ??= microtime(true) + 30;
        // Asked before everything that goes to a node or an address outside.
        $late = static function () use ($until): bool {
            return microtime(true) > $until;
        };
        $away = [];
        Rules::readAgain();
        self::tidy();
        foreach (Task::query()->where('state', 'running')->where('touched', '<', time() - 90)->get() as $task) {
            $server = Server::query()->find($task->server_id);
            if ($server !== null && time() - $task->created_at->timestamp > 3600) {
                $task->put('problem', ['key' => 'unknown', 'values' => []]);
                if ($late()) {
                    continue;
                }
                Work::end($task, $server, 'failed');
            } else {
                Step::dispatch($task->id);
            }
        }
        foreach (self::watched()->orderBy('checked')->limit(50)->get() as $app) {
            if ($late()) {
                break;
            }
            $server = null;
            try {
                $server = Server::query()->find($app->server_id);
                if ($server === null) {
                    $app->delete();
                    continue;
                }
                // A node that did not answer is left out for the rest of this run.
                if (isset($away[$server->node_id])) {
                    continue;
                }
                if (! self::sample($app, $server)) {
                    $away[$server->node_id] = true;
                    continue;
                }
                $late() || self::timed($app, $server);
            } catch (Throwable $trouble) {
                $away[$server?->node_id ?? 0] = true;
                report($trouble);
            }
        }
    }

    /** Has it started again by itself since the last look? False: its node did not answer. Starts that a person or we asked for do not count. */
    public static function sample(App $app, Server $server): bool
    {
        if (! $server->isInstalled() || $server->isSuspended() || Task::query()->where('server_id', $server->id)->where('state', 'running')->exists()) {
            return true;
        }
        $details = (new Machine($server))->details();
        if ($details === null) {
            return false;
        }
        $watch = (array) $app->watch;
        $on = $details['state'] !== 'offline';
        $since = $on ? time() - intdiv($details['uptime'], 1000) : 0;
        $crashed = ! empty($watch['on']) && (! $on || $since > ($watch['since'] ?? 0) + 30);
        if ($crashed) {
            $asked = ActivityLog::query()->where('event', 'like', 'server:power.%')->where('timestamp', '>', now()->subSeconds(time() - ($watch['seen'] ?? time()) + 90))
                ->whereHas('subjects', fn ($query) => $query->where('subject_type', $server->getMorphClass())->where('subject_id', $server->id))->exists();
            $ours = Task::query()->where('server_id', $server->id)->where('touched', '>', ($watch['seen'] ?? time()) - 30)->exists();
            if (! $asked && ! $ours) {
                $watch['crashes'][] = time();
            }
        }
        $watch['crashes'] = array_values(array_filter($watch['crashes'] ?? [], fn (int $at): bool => $at > time() - 86400));
        // Said once, then not again for six hours.
        $told = (int) ($watch['told'] ?? 0);
        if (count(array_filter($watch['crashes'], fn (int $at): bool => $at > time() - 1800)) >= 3 && $told < time() - 21600) {
            $told = time();
            Tell::crashing($server);
        }
        $app->forceFill(['watch' => ['on' => $on, 'since' => $since, 'seen' => time(), 'crashes' => $watch['crashes'], 'told' => $told]])->save();

        return true;
    }

    private static function timed(App $app, Server $server): void
    {
        if ($app->auto !== 'time' || $app->paused || ! $app->address || time() - $app->checked < 60 * max((int) Rules::get('every'), $app->every)) {
            return;
        }
        $app->forceFill(['checked' => time()])->save();
        if ($app->head() !== $app->commit) {
            self::deploy($app, $server);
        }
    }

    /** A deploy nobody pressed: in the name, and with the rights, of who switched it on. */
    public static function deploy(App $app, Server $server): string
    {
        $user = User::query()->find($app->auto_user);
        if (! Rights::has($user, $server, 'code') || ! Allowed::open($server)) {
            return 'right';
        }
        $most = (int) Allowed::limit($server, 'autodeploys', 48);
        if (Task::query()->where('server_id', $server->id)->where('kind', 'auto')->where('created_at', '>', now()->subDay())->count() >= $most) {
            return 'limit';
        }
        $on = (new Machine($server))->state() !== 'offline';
        try {
            Task::begin($server, $user->id, 'auto', ['files', 'install', 'start'], ['restart' => $on]);
        } catch (Refused) {
            return 'busy';
        }

        return 'started';
    }
}
