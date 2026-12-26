<?php
// Every route through the real panel, its queue worker and a real node, on the test servers made by tests/seed.php.
// It needs a git host (tests/gitserve.py) with the repositories of tests/repos.sh.
//   docker exec <panel> php /tmp/appsx-panel.php [part…]      parts: rights deploy hook private env packages python starters large many zrzur ssrf gone
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
foreach ([Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, Illuminate\Routing\Middleware\ThrottleRequests::class] as $class) {
    $app->bind($class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
}
$git = rtrim((string) (getenv('APPS_GIT') ?: 'http://host.docker.internal:18765'), '/');
$parts = array_slice($argv, 1) ?: ['rights', 'deploy', 'hook', 'private', 'env', 'packages', 'python', 'starters', 'large', 'many', 'zrzur', 'ssrf', 'gone'];
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$content = '';
$send = function (?User $user, string $method, string $url, ?string $body = null, array $headers = []) use ($app, $kernel, &$content): int {
    $app->forgetScopedInstances();
    $request = Request::create($url, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'] + $headers, content: $body);
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $answer = $kernel->handle($request);
    $content = (string) $answer->getContent();
    if ($answer->getStatusCode() >= 500) {
        echo $answer->getStatusCode(), " $method $url: ", substr($content, 0, 900), "\n";
    }

    return $answer->getStatusCode();
};
$server = fn (string $kind): Server => Server::query()->where('egg_id', Egg::query()->where('name', "appsx-test-$kind bot")->value('id'))->firstOrFail();
$ask = fn (?User $user, Server $on, string $method, string $path = '', array $body = []): int => $send($user, $method, "/api/client/servers/{$on->uuid}/extensions/apps$path", $method === 'GET' ? null : json_encode($body));
$json = function (?string $key = null) use (&$content): mixed {
    return data_get(json_decode($content, true), $key);
};
$admin = User::query()->where('username', 'admin')->first() ?? User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
$node = $server('node');
$files = fn (Server $on) => Daemon::server($on)->files();
$read = function (Server $on, string $path) use ($files): ?string {
    try {
        return $files($on)->getContent("/$path");
    } catch (Throwable) {
        return null;
    }
};
$names = fn (Server $on, string $folder = '/') => array_column($files($on)->getDirectory($folder), 'name');
$state = fn (Server $on): string => (string) (Daemon::server($on)->details()['state'] ?? '');
$logs = function (Server $on): string {
    // While a container is being made, the node answers 500.
    try {
        return implode("\n", Daemon::server($on)->logs(100));
    } catch (Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException) {
        return '';
    }
};
$kill = function (Server $on) use ($state): void {
    Daemon::server($on)->power('kill');
    for ($i = 0; $i < 30 && $state($on) !== 'offline'; $i++) {
        sleep(1);
    }
};
// The panel's queue worker does the work; this only waits for it.
$wait = function (Server $on) use ($ask, $json, $admin): array {
    $began = microtime(true);
    do {
        sleep(3);
        $ask($admin, $on, 'GET', '/job');
    } while ($json('job.state') === 'running' && microtime(true) - $began < 240);
    $job = (array) $json('job');
    echo '   job ', $job['kind'] ?? '', ' ', $job['state'] ?? '', ' after ', round(microtime(true) - $began), ' s', isset($job['problem']['key']) ? " ({$job['problem']['key']})" : '', "\n";

    return $job;
};
$bring = function (Server $on, ?string $commit = null, array $theirs = [], bool $restart = true) use ($ask, $json, $admin, $wait, $is): array {
    $is('look', 200, $ask($admin, $on, 'POST', '/code/look', $commit ? ['commit' => $commit] : []));
    $plan = (array) $json();
    $is('get', 202, $ask($admin, $on, 'POST', '/code/get', ['commit' => $plan['commit'] ?? str_repeat('0', 40), 'theirs' => $theirs, 'restart' => $restart]));

    return [$plan, $wait($on)];
};
$connect = function (Server $on, string $repo, string $branch = 'main', array $more = []) use ($ask, $admin, $git): int {
    return $ask($admin, $on, 'PUT', '/code', ['address' => "$git/$repo", 'branch' => $branch] + $more);
};

if (in_array('rights', $parts, true)) {
    echo "rights\n";
    $is('the page belongs to a server that runs a program', [200, true], [$ask($admin, $server('node'), 'GET', '/here'), $json('show')]);
    [$full, $less, $out] = array_map(fn (string $name) => User::query()->where('username', $name)->firstOrFail(), ['appsxsub', 'appsxless', 'appsxout']);
    Subuser::query()->where('server_id', $node->id)->delete();
    $all = ['websocket.connect', 'control.console', 'control.start', 'control.stop', 'control.restart', 'file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive', 'startup.read', 'startup.update',
        'ext.apps.view', 'ext.apps.code', 'ext.apps.settings', 'ext.apps.secrets', 'ext.apps.packages', 'ext.apps.start'];
    Subuser::query()->forceCreate(['user_id' => $full->id, 'server_id' => $node->id, 'permissions' => $all]);
    // Has the files and the panel's rights, but of ours only the sight of the page.
    Subuser::query()->forceCreate(['user_id' => $less->id, 'server_id' => $node->id, 'permissions' => array_values(array_filter($all, fn ($p) => ! str_starts_with($p, 'ext.apps.') || $p === 'ext.apps.view'))]);
    $routes = [
        ['GET', '', [], 'view'], ['GET', '/job', [], 'view'], ['GET', '/env', [], 'settings'], ['PUT', '/env', ['set' => []], 'settings'], ['POST', '/env/reveal', ['name' => 'X'], 'secrets'],
        ['PUT', '/code', ['address' => 'https://example.invalid/x'], 'code'], ['DELETE', '/code', [], 'code'], ['POST', '/code/look', [], 'code'], ['POST', '/code/get', ['commit' => str_repeat('a', 40), 'restart' => false], 'code'],
        ['PUT', '/code/auto', ['auto' => 'off'], 'code'], ['POST', '/code/hook', [], 'code'], ['POST', '/packages', ['action' => 'add', 'name' => 'ms'], 'packages'], ['POST', '/packages/install', [], 'packages'],
        ['POST', '/packages/audit', [], 'packages'], ['PUT', '/start', ['file' => 'index.js'], 'start'], ['POST', '/starters', ['name' => 'static'], 'code'],
    ];
    foreach ($routes as [$method, $path, $body, $right]) {
        $is("guest $method $path", 401, $ask(null, $node, $method, $path, $body));
        $is("stranger $method $path", 404, $ask($out, $node, $method, $path, $body));
        $got = $ask($less, $node, $method, $path, $body);
        $is("without right $method $path", $right === 'view' ? 200 : 403, $got);
        foreach (['subuser' => $full, 'admin' => $admin] as $who => $user) {
            $got = $ask($user, $node, $method, $path, $body);
            $is("$who $method $path is not refused for rights", true, $got !== 403 && $got !== 401 && $got !== 404 && $got < 500);
        }
    }
    // Our right without the panel's right it leans on counts for nothing.
    Subuser::query()->where('user_id', $less->id)->update(['permissions' => json_encode(['websocket.connect', 'ext.apps.view', 'ext.apps.code', 'ext.apps.settings', 'ext.apps.packages', 'ext.apps.start'])]);
    foreach ([['POST', '/code/look'], ['GET', '/env'], ['POST', '/packages/install'], ['PUT', '/start']] as [$method, $path]) {
        $is("leaning $path", 403, $ask($less, $node, $method, $path, ['file' => 'index.js']));
    }
    $is('view without files', 200, $ask($less, $node, 'GET'));
    $is('no files told', null, $json('project'));
    Subuser::query()->where('server_id', $node->id)->delete();
    $is('here', 200, $ask($admin, $node, 'GET', '/here'));
    $is('here: an app', true, $json('show'));
    $survival = Server::query()->where('name', 'Survival')->firstOrFail();
    // With Plans on the panel the page can be closed for games, and then the question is refused altogether.
    $told = $ask($admin, $survival, 'GET', '/here');
    $is('here: a game is none', true, $told === 200 && $json('show') === false || $told === 403);
    // The questions above started a job of their own. The next part begins when the queue has ended it: one job at a time.
    $wait($node);
}

if (in_array('deploy', $parts, true)) {
    echo "deploy\n";
    $kill($node);
    $ask($admin, $node, 'DELETE', '/code');
    $files($node)->deleteFiles('/', array_values(array_filter($names($node), fn ($n) => $n !== null)) ?: ['nothing']);
    $startup = $node->fresh()->startup;
    $is('connect', 200, $connect($node, 'node-app.git'));
    $is('branches', true, in_array('v2', (array) $json('branches'), true));
    [$plan, $job] = $bring($node);
    $is('first: files added', 34, $plan['counts']['added'] ?? 0);
    $is('first: done', 'done', $job['state'] ?? '');
    sleep(2);
    $is('running', 'running', $state($node));
    $is('log v1', true, str_contains($logs($node), 'Ready: greeter v1, waits 172800000'));
    $is('installed', true, in_array('ms', $names($node, '/node_modules'), true));
    $is('start line back', $startup, $node->fresh()->startup);
    $first = $plan['commit'] ?? '';
    $ask($admin, $node, 'GET');
    $is('overview', ['running', 'node', 'npm', 'index.js'], [$json('state'), $json('project.language'), $json('project.manager'), $json('start.value')]);
    $is('missing named', ['GREETER_TOKEN', 'GREETING'], $json('missing'));
    $is('nothing again', 200, $ask($admin, $node, 'POST', '/code/look'));
    $is('same', [0, 0, 0], array_values((array) $json('counts')));

    // A file edited here that the repository did not change is listed too, stays, and is replaced only when ticked.
    $files($node)->putContent('/lib/part5.js', "module.exports = 'mine';\n");
    $is('look with an edit', 200, $ask($admin, $node, 'POST', '/code/look'));
    $is('edit listed', [['path' => 'lib/part5.js', 'why' => 'edited']], $json('kept'));
    $is('not counted as a change', [0, 0, 0], array_values((array) $json('counts')));
    $bring($node, null, [], false);
    $is('edit stays', "module.exports = 'mine';\n", $read($node, 'lib/part5.js'));
    $bring($node, null, ['lib/part5.js'], false);
    $is('ticked: replaced', true, str_starts_with((string) $read($node, 'lib/part5.js'), 'module.exports = 5;'));

    // Somebody edits on the server; the next version must not silently lose it.
    $files($node)->putContent('/README.md', "my own words\n");
    $files($node)->putContent('/notes.txt', 'mine');
    $is('to v2', 200, $connect($node, 'node-app.git', 'v2'));
    [$plan, $job] = $bring($node);
    $is('v2 plan', [1, 1, 1], array_values((array) ($plan['counts'] ?? [])));
    $is('v2 kept', [['path' => 'README.md', 'why' => 'edited']], $plan['kept'] ?? []);
    $is('v2 done', 'done', $job['state'] ?? '');
    $is('mine stays', "my own words\n", $read($node, 'README.md'));
    $is('untracked stays', 'mine', $read($node, 'notes.txt'));
    $is('removed', false, in_array('part1.js', $names($node, '/lib'), true));
    sleep(2);
    $is('log v2', true, str_contains($logs($node), 'greeter v2'));
    $is('copy kept', true, (bool) preg_grep('/^before-.*\.tar\.gz$/', $names($node, '/.appsx')));
    $is('no archive left', [], array_values(preg_grep('/^\.appsx-/', $names($node))));

    // Take theirs.
    $files($node)->putContent('/index.js', "console.log('Ready: mine'); setInterval(()=>{},1000);\n");
    [$plan] = $bring($node, $first, ['index.js']);
    $is('back with theirs', true, str_contains((string) $read($node, 'index.js'), 'greeter v1'));
    $is('removed file back', true, in_array('part1.js', $names($node, '/lib'), true));

    // Break it on purpose, then go back.
    $is('to broken', 200, $connect($node, 'node-app.git', 'broken'));
    [, $job] = $bring($node, null, ['index.js']);
    $is('broken fails at start', ['failed', 'start_failed'], [$job['state'] ?? '', $job['problem']['key'] ?? '']);
    $is('broken line', true, str_contains($job['problem']['values']['line'] ?? '', 'SyntaxError'));
    $ask($admin, $node, 'GET');
    $is('health syntax', 'syntax', $json('health.why'));
    $good = $json('code.history.1.commit');
    [, $job] = $bring($node, $good, ['index.js']);
    $is('went back', 'done', $job['state'] ?? '');
    sleep(2);
    $is('runs again', 'running', $state($node));

    $is('to missing', 200, $connect($node, 'node-app.git', 'missing'));
    [, $job] = $bring($node, null, ['index.js']);
    $ask($admin, $node, 'GET');
    $is('health module', ['module', 'not-there'], [$json('health.why'), $json('health.what')]);
    $is('start line still right', $startup, $node->fresh()->startup);

    // Two at once: the second is told to wait.
    $connect($node, 'node-app.git', 'main');
    $ask($admin, $node, 'POST', '/code/look');
    $commit = $json('commit');
    $is('one', 202, $ask($admin, $node, 'POST', '/code/get', ['commit' => $commit, 'restart' => true, 'theirs' => ['index.js']]));
    $is('two', 409, $ask($admin, $node, 'POST', '/code/get', ['commit' => $commit, 'restart' => true]));
    sleep(6);
    $is('stop', 200, $ask($admin, $node, 'POST', '/job/stop'));
    $is('start line after stop', $startup, $node->fresh()->startup);
    [, $job] = $bring($node, null, ['index.js']);
    $is('again after stop', 'done', $job['state'] ?? '');
    ($job['state'] ?? '') === 'done' || print('   it stands at '.json_encode(array_diff_key($job, ['output' => 0, 'plan' => 0]))."\n");
}

if (in_array('hook', $parts, true)) {
    echo "hook\n";
    $connect($node, 'node-app.git', 'main');
    $is('auto hook', 200, $ask($admin, $node, 'PUT', '/code/auto', ['auto' => 'hook']));
    $is('hook shown', 200, $ask($admin, $node, 'POST', '/code/hook'));
    [$url, $secret] = [parse_url((string) $json('url'), PHP_URL_PATH), (string) $json('secret')];
    $body = json_encode(['ref' => 'refs/heads/main', 'after' => bin2hex(random_bytes(20))]);
    $signed = ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)];
    $is('unsigned', 404, $send(null, 'POST', $url, $body));
    $is('wrong signature', 404, $send(null, 'POST', $url, $body, ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'nope')]));
    $is('unknown hook', 404, $send(null, 'POST', '/extensions/apps/hook/'.str_repeat('a', 40), $body, $signed));
    $is('github', 202, $send(null, 'POST', $url, $body, $signed));
    $job = $wait($node);
    $is('auto deploy', ['auto', 'done'], [$job['kind'] ?? '', $job['state'] ?? '']);
    $is('replay', 200, $send(null, 'POST', $url, $body, $signed));
    $is('replay seen', 'seen', $json('did'));
    $other = json_encode(['ref' => 'refs/heads/v2']);
    $is('other branch', 200, $send(null, 'POST', $url, $other, ['HTTP_X_GITEA_SIGNATURE' => hash_hmac('sha256', $other, $secret)]));
    $is('other', 'other', $json('did'));
    $lab = json_encode(['ref' => 'refs/heads/main', 'n' => 1]);
    $is('gitlab wrong', 404, $send(null, 'POST', $url, $lab, ['HTTP_X_GITLAB_TOKEN' => 'nope']));
    $is('gitlab', 202, $send(null, 'POST', $url, $lab, ['HTTP_X_GITLAB_TOKEN' => $secret]));
    $wait($node);
    $ask($admin, $node, 'POST', '/code/hook', ['new' => true]);
    $is('old address dead', 404, $send(null, 'POST', $url, $lab.' ', ['HTTP_X_GITLAB_TOKEN' => $secret]));

    // By time: the tick finds the new commit by itself.
    $connect($node, 'node-app.git', 'v2');
    $ask($admin, $node, 'PUT', '/code/auto', ['auto' => 'time', 'every' => 15]);
    // Wait for a job that is new: the last one may be an automatic one from the webhooks above.
    $last = (int) DB::table('appsx_jobs')->where('server_id', $node->id)->max('id');
    DB::table('appsx_apps')->where('server_id', $node->id)->update(['checked' => 0]);
    echo "   waiting for the minute\n";
    for ($i = 0; $i < 60 && (int) DB::table('appsx_jobs')->where('server_id', $node->id)->max('id') === $last; $i++) {
        sleep(3);
    }
    $job = $wait($node);
    $is('timed deploy', ['auto', 'done'], [$job['kind'] ?? '', $job['state'] ?? '']);
    $is('timed brought v2', true, str_contains((string) $read($node, 'index.js'), 'v2'));
    $ask($admin, $node, 'PUT', '/code/auto', ['auto' => 'off']);
}

