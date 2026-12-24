<?php

declare(strict_types=1);

namespace Apps;

use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Throwable;

/** The steps: bring the files, install inside the server's own container, start again. The first fault ends it and is named. */
final class Work
{
    /** @return int|null seconds until the next piece; null when the task has ended */
    public static function step(int $id): ?int
    {
        Rules::readAgain();
        $task = Task::query()->find($id);
        if ($task === null || $task->state !== 'running') {
            return null;
        }
        $server = Server::query()->find($task->server_id);
        if ($server === null) {
            $task->delete();

            return null;
        }
        $at = $task->data['at'];
        $key = $task->data['steps'][$at]['key'] ?? null;
        if ($key === null) {
            return self::end($task, $server, 'done');
        }
        self::mark($task, 'running');
        $task->touched = time();
        // Counted before the work: a worker that dies says nothing afterwards, and the job must not kill it for ever.
        $task->put('died', ($task->data['died'] ?? 0) + 1);
        $task->save();
        try {
            if ($task->data['died'] > 3) {
                throw new Refused('unknown');
            }
            self::allowed($task, $server, $key);
            $machine = new Machine($server);
            $wait = match ($key) {
                'files' => self::files($task, $server, $machine),
                'install' => self::install($task, $server, $machine),
                'start' => self::start($task, $machine),
            };
        } catch (Refused $no) {
            $task->put('problem', ['key' => $no->key, 'values' => $no->values]);

            return self::end($task, $server, 'failed');
        } catch (DaemonConnectionException) {
            $task->put('problem', ['key' => 'node', 'values' => []]);

            return self::end($task, $server, 'failed');
        } catch (Throwable $trouble) {
            report($trouble);
            $task->put('problem', ['key' => 'unknown', 'values' => []]);

            return self::end($task, $server, 'failed');
        }
        $task->put('died', 0);
        if ($wait !== null) {
            $task->touched = time();
            $task->save();

            return $wait;
        }
        if ($task->data['steps'][$at]['state'] !== 'skipped') {
            self::mark($task, 'done');
        }
        $task->put('at', $at + 1);
        $task->save();

        return 0;
    }

    /** The rights of the person who started it, asked anew before every step. */
    private static function allowed(Task $task, Server $server, string $step): void
    {
        // Ending what has begun inside the container is always allowed: the start line has to be put back.
        if (isset($task->data['line'])) {
            return;
        }
        if ($server->isSuspended() || ! $server->isInstalled() || ! Allowed::open($server)) {
            throw new Refused('busy_server', 409);
        }
        $user = User::query()->find($task->user_id);
        $right = in_array($task->kind, ['deploy', 'auto', 'starter'], true) ? 'code' : 'packages';
        if (! Rights::has($user, $server, $right) || ($step !== 'files' && (! $user->can('control.start', $server) || ! $user->can('control.stop', $server)))) {
            throw new Refused('right', 403);
        }
    }

    private static function mark(Task $task, string $state): void
    {
        $data = $task->data;
        $data['steps'][$data['at']]['state'] = $state;
        $task->data = $data;
    }

    private static function files(Task $task, Server $server, Machine $machine): ?int
    {
        // A template was already written by the request that asked for it.
        if ($task->kind === 'starter') {
            return null;
        }
        $app = App::of($server);
        $commit = $task->data['commit'] ?? null;
        $commit ??= $app->head();
        if ($task->kind === 'auto' && $commit === $app->commit) {
            $task->put('result', ['same' => true]);
            $task->put('at', 99);

            return null;
        }
        $task->put('result', Deploy::apply($app, $machine, $commit, (array) ($task->data['theirs'] ?? [])));
        $task->put('label', substr($commit, 0, 7));
        Activity::event('server:apps.deploy')->subject($server)->property(['commit' => substr($commit, 0, 7)])->log();

        return null;
    }

    private static function install(Task $task, Server $server, Machine $machine): ?int
    {
        $data = $task->data;
        if (isset($data['line'])) {
            return self::watch($task, $server, $machine);
        }
        $command = $data['command'] ?? self::whichInstall($server, $machine);
        if ($command === null || (in_array($task->kind, ['deploy', 'auto'], true) && ! Rules::get('install'))) {
            self::mark($task, 'skipped');

            return null;
        }
        $state = $machine->state() ?? throw new Refused('node');
        if ($state !== 'offline') {
            $since = $data['stopping'] ?? null;
            if ($since === null) {
                $task->put('was_on', true);
                $machine->power('stop');
                $task->put('stopping', time());
            } elseif (time() - $since > 60) {
                $machine->power('kill');
            }

            return 3;
        }
        // Noted before it is changed: whatever happens, the start line can be put back.
        $nonce = bin2hex(random_bytes(8));
        $task->put('nonce', $nonce);
        $task->put('before', $server->startup);
        $task->put('line', Command::startLine($command, $nonce));
        $task->put('since', time());
        $task->save();
        Server::query()->whereKey($server->id)->update(['startup' => $task->data['line']]);
        try {
            $machine->power('start');
        } catch (Throwable $trouble) {
            self::restore($task);

            throw $trouble;
        }

        return 3;
    }

