<?php

declare(strict_types=1);

namespace Apps;

use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionRepository;

/** What lies on the server: the language, the packages, what can be started. */
final class Project
{
    public const array START_VARIABLES = ['MAIN_FILE', 'PY_FILE', 'BOT_JS_FILE', 'BOT_PY_FILE', 'START_FILE', 'APP_FILE', 'JARFILE'];

    private const array ENDINGS = ['js', 'mjs', 'cjs', 'ts', 'py', 'php', 'jar'];

    /** @var array<string, array{language: string, deps: array<string, string>, dev: array<string, string>}> */
    public function __construct(private readonly Machine $machine) {}

    /** Does this egg run a program of the person's own? Without the extension Plans this is the only question; with it, Plans decides too. */
    public static function fits(Server $server): bool
    {
        if (! Allowed::open($server)) {
            return false;
        }
        if (class_exists(\Plans\Plans::class) && app(ExtensionRepository::class)->enabled()->has('plans')) {
            return true;
        }
        $egg = $server->egg;
        $own = array_filter(array_map(trim(...), explode(',', strtolower((string) Rules::get('eggs')))));
        if (in_array(strtolower($egg->name), $own, true)) {
            return true;
        }
        $names = $server->variables()->pluck('env_variable')->all();
        if (array_intersect($names, ['MAIN_FILE', 'PY_FILE', 'BOT_JS_FILE', 'BOT_PY_FILE', 'NODE_PACKAGES', 'PY_PACKAGES']) !== []) {
            return true;
        }

        return preg_match('~(yolks|games|apps)[:_-](nodejs|node|python|bun|deno|golang|go_|php|dotnet|dart|elixir)~i', $server->image) === 1;
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        $root = $this->machine->list();
        $has = fn (string $name): bool => ($root[$name]['file'] ?? false) === true;
        $language = match (true) {
            $has('package.json') => 'node',
            $has('requirements.txt') || $has('pyproject.toml') => 'python',
            $has('composer.json') => 'php',
            $has('go.mod') => 'go',
            $has('deno.json') => 'deno',
            default => null,
        };
        $files = [];
        foreach (['' => $root, 'src/' => ($root['src']['file'] ?? true) ? [] : $this->machine->list('src')] as $under => $entries) {
            foreach ($entries as $name => $entry) {
                $ending = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
                if ($entry['file'] && in_array($ending, self::ENDINGS, true) && ! str_starts_with((string) $name, '.')) {
                    $files[] = $under.$name;
                    $language ??= ['py' => 'python', 'php' => 'php', 'jar' => 'java'][$ending] ?? 'node';
                }
            }
        }
        sort($files);
        $packages = [];
        $manager = null;
        $scripts = [];
        if ($has('package.json')) {
            $manager = $has('pnpm-lock.yaml') ? 'pnpm' : ($has('yarn.lock') ? 'yarn' : ($has('bun.lockb') || $has('bun.lock') ? 'bun' : 'npm'));
            $data = json_decode((string) $this->machine->read('package.json', 1024 * 1024), true);
            $lock = $manager === 'npm' ? json_decode((string) $this->machine->read('package-lock.json'), true) : null;
            foreach (['dependencies' => false, 'devDependencies' => true] as $key => $dev) {
                foreach (is_array($data[$key] ?? null) ? $data[$key] : [] as $name => $wanted) {
                    $packages[] = ['name' => (string) $name, 'wanted' => is_string($wanted) ? $wanted : '', 'has' => $lock['packages']["node_modules/$name"]['version'] ?? null, 'dev' => $dev];
                }
            }
            $scripts = array_keys(is_array($data['scripts'] ?? null) ? $data['scripts'] : []);
        } elseif ($has('requirements.txt') || $has('pyproject.toml')) {
            $manager = 'pip';
            foreach (preg_split('/\r?\n/', (string) $this->machine->read('requirements.txt', 256 * 1024)) ?: [] as $line) {
                if (preg_match('/^\s*([A-Za-z0-9][A-Za-z0-9._-]*)(\[[^\]]*\])?\s*([<>=!~][^#;]*)?/', $line, $found)) {
                    $packages[] = ['name' => $found[1], 'wanted' => trim($found[3] ?? ''), 'has' => $this->installed($found[1]), 'dev' => false];
                }
            }
        } elseif ($has('composer.json')) {
            $manager = 'composer';
            $data = json_decode((string) $this->machine->read('composer.json', 1024 * 1024), true);
            $lock = json_decode((string) $this->machine->read('composer.lock'), true);
            $versions = array_column(array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []), 'version', 'name');
            foreach (['require' => false, 'require-dev' => true] as $key => $dev) {
                foreach (is_array($data[$key] ?? null) ? $data[$key] : [] as $name => $wanted) {
                    if (str_contains((string) $name, '/')) {
                        $packages[] = ['name' => (string) $name, 'wanted' => is_string($wanted) ? $wanted : '', 'has' => $versions[$name] ?? null, 'dev' => $dev];
                    }
                }
            }
        }

