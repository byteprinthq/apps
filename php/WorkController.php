<?php

declare(strict_types=1);

namespace Apps;

use FilesystemIterator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Pterodactyl\Contracts\Servers\UpdatesServerVariable;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Packages, the start file and the starters. */
final class WorkController
{

    public function package(Request $request, Server $server): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:add,remove,update'], 'name' => ['required', 'string', 'max:100'], 'version' => ['nullable', 'string', 'max:40']]);
        [$machine, $project] = $this->packages($request, $server);
        $version = (string) ($data['version'] ?? '');
        $command = Command::package($project['manager'], $data['action'], $data['name'], $version);
        $extra = ['command' => $command];
        if ($project['manager'] === 'pip') {
            $extra += ['pip' => [$data['action'], $data['name'], $version], 'requirements' => Work::requirementsFile($server)];
        }
        Activity::event('server:apps.package')->subject($server)->property(['action' => $data['action'], 'name' => $data['name']])->log();

        return $this->begin($request, $server, 'package', $extra, "{$data['action']} {$data['name']}");
    }

    public function install(Request $request, Server $server): JsonResponse
    {
        [, $project] = $this->packages($request, $server);
        Activity::event('server:apps.package')->subject($server)->property(['action' => 'install', 'name' => $project['manager']])->log();

        return $this->begin($request, $server, 'install', [], 'install');
    }

    public function audit(Request $request, Server $server): JsonResponse
    {
        [, $project] = $this->packages($request, $server);
        $command = Command::audit($project['manager']) ?? throw new Refused('no_audit');

        return $this->begin($request, $server, 'audit', ['command' => $command, 'audit' => true], 'audit');
    }

    /** @return array{Machine, array<string, mixed>} */
    private function packages(Request $request, Server $server): array
    {
        Rights::need($request->user(), $server, 'packages');
        if (! Allowed::limit($server, 'packages', true)) {
            throw new Refused('plan_packages', 403);
        }
        $machine = new Machine($server);
        $project = (new Project($machine))->read();
        if ($project['manager'] === null) {
            throw new Refused('no_packages');
        }

        return [$machine, $project];
    }

    private function begin(Request $request, Server $server, string $kind, array $data, string $label): JsonResponse
    {
        $on = (new Machine($server))->state();
        // The package tool may answer "weaknesses found" with an error code: that is an answer, not a fault.
        if ($kind === 'audit') {
            $data['command'] = "{ {$data['command']} || true; }";
        }
        $task = Task::begin($server, $request->user()->id, $kind, ['install', 'start'], $data + ['restart' => $on !== null && $on !== 'offline', 'label' => $label]);

        return new JsonResponse(['job' => $task->shown(false)], 202);
    }

    /** The variable of the egg that names the start file, if this person may change it. @return array{id: int, name: string, value: string, rules: mixed}|null */
    public static function variable(Server $server, User $user): ?array
    {
        $variables = $server->variables()->get()->keyBy('env_variable');
        foreach (Project::START_VARIABLES as $name) {
            $one = $variables->get($name);
            if ($one !== null && ($user->root_admin || ($one->user_viewable && $one->user_editable))) {
                return ['id' => $one->id, 'name' => $name, 'value' => (string) ($one->server_value ?? $one->default_value), 'rules' => $one->rules];
            }
        }

        return null;
    }

    public function start(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'start');
        $data = $request->validate([
            'file' => ['required_without:preset', 'string', 'max:200', 'regex:~^[A-Za-z0-9_][A-Za-z0-9_./-]*$~', 'not_regex:~\.\.~'],
            'preset' => ['required_without:file', 'string', 'max:20'],
        ]);
        $variable = self::variable($server, $request->user()) ?? throw new Refused('no_start_variable');
        $machine = new Machine($server);
        $project = (new Project($machine))->read();
        $python = str_starts_with($variable['name'], 'PY_') || str_contains($variable['name'], '_PY_') || $project['language'] === 'python';
        if (isset($data['preset'])) {
            $command = $project['presets'][$data['preset']] ?? throw new Refused('no_preset');
            if (! $request->user()->can('file.create', $server) || ! $request->user()->can('file.update', $server)) {
                throw new Refused('right', 403);
            }
            $file = $python ? 'appsx_start.py' : 'appsx_start.js';
            $this->set($server, $variable, $file);
            $machine->write($file, Project::starter($command, $python));
        } else {
            $file = $data['file'];
            if (! in_array($file, $project['files'], true)) {
                throw new Refused('no_file', 422, ['file' => $file]);
            }
            $this->set($server, $variable, $file);
        }
        Activity::event('server:apps.start')->subject($server)->property(['file' => $file])->log();

        return new JsonResponse(['file' => $file]);
    }

    private function set(Server $server, array $variable, string $value): void
    {
        if (Validator::make(['value' => $value], ['value' => $variable['rules']])->fails()) {
            throw new Refused('start_refused', 422, ['file' => $value]);
        }
        app(UpdatesServerVariable::class)->update($server, $variable['id'], $value);
    }

    /** One press: the files and the values are written here, then packages and start run as steps the person watches. */
    public function starter(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'code');
        if (! Allowed::limit($server, 'starters', true)) {
            throw new Refused('plan_starters', 403);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'in:'.implode(',', array_keys(Starters::LIST))],
            'values' => ['array', 'max:4'], 'values.*' => ['nullable', 'string', 'max:300', 'not_regex:/[\x00-\x1f]/'],
        ]);
        $name = $data['name'];
        [$start, , , $asks] = Starters::LIST[$name];
        if (($needs = Starters::lacks($server, $name)) !== null) {
            throw new Refused('wrong_runtime', 422, ['needs' => $needs]);
        }
        $values = array_filter(array_intersect_key($data['values'] ?? [], array_flip($asks)), fn ($value): bool => (string) $value !== '');
        if ($values !== [] && ! Rights::has($request->user(), $server, 'secrets')) {
            throw new Refused('right', 403);
        }
        $machine = new Machine($server);
        if (Task::query()->where('server_id', $server->id)->where('state', 'running')->exists()) {
            throw new Refused('busy', 409);
        }
        if (! (new Project($machine))->read()['empty']) {
            throw new Refused('not_empty');
        }
        $folder = dirname(__DIR__)."/resources/starters/$name";
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            // Stored as dot-… and npm-…: a file called package.json or .env would be taken for one of our own and left out of the package.
            $path = (string) preg_replace(['~(^|/)dot-~', '~(^|/)npm-~'], ['$1.', '$1'], substr(strtr($file->getPathname(), '\\', '/'), strlen($folder) + 1));
            $files[$path] = ['data' => (string) file_get_contents($file->getPathname()), 'mode' => 0644];
        }
        if ($asks !== []) {
            $files['.env'] = ['data' => Env::change((string) ($machine->read('.env', 64 * 1024) ?? ''), array_map(strval(...), $values) + array_fill_keys($asks, ''), []), 'mode' => 0600];
        }
        $machine->unpack($files);
        $variable = self::variable($server, $request->user());
        $set = false;
        if ($variable !== null && Rights::has($request->user(), $server, 'start')) {
            try {
                $this->set($server, $variable, $start);
                $set = true;
            } catch (Refused) {
                // The egg does not take this name; the page says which file to start.
            }
        }
        Activity::event('server:apps.starter')->subject($server)->property(['name' => $name])->log();

        // From now on it is watched for crashing.
        App::of($server)->forceFill(['watch' => App::of($server)->watch ?? ['on' => false]])->save();
        // What is still empty keeps the program from starting; the page names it.
        $missing = array_values(array_diff($asks, array_keys($values)));
        $may = $request->user()->can('control.start', $server) && $request->user()->can('control.stop', $server);
        $task = Task::begin($server, $request->user()->id, 'starter', $may ? ['files', 'install', 'start'] : ['files'], [
            'starter' => $name, 'restart' => $missing === [] && ($set || $variable === null), 'label' => $name,
            'result' => ['missing' => $missing, 'file' => $start, 'set' => $set, 'site' => Starters::LIST[$name][4] === 'site'],
        ]);

        return new JsonResponse(['job' => $task->shown(false), 'files' => array_keys($files)], 202);
    }
}
