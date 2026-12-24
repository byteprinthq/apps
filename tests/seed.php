<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\{CreatesServers, DeletesServers};
use Pterodactyl\Models\{Allocation, Egg, EggVariable, Server, User};
use Pterodactyl\Services\Extensions\ExtensionSettings;

if (($argv[1] ?? '') === 'remove') {
    foreach (Server::query()->where('name', 'like', '%')->whereIn('egg_id', Egg::query()->where('name', 'like', 'appsx-test-%')->pluck('id'))->get() as $s) { app(DeletesServers::class)->delete($s, true); echo "deleted {$s->name}\n"; }
    foreach (Egg::query()->where('name', 'like', 'appsx-test-%')->get() as $e) { EggVariable::query()->where('egg_id', $e->id)->delete(); $e->delete(); }
    User::query()->where('username', 'like', 'appsx%')->get()->each->delete();
    // Deleting a server empties the note of its allocation, so they are known by their ports.
    $from = (int) (getenv('APPS_PORT') ?: 47610);
    Allocation::query()->where('ip', '127.0.0.1')->whereBetween('port', [$from + 1, $from + 3])->whereNull('server_id')->delete();
    (new ExtensionSettings('apps'))->set('private_origins', '');
    exit;
}
$base = Egg::query()->where('name', 'Test game')->first() ?? Egg::query()->orderBy('id')->firstOrFail();
$admin = User::query()->where('username', 'admin')->first() ?? User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
$onNode = Server::query()->where('name', 'Survival')->value('node_id') ?? Pterodactyl\Models\Node::query()->orderBy('id')->value('id');
// Ports of their own: other panels on the same computer use the low numbers.
$port = (int) (getenv('APPS_PORT') ?: 47610);
$make = function (string $kind, string $image, string $startup, array $vars, string $server) use ($base, $admin, $onNode, &$port) {
    $allocation = Allocation::query()->forceCreate(['node_id' => $onNode, 'ip' => '127.0.0.1', 'port' => ++$port, 'notes' => 'appsx-test']);
    // "bot" in the name: that is how Plans, where installed, knows what kind of server this is.
    $egg = $base->replicate(); $egg->uuid = (string) Str::uuid(); $egg->name = "appsx-test-$kind bot"; $egg->description = 'test';
    $egg->docker_images = [ucfirst($kind) => $image]; $egg->startup = $startup; $egg->script_install = "#!/bin/bash\ntrue\n"; $egg->script_container = $image === '~byteprint-apps-python:1' ? 'byteprint-apps-python:1' : 'byteprint-apps-node:1';
    $egg->config_startup = '{"done": "Ready"}'; $egg->config_stop = '^C'; $egg->save();
    foreach ($vars as $env => $default) {
        EggVariable::query()->forceCreate(['egg_id' => $egg->id, 'name' => $env, 'description' => '', 'env_variable' => $env, 'default_value' => $default, 'user_viewable' => true, 'user_editable' => true, 'rules' => 'nullable|string']);
    }
    $s = app(CreatesServers::class)->create(['name' => $server, 'description' => '', 'owner_id' => $admin->id, 'egg_id' => $egg->id, 'image' => $image, 'startup' => $startup, 'environment' => $vars,
        'memory' => 512, 'swap' => 0, 'disk' => 2000, 'io' => 500, 'cpu' => 100, 'database_limit' => 0, 'allocation_limit' => 0, 'backup_limit' => 0, 'allocation_id' => $allocation->id]);
    // The node installs it first; until then every route answers "busy".
    for ($i = 0; $i < 90 && ! $s->fresh()->isInstalled(); $i++) {
        sleep(2);
    }
    if (! $s->fresh()->isInstalled()) {
        echo "not installed after three minutes: $kind\n";
        return $s;
    }
    echo "$kind {$s->uuid} {$s->uuidShort} {$s->id}\n";
    return $s;
};
$node = $make('node', '~byteprint-apps-node:1', 'node /home/container/{{MAIN_FILE}}', ['MAIN_FILE' => 'index.js'], 'Greeter bot');
$make('python', '~byteprint-apps-python:1', 'python /home/container/{{PY_FILE}}', ['PY_FILE' => 'app.py', 'REQUIREMENTS_FILE' => 'requirements.txt'], 'Weather service');
$make('empty', '~byteprint-apps-node:1', 'node /home/container/{{MAIN_FILE}}', ['MAIN_FILE' => 'index.js'], 'New project');
$password = 'appsx-'.Str::random(20);
foreach (['appsxsub', 'appsxless', 'appsxout'] as $name) {
    User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => $name, 'email' => "$name@example.test", 'name_first' => 'Test', 'name_last' => 'Person', 'password' => $password, 'language' => 'en', 'root_admin' => false]);
}
(new ExtensionSettings('apps'))->set('private_origins', (string) (getenv('APPS_GIT') ?: 'http://host.docker.internal:18765'));