if (in_array('private', $parts, true)) {
    echo "private\n";
    $empty = $server('empty');
    $ask($admin, $empty, 'DELETE', '/code');
    $is('no token', 422, $connect($empty, 'private-py.git'));
    $is('says private', 'git_private', $json('errors.0.code'));
    $connect($empty, 'private-py.git', 'main', ['token' => 'wrong']);
    $is('says token', 'git_token', $json('errors.0.code'));
    $is('right token', 200, $connect($empty, 'private-py.git', 'main', ['token' => 'test-token-123']));
    $ask($admin, $empty, 'GET');
    $is('token never back', false, str_contains($content, 'test-token-123'));
    $is('has token', true, $json('code.has_token'));
    $stored = (string) DB::table('appsx_apps')->where('server_id', $empty->id)->value('token');
    $is('encrypted', [true, false], [$stored !== '', str_contains($stored, 'test-token-123')]);
    $is('look with stored', 200, $ask($admin, $empty, 'POST', '/code/look'));
    // Another address: the stored token does not travel there.
    $connect($empty, 'py-app.git');
    $is('token dropped', null, DB::table('appsx_apps')->where('server_id', $empty->id)->value('token'));
    $is('not in activity', 0, ActivityLog::query()->where('properties', 'like', '%test-token-123%')->count());
    $ask($admin, $empty, 'DELETE', '/code');
}

