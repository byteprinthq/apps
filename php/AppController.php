<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;

final class AppController
{
    public function here(Request $request, Server $server): JsonResponse
    {
        return new JsonResponse(['show' => Project::fits($server)]);
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        Rights::need($user, $server, 'view');
        $can = Rights::of($user, $server);
        $app = App::of($server);
        $machine = new Machine($server);
        $project = $details = $health = null;
        $missing = [];
        $env = [];
        // The files are only asked about by who may read them.
        $files = $user->can('file.read', $server) && $user->can('file.read-content', $server);
        try {
            if ($server->isInstalled() && ! $server->isSuspended()) {
                $details = $machine->details();
                if ($files && $details !== null) {
                    $project = (new Project($machine))->read();
                    $env = Env::parse((string) $machine->read('.env', 64 * 1024));
                    foreach (array_keys(Env::parse((string) $machine->read('.env.example', 64 * 1024))) as $name) {
                        if (($env[$name] ?? '') === '') {
                            $missing[] = $name;
                        }
                    }
                }
            }
        } catch (DaemonConnectionException) {
            $details = null;
        }
        $crashes = (array) (((array) $app->watch)['crashes'] ?? []);
        if ($details !== null) {
            $health = Health::look($machine->logs());
            $recent = count(array_filter($crashes, fn (int $at): bool => $at > time() - 1800));
            // A program that runs well may have errors in its console; they are a reason only when it is off or keeps starting again.
            if ($details['state'] !== 'offline' && $recent === 0 && ($health['why'] ?? null) !== 'intents') {
                $health = null;
            }
            if ($health !== null) {
                $health['line'] = $can['console'] ? Env::mask($health['line'], $env) : '';
                $health['what'] = $can['console'] ? $health['what'] : '';
            }
        }
        $variable = $can['start'] ? WorkController::variable($server, $user) : null;
        $deploys = (array) $app->history;
        $task = Task::query()->where('server_id', $server->id)->orderByDesc('id')->first();

        return new JsonResponse([
            'can' => $can,
            'state' => $details['state'] ?? null,
            'uptime' => intdiv($details['uptime'] ?? 0, 1000),
            'crashing' => count(array_filter($crashes, fn (int $at): bool => $at > time() - 1800)) >= 3,
            'crashes' => count($crashes),
            'health' => $health,
            'image' => preg_match('~(?:(?:nodejs|node|python|java|php|bun|deno|golang|go|dotnet)_|(?:^|/)(?:node|python|php|golang):)(\d+(?:\.\d+)?)~i', $server->image, $found) ? $found[1] : null,
            'project' => $project,
            'missing' => $can['settings'] ? $missing : count($missing),
            'starters' => Starters::offered($server),
            'start' => $variable ? ['name' => $variable['name'], 'value' => $variable['value']] : null,
            'code' => [
                'address' => $app->address, 'branch' => $app->branch, 'folder' => $app->folder, 'commit' => $app->commit,
                'username' => $can['code'] ? $app->username : '', 'has_token' => $app->token !== null,
                'auto' => $app->auto, 'every' => $app->every, 'paused' => $app->paused,
                'history' => $deploys,
            ],
            'plan' => [
                'private' => (bool) Allowed::limit($server, 'private', true),
                'packages' => (bool) Allowed::limit($server, 'packages', true),
                'starters' => (bool) Allowed::limit($server, 'starters', true),
                'autodeploys' => (int) Allowed::limit($server, 'autodeploys', 48),
                'every' => (int) Rules::get('every'),
            ],
            'job' => $task?->shown($can['console']),
        ]);
    }

    public function job(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'view');
        $task = Task::query()->where('server_id', $server->id)->orderByDesc('id')->first();

        return new JsonResponse(['job' => $task?->shown($request->user()->can('control.console', $server))]);
    }

    public function stop(Request $request, Server $server): JsonResponse
    {
        $task = Task::query()->where('server_id', $server->id)->where('state', 'running')->first();
        if ($task === null) {
            return new JsonResponse(['job' => null]);
        }
        Rights::need($request->user(), $server, in_array($task->kind, ['deploy', 'auto'], true) ? 'code' : 'packages');
        // A piece of the job may be under way and would write the start line again after us: wait until it is through.
        $lock = Cache::lock("appsx:step:{$task->id}", 70);
        try {
            $lock->block(50);
        } catch (LockTimeoutException) {
            throw new Refused('busy', 409);
        }
        try {
            $task->refresh();
            if ($task->state === 'running') {
                if (isset($task->data['line'])) {
                    Work::restore($task);
                    $machine = new Machine($server);
                    $machine->power('kill');
                    for ($i = 0; $i < 15 && $machine->state() !== 'offline'; $i++) {
                        sleep(1);
                    }
                }
                $task->put('problem', ['key' => 'stopped', 'values' => []]);
                Work::end($task, $server, 'failed');
            }
        } finally {
            $lock->release();
        }

        return new JsonResponse(['job' => $task->shown(false)]);
    }
}