    private static function watch(Task $task, Server $server, Machine $machine): ?int
    {
        $data = $task->data;
        $lines = $machine->logs();
        $code = null;
        $mine = [];
        foreach ($lines as $line) {
            if (preg_match("/appsx-done:{$data['nonce']}:(\d+)/", $line, $found)) {
                $code = (int) $found[1];
                break;
            }
            // Spinners of package tools leave their strokes behind.
            $line = rtrim((string) preg_replace('~^[\s|/\\\\-]{1,}(?=\S|$)~', '', $line));
            if ($line !== '' && ! str_contains($line, 'appsx-done:')) {
                $mine[] = mb_substr($line, 0, 400);
            }
        }
        $values = Env::parse((string) $machine->read('.env', 64 * 1024));
        if ($lines !== []) {
            $task->put('output', array_map(fn (string $line): string => Env::mask($line, $values), array_slice($mine, -40)));
        }
        $passed = time() - $data['since'];
        // A container that is gone before it has said its result was stopped by somebody, or could not start.
        $state = $code === null ? $machine->state() : null;
        if ($state !== null && $state !== 'offline') {
            $task->put('seen', true);
        } elseif ($state === 'offline') {
            self::again($task, $machine, $passed);
        }
        // Not on a busy node that has not got round to it yet: only once it was up, or after a minute and a half.
        $gone = $state === 'offline' && (isset($task->data['seen']) ? $passed > 8 : $passed > 90);
        if ($code === null && ! $gone && $passed < 60 * (int) Rules::get('minutes')) {
            return 3;
        }
        self::restore($task);
        $machine->power('kill');
        for ($i = 0; $i < 20 && $machine->state() !== 'offline'; $i++) {
            sleep(1);
        }
        if ($code !== 0) {
            throw new Refused($code === null ? ($gone ? 'install_gone' : 'install_long') : ($code === 127 ? 'install_tool' : 'install_failed'), 422, ['code' => (string) $code, 'line' => Health::reason($task->data['output'] ?? [])]);
        }
        self::after($task, $machine);
        $data = $task->data;
        unset($data['seen'], $data['tries'], $data['stopping']);
        $task->data = $data;

        return null;
    }

    private static function after(Task $task, Machine $machine): void
    {
        $data = $task->data;
        if (isset($data['pip'])) {
            [$action, $name, $version] = $data['pip'];
            $file = $data['requirements'] ?? 'requirements.txt';
            $machine->write($file, Command::requirements((string) $machine->read($file, 256 * 1024), $action, $name, $version));
        }
        if (! empty($data['audit'])) {
            $task->put('result', ['audit' => Audit::read((string) $machine->read('.appsx/audit.json'))]);
        }
    }

    private static function whichInstall(Server $server, Machine $machine): ?string
    {
        $project = (new Project($machine))->read();
        if ($project['manager'] === null) {
            return null;
        }
        $file = self::requirementsFile($server);

        return Command::install($project['manager'], $file, $machine->at($file) !== null);
    }

    public static function requirementsFile(Server $server): string
    {
        $file = (string) $server->variables()->where('env_variable', 'REQUIREMENTS_FILE')->first()?->server_value;

        return preg_match('~^[A-Za-z0-9_][A-Za-z0-9._/-]*$~', $file) && ! str_contains($file, '..') ? $file : 'requirements.txt';
    }

    private static function start(Task $task, Machine $machine): ?int
    {
        $data = $task->data;
        if (empty($data['restart']) && empty($data['was_on'])) {
            self::mark($task, 'skipped');

            return null;
        }
        $state = $machine->state() ?? throw new Refused('node');
        if (! isset($data['started'])) {
            // It ran before, so it is stopped properly first; then it starts with what is new.
            if ($state !== 'offline') {
                $machine->power(time() - ($data['stopping'] ?? time()) > 60 ? 'kill' : 'stop');
                $task->put('stopping', $data['stopping'] ?? time());

                return 3;
            }
            $machine->power('start');
            $task->put('started', time());

            return 4;
        }
        $passed = time() - $data['started'];
        if ($state === 'offline') {
            // Offline twice in a row after it was up: the node's own second try has ended too.
            $task->put('offline', ($data['offline'] ?? 0) + 1);
            if ((isset($data['seen']) && ($data['offline'] ?? 0) >= 1) || $passed > 120) {
                $why = Health::look($machine->logs());
                throw new Refused('start_failed', 422, ['line' => Env::mask($why['line'] ?? '', Env::parse((string) $machine->read('.env', 64 * 1024)))]);
            }
            self::again($task, $machine, $passed);

            return 4;
        }
        $task->put('seen', true);
        $task->put('offline', 0);

        // Up for a while without falling over: good enough to call it started.
        return ($machine->details()['uptime'] ?? 0) >= 12_000 || $passed > 180 ? null : 3;
    }

    /** A start that came while the node was still busy with the last one is dropped by it without a word. */
    private static function again(Task $task, Machine $machine, int $passed): void
    {
        $tries = $task->data['tries'] ?? 0;
        if (! isset($task->data['seen']) && $tries < 2 && $passed > 25 * ($tries + 1)) {
            $task->put('tries', $tries + 1);
            $machine->power('start');
        }
    }

    public static function restore(Task $task): void
    {
        $data = $task->data;
        if (isset($data['line'])) {
            // Only if it is still ours: an administrator who changed it meanwhile keeps his words.
            Server::query()->whereKey($task->server_id)->where('startup', $data['line'])->update(['startup' => $data['before']]);
            unset($data['line']);
            $task->data = $data;
            $task->save();
        }
    }

    public static function end(Task $task, Server $server, string $state): null
    {
        self::restore($task);
        $data = $task->data;
        foreach ($data['steps'] as &$step) {
            $step['state'] = match (true) {
                $step['state'] === 'running' => $state,
                $step['state'] === 'waiting' => 'skipped',
                default => $step['state'],
            };
        }
        $task->data = $data;
        $task->state = $state;
        $task->touched = time();
        $task->save();
        Tell::ended($task, $server);

        return null;
    }
}