if (in_array('env', $parts, true)) {
    echo "env\n";
    $secret = 'sk-test-9f3a1c77b2';
    $files($node)->putContent('/.env', "# keys\nGREETING=hello\n");
    $files($node)->putContent('/.env.example', "GREETER_TOKEN=\nGREETING=hello\n");
    $is('save', 200, $ask($admin, $node, 'PUT', '/env', ['set' => ['GREETER_TOKEN' => $secret, 'PAGE' => 'two words']]));
    $is('written', "# keys\nGREETING=hello\nGREETER_TOKEN=$secret\nPAGE='two words'\n", $read($node, '.env'));
    $is('show', 200, $ask($admin, $node, 'GET', '/env'));
    $is('secret not sent', false, str_contains($content, $secret));
    $ask($admin, $node, 'GET');
    $is('secret not in overview', false, str_contains($content, $secret));
    $is('reveal', 200, $ask($admin, $node, 'POST', '/env/reveal', ['name' => 'GREETER_TOKEN']));
    $is('revealed', $secret, $json('value'));
    $is('never in activity', 0, ActivityLog::query()->where('properties', 'like', "%$secret%")->count());
    $is('bad name', 422, $ask($admin, $node, 'PUT', '/env', ['set' => ['A B' => '1']]));
    $is('newline', 422, $ask($admin, $node, 'PUT', '/env', ['set' => ['A' => "1\nB=2"]]));
    $is('remove', 200, $ask($admin, $node, 'PUT', '/env', ['remove' => ['PAGE']]));
    $is('removed', false, str_contains((string) $read($node, '.env'), 'PAGE'));
    $connect($node, 'node-app.git', 'main');
    $bring($node, null, ['index.js', '.env.example']);
    $is('.env survives a deploy', true, str_contains((string) $read($node, '.env'), $secret));
    // A program that prints its secret: the page does not show it.
    $files($node)->putContent('/index.js', "process.loadEnvFile(); console.log('Error: token ' + process.env.GREETER_TOKEN); process.exit(1);\n");
    $kill($node);
    Daemon::server($node)->power('start');
    for ($i = 0; $i < 40; $i++) {
        sleep(3);
        $ask($admin, $node, 'GET');
        if ($json('health.line') !== null) {
            break;
        }
    }
    $is('masked', [false, true], [str_contains($content, $secret), str_contains((string) $json('health.line'), '•••')]);
}