        return [
            'language' => $language, 'files' => array_slice($files, 0, 200), 'manager' => $manager, 'packages' => array_slice($packages, 0, 500), 'scripts' => $scripts,
            'presets' => $this->presets($packages, $files, $scripts),
            'empty' => array_filter(array_keys($root), fn ($name): bool => ! str_starts_with((string) $name, '.')) === [],
        ];
    }

    /** The version pip has put into the server's own .local folder. */
    private function installed(string $name): ?string
    {
        static $found = [];
        $key = $this->machine->server->uuid;
        if (! isset($found[$key])) {
            $found[$key] = [];
            foreach ($this->machine->list('.local/lib') as $python => $entry) {
                foreach ($this->machine->list(".local/lib/$python/site-packages") as $folder => $_) {
                    if (preg_match('/^(.+?)-([^-]+)\.dist-info$/', (string) $folder, $part)) {
                        $found[$key][strtolower(strtr($part[1], '_.', '--'))] = $part[2];
                    }
                }
            }
        }

        return $found[$key][strtolower(strtr($name, '_.', '--'))] ?? null;
    }

    /**
     * Ready starts for what was found. The command is a fixed list of words; nothing a person types gets into it.
     *
     * @return array<string, list<string>>
     */
    private function presets(array $packages, array $files, array $scripts): array
    {
        $names = array_map('strtolower', array_column($packages, 'name'));
        $module = function (string ...$wanted) use ($files): ?string {
            foreach ($wanted as $file) {
                if (in_array("$file.py", $files, true)) {
                    return str_replace('/', '.', $file);
                }
            }

            return null;
        };
        $found = [];
        if (in_array('start', $scripts, true)) {
            $found['npm_start'] = ['npm', 'start'];
        }
        if (in_array('next', $names, true)) {
            $found['next'] = ['npx', 'next', 'start', '-p', '$PORT'];
        }
        if (in_array('nuxt', $names, true)) {
            $found['nuxt'] = ['node', '.output/server/index.mjs'];
        }
        if (in_array('uvicorn', $names, true) && ($app = $module('main', 'app', 'src/main'))) {
            $found['uvicorn'] = ['python', '-m', 'uvicorn', "$app:app", '--host', '0.0.0.0', '--port', '$PORT'];
        }
        if (in_array('gunicorn', $names, true) && ($app = $module('app', 'main', 'wsgi'))) {
            $found['gunicorn'] = ['python', '-m', 'gunicorn', "$app:app", '--bind', '0.0.0.0:$PORT'];
        }
        if (in_array('flask', $names, true) && ($app = $module('app', 'main'))) {
            $found['flask'] = ['python', '-m', 'flask', '--app', $app, 'run', '--host', '0.0.0.0', '--port', '$PORT'];
        }
        if (in_array('django', $names, true) && in_array('manage.py', $files, true)) {
            $found['django'] = ['python', 'manage.py', 'runserver', '0.0.0.0:$PORT', '--noreload'];
        }

        return $found;
    }

    /** A start file of our own that runs a ready start. @param list<string> $command */
    public static function starter(array $command, bool $python): string
    {
        $list = json_encode($command, JSON_UNESCAPED_SLASHES);
        if ($python) {
            return "# Written by the App page: starts your program with a fixed command.\nimport os, sys\n\ncommand = [w.replace('\$PORT', os.environ.get('SERVER_PORT', '8000')) for w in $list]\nos.environ['PATH'] = os.path.join(os.getcwd(), '.local', 'bin') + os.pathsep + os.environ['PATH']\nos.execvp(sys.executable if command[0] == 'python' else command[0], command)\n";
        }

        return "// Written by the App page: starts your program with a fixed command.\nconst { spawn } = require('node:child_process');\nconst [program, ...words] = $list.map((word) => word.replace('\$PORT', process.env.SERVER_PORT || '3000'));\nconst child = spawn(program, words, { stdio: 'inherit' });\nfor (const signal of ['SIGINT', 'SIGTERM']) process.on(signal, () => child.kill(signal));\nchild.on('exit', (code) => process.exit(code ?? 0));\n";
    }
}