if (in_array('packages', $parts, true)) {
    echo "packages\n";
    // A file only changed here is left alone by a deploy: take it away, so that the repository's comes back.
    $files($node)->deleteFiles('/', ['index.js']);
    $connect($node, 'node-app.git', 'main');
    $bring($node, null, ['index.js']);
    $is('add', 202, $ask($admin, $node, 'POST', '/packages', ['action' => 'add', 'name' => 'is-number', 'version' => '7.0.0']));
    $job = $wait($node);
    $is('added', 'done', $job['state'] ?? '');
    $ask($admin, $node, 'GET');
    $list = array_column((array) $json('project.packages'), 'has', 'name');
    $is('listed', ['ms' => '2.1.3', 'is-number' => '7.0.0'], array_intersect_key($list, ['ms' => 1, 'is-number' => 1]) ? ['ms' => $list['ms'] ?? null, 'is-number' => $list['is-number'] ?? null] : []);
    $is('runs after', 'running', $state($node));
    $ask($admin, $node, 'POST', '/packages', ['action' => 'remove', 'name' => 'is-number']);
    $wait($node);
    $is('gone', false, str_contains((string) $read($node, 'package.json'), 'is-number'));
    $is('injection', 422, $ask($admin, $node, 'POST', '/packages', ['action' => 'add', 'name' => 'ms; rm -rf .']));
    $is('option', 422, $ask($admin, $node, 'POST', '/packages', ['action' => 'add', 'name' => '--prefix=/']));
    $is('audit', 202, $ask($admin, $node, 'POST', '/packages/audit'));
    $job = $wait($node);
    $is('audit read', [ 'done', 0], [$job['state'] ?? '', $job['result']['audit']['total'] ?? null]);
    $ask($admin, $node, 'POST', '/packages', ['action' => 'add', 'name' => 'this-package-does-not-exist-appsx-1']);
    $job = $wait($node);
    $is('a fault is named', ['failed', 'install_failed'], [$job['state'] ?? '', $job['problem']['key'] ?? '']);
}

if (in_array('python', $parts, true)) {
    echo "python\n";
    $py = $server('python');
    $kill($py);
    $ask($admin, $py, 'DELETE', '/code');
    $is('connect', 200, $connect($py, 'py-app.git'));
    [, $job] = $bring($py, null, [], true);
    $is('done', 'done', $job['state'] ?? '');
    $ask($admin, $py, 'GET');
    $is('python', ['python', 'pip', '1.17.0'], [$json('project.language'), $json('project.manager'), $json('project.packages.0.has')]);
    // It was off, so it stays off; start it and look.
    Daemon::server($py)->power('start');
    sleep(6);
    $is('runs', true, str_contains($logs($py), 'Ready: py v1 1.17.0'));
    $ask($admin, $py, 'POST', '/packages', ['action' => 'add', 'name' => 'iniconfig', 'version' => '2.0.0']);
    $job = $wait($py);
    $is('pip add', ['done', true], [$job['state'] ?? '', str_contains((string) $read($py, 'requirements.txt'), 'iniconfig==2.0.0')]);
    $ask($admin, $py, 'POST', '/packages', ['action' => 'remove', 'name' => 'iniconfig']);
    $job = $wait($py);
    $is('pip remove', ['done', false], [$job['state'] ?? '', str_contains((string) $read($py, 'requirements.txt'), 'iniconfig')]);
    $files($py)->putContent('/main2.py', "print('Ready')\n");
    $is('start file', 200, $ask($admin, $py, 'PUT', '/start', ['file' => 'main2.py']));
    $is('variable', 'main2.py', $py->fresh()->variables()->where('env_variable', 'PY_FILE')->first()->server_value);
    $is('unknown file', 422, $ask($admin, $py, 'PUT', '/start', ['file' => 'nothere.py']));
    $ask($admin, $py, 'PUT', '/start', ['file' => 'app.py']);
    $kill($py);
}

if (in_array('starters', $parts, true)) {
    echo "starters\n";
    $empty = $server('empty');
    $clear = function () use ($empty, $ask, $admin, $files, $names, $kill): void {
        $kill($empty);
        $ask($admin, $empty, 'DELETE', '/code');
        if ($names($empty) !== []) {
            $files($empty)->deleteFiles('/', $names($empty));
        }
    };
    $clear();
    $ask($admin, $empty, 'GET');
    $offered = (array) $json('starters');
    $is('zrzur first', 'zrzur', $offered[0]['name'] ?? null);
    $is('python templates say why', ['Python', 'Python'], array_values(array_filter(array_column($offered, 'needs'))));
    $is('not a starter', 422, $ask($admin, $empty, 'POST', '/starters', ['name' => '../x']));
    $is('wrong runtime', 422, $ask($admin, $empty, 'POST', '/starters', ['name' => 'flask']));
    $is('line in a value', 422, $ask($admin, $empty, 'POST', '/starters', ['name' => 'zrzur', 'values' => ['ZRZUR_BOT_TOKEN' => "a\nB=2"]]));
    // Without a token: files and packages, no start, and the name of what is missing.
    $is('bot without token', 202, $ask($admin, $empty, 'POST', '/starters', ['name' => 'zrzur']));
    $job = $wait($empty);
    $is('set up', ['done', ['ZRZUR_BOT_TOKEN', 'ZRZUR_BOT_ID'], 'skipped'], [$job['state'] ?? '', $job['result']['missing'] ?? null, $job['steps'][2]['state'] ?? '']);
    $is('package there', true, in_array('@zrzur', $names($empty, '/node_modules'), true));
    // With a wrong token it starts, falls over, and says so.
    $clear();
    $wrong_token = 'not-a-real-token-123456';
    $is('bot with a wrong token', 202, $ask($admin, $empty, 'POST', '/starters', ['name' => 'zrzur', 'values' => ['ZRZUR_BOT_TOKEN' => $wrong_token, 'ZRZUR_BOT_ID' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']]));
    $job = $wait($empty);
    $is('start failed', ['failed', 'start_failed'], [$job['state'] ?? '', $job['problem']['key'] ?? '']);
    $ask($admin, $empty, 'GET');
    $is('token named', 'bot_token', $json('health.why'));
    $is('token not told', false, str_contains($content, $wrong_token));
    $is('token not stored with the job', 0, DB::table('appsx_jobs')->where('data', 'like', "%$wrong_token%")->count());
    // The Python bot, on the Python server.
    $py = $server('python');
    $kill($py);
    $ask($admin, $py, 'DELETE', '/code');
    if ($names($py) !== []) {
        $files($py)->deleteFiles('/', $names($py));
    }
    $is('python bot with a wrong token', 202, $ask($admin, $py, 'POST', '/starters', ['name' => 'zrzur-py', 'values' => ['ZRZUR_BOT_TOKEN' => $wrong_token]]));
    $job = $wait($py);
    $is('python start failed', ['failed', 'start_failed'], [$job['state'] ?? '', $job['problem']['key'] ?? '']);
    $ask($admin, $py, 'GET');
    $is('python token named', 'bot_token', $json('health.why'));
    $kill($py);
    $files($py)->deleteFiles('/', $names($py));
    $clear();
    $is('express', 202, $ask($admin, $empty, 'POST', '/starters', ['name' => 'express']));
    $job = $wait($empty);
    $is('site online', ['done', [], 'done', true], [$job['state'] ?? '', $job['result']['missing'] ?? null, $job['steps'][2]['state'] ?? '', $job['result']['site'] ?? null]);
    $is('not empty', 422, $ask($admin, $empty, 'POST', '/starters', ['name' => 'static']));
    $clear();
    $is('static', 202, $ask($admin, $empty, 'POST', '/starters', ['name' => 'static']));
    $job = $wait($empty);
    $is('static online', ['done', 'skipped', 'done'], [$job['state'] ?? '', $job['steps'][1]['state'] ?? '', $job['steps'][2]['state'] ?? '']);
    $is('public page there', true, in_array('index.html', $names($empty, '/public'), true));
    $kill($empty);
}

if (in_array('large', $parts, true)) {
    echo "large\n";
    $empty = $server('empty');
    $kill($empty);
    $ask($admin, $empty, 'DELETE', '/code');
    if ($names($empty) !== []) {
        $files($empty)->deleteFiles('/', $names($empty));
    }
    $is('connect', 200, $connect($empty, 'large.git'));
    $timed = function (Closure $what): float {
        $began = microtime(true);
        $what();

        return round(microtime(true) - $began, 1);
    };
    $first = $timed(function () use ($is, $ask, $admin, $empty): void {
        $is('look', 200, $ask($admin, $empty, 'POST', '/code/look'));
    });
    $plan = (array) $json();
    $is('5000 files and the program', 5001, $plan['counts']['added'] ?? 0);
    $began = microtime(true);
    $is('get', 202, $ask($admin, $empty, 'POST', '/code/get', ['commit' => $plan['commit'], 'restart' => false]));
    $job = $wait($empty);
    $all = round(microtime(true) - $began, 1);
    $is('done', 'done', $job['state'] ?? '');
    $again = $timed(function () use ($is, $ask, $admin, $empty): void {
        $is('look again', 200, $ask($admin, $empty, 'POST', '/code/look'));
    });
    $is('nothing to change', [0, 0, 0, []], [...array_values((array) $json('counts')), $json('kept')]);
    echo "   timing: preview {$first} s, deploy {$all} s, preview when nothing changed {$again} s, peak ".round(memory_get_peak_usage() / 1048576)." MB\n";
    $ask($admin, $empty, 'DELETE', '/code');
    $files($empty)->deleteFiles('/', $names($empty));
}

// A folder with 20,000 files, through the panel's own queue worker and its own limit of memory.
if (in_array('many', $parts, true)) {
    echo "many\n";
    $empty = $server('empty');
    $kill($empty);
    $ask($admin, $empty, 'DELETE', '/code');
    if ($names($empty) !== []) {
        $files($empty)->deleteFiles('/', $names($empty));
    }
    $files($empty)->putContent('/package.json', '{"name":"many","version":"1.0.0"}');
    $files($empty)->putContent('/index.js', "console.log('Ready')\n");
    $entries = [];
    for ($i = 1; $i <= 20000; $i++) {
        $entries["log-$i.txt"] = ['data' => '', 'mode' => 0644];
    }
    (new Apps\Machine($empty))->unpack($entries);
    unset($entries);
    ini_set('memory_limit', '128M');
    // A worker that runs out of memory says so in the log. Its process number says nothing: every install of an extension restarts it.
    $out_of_memory = fn (): int => (int) shell_exec('grep -c "Allowed memory size" /app/storage/logs/laravel-'.date('Y-m-d').'.log 2>/dev/null');
    $before = $out_of_memory();
    $began = microtime(true);
    $is('the page with 20,000 files', 200, $ask($admin, $empty, 'GET'));
    $page = round(microtime(true) - $began, 1);
    $is('install with 20,000 files', 202, $ask($admin, $empty, 'POST', '/packages/install'));
    $job = $wait($empty);
    $is('done through the queue', 'done', $job['state'] ?? '');
    $is('no memory ran out', $before, $out_of_memory());
    echo "   timing: page with 20,000 files {$page} s, peak ".round(memory_get_peak_usage() / 1048576)." MB\n";
    $kill($empty);
    $files($empty)->deleteFiles('/', array_map(fn (int $i): string => "log-$i.txt", range(1, 20000)));
    $files($empty)->deleteFiles('/', array_keys((new Apps\Machine($empty))->list()));
}

if (in_array('zrzur', $parts, true)) {
    echo "zrzur\n";
    if (! class_exists(ZrzurBot\Kinds::class)) {
        echo "   skipped: Zrzur Bot is not installed on this panel\n";
    } else {
        $kinds = ZrzurBot\Kinds::all();
        foreach (['deploy_done', 'deploy_failed', 'crashing'] as $kind) {
            $mine = array_values(array_filter(array_keys($kinds), fn ($id) => str_contains((string) $id, 'apps') && str_ends_with((string) $id, $kind)));
            $is("kind $kind", 1, count($mine));
        }
        $is('the sentence', 'Deployed b2fffb0 on Greeter bot: Greet faster', ZrzurBot\Kinds::say('apps', 'deploy_done_text', 'en', ['commit' => 'b2fffb0', 'server' => 'Greeter bot', 'title' => 'Greet faster']));
    }
}

if (in_array('ssrf', $parts, true)) {
    echo "ssrf\n";
    foreach (['https://127.0.0.1/x.git', 'https://10.0.0.5/x.git', 'https://169.254.169.254/latest', 'https://[::1]/x', 'https://localhost/x', 'http://github.com/x/y', 'https://user:pw@github.com/x', 'file:///etc/passwd', 'ssh://git@github.com/x', 'http://host.docker.internal:80/x', 'https://panel/x', 'https://github.com/x?u=1'] as $bad) {
        $code = $ask($admin, $node, 'PUT', '/code', ['address' => $bad]);
        $is("refused $bad", [422, true], [$code, in_array($json('errors.0.code'), ['address', 'address_private', 'address_unknown'], true)]);
    }
}

if (in_array('gone', $parts, true)) {
    echo "gone\n";
    // What stays behind when a server is deleted goes at night, what belongs to a server stays.
    DB::beginTransaction();
    $none = (int) DB::table('servers')->max('id') + 1000;
    DB::table('appsx_apps')->insert(['server_id' => $none]);
    foreach ([$none, $node->id] as $at) {
        DB::table('appsx_jobs')->insert(['uuid' => (string) Illuminate\Support\Str::uuid(), 'server_id' => $at, 'kind' => 'gonetest', 'state' => 'done', 'data' => '{}', 'touched' => time(), 'created_at' => now()]);
    }
    $live = DB::table('appsx_apps')->whereIn('server_id', DB::table('servers')->select('id'))->count();
    Apps\Tick::tidy();
    $is('nothing of a deleted server', [0, 0], [DB::table('appsx_apps')->where('server_id', $none)->count(), DB::table('appsx_jobs')->where('server_id', $none)->count()]);
    $is('the others stay', [$live, 1], [DB::table('appsx_apps')->count(), DB::table('appsx_jobs')->where('kind', 'gonetest')->count()]);
    DB::rollBack();
    // Every job of the schedule asks first: with nothing set up none of them runs.
    DB::beginTransaction();
    DB::table('appsx_jobs')->delete();
    DB::table('appsx_apps')->delete();
    $schedule = new Illuminate\Console\Scheduling\Schedule();
    app(Pterodactyl\Services\Extensions\ExtensionConsoleRegistry::class)->schedule($schedule);
    $asks = fn (): array => array_map(fn (string $name): bool => collect($schedule->events())->first(fn ($event): bool => $event->description === $name)->filtersPass(app()), ['apps:tick', 'apps:tidy']);
    $is('nothing set up, no job runs', [false, false], $asks());
    DB::table('appsx_apps')->insert(['server_id' => $node->id]);
    $is('an app is there, the night tidies', true, $asks()[1]);
    // The look after the apps asks nodes and repositories: the planner only hands it to the queue, one at a time.
    Illuminate\Support\Facades\Bus::fake();
    app(Illuminate\Bus\UniqueLock::class, ['cache' => app('cache.store')])->release(new Apps\Look());
    $tick = collect($schedule->events())->first(fn ($event): bool => $event->description === 'apps:tick');
    $tick->run(app());
    $tick->run(app());
    $is('handed to the queue, once', 1, Illuminate\Support\Facades\Bus::dispatched(Apps\Look::class)->count());
    $is('one at a time, and it ends before the worker stops it', [true, true], [new Apps\Look() instanceof Illuminate\Contracts\Queue\ShouldBeUnique, (new Apps\Look())->timeout < 60]);
    app(Illuminate\Bus\UniqueLock::class, ['cache' => app('cache.store')])->release(new Apps\Look());
    DB::rollBack();
}

echo "$asked checks, $wrong wrong\n";
// The line tests/run.sh reads.
echo implode(' ', $parts).": ".($asked - $wrong)." right".($wrong ? ", $wrong wrong" : '')."\n";
exit($wrong === 0 ? 0 : 1);
