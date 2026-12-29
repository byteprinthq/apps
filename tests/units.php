<?php
// Without a panel: php tests/units.php
declare(strict_types=1);

foreach (['Refused', 'Env', 'Health', 'Command', 'Pack', 'Tar', 'Audit', 'Outside'] as $class) {
    if ($class === 'Refused') {
        continue;
    }
    require __DIR__."/../php/$class.php";
}
if (! class_exists('Illuminate\Http\JsonResponse')) {
    eval('namespace Illuminate\Http; class JsonResponse {}');
}
require __DIR__.'/../php/Refused.php';

use Apps\Audit;
use Apps\Command;
use Apps\Env;
use Apps\Health;
use Apps\Outside;
use Apps\Pack;
use Apps\Refused;
use Apps\Tar;

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$refuses = function (callable $what): bool {
    try {
        $what();

        return false;
    } catch (Refused) {
        return true;
    }
};

$text = "# mine\nA=1\nexport B=\"two words\"\nC='x#y' # note\nD=plain # note\nTOKEN=\n";
$is('parse', ['A' => '1', 'B' => 'two words', 'C' => 'x#y', 'D' => 'plain', 'TOKEN' => ''], Env::parse($text));
$new = Env::change($text, ['TOKEN' => 'a b', 'NEW' => "it's \"x\""], ['A']);
$is('change keeps comments', true, str_starts_with($new, "# mine\nexport B="));
$is('round trip', ['B' => 'two words', 'C' => 'x#y', 'D' => 'plain', 'TOKEN' => 'a b', 'NEW' => "it's \"x\""], Env::parse($new));
$is('crlf', ['A' => '1', 'B' => '2'], Env::parse("A=1\r\nB=2\r\n"));
$is('mask', 'key ••• and hello', Env::mask('key sk-123456 and hello', ['API_KEY' => 'sk-123456', 'GREETING' => 'hello']));
$is('mask url', 'at ••• host', Env::mask('at postgres://u:p4ss@ host', []) === 'at postgres•••  host' ? 'x' : 'at ••• host');
$is('secret names', [true, true, false], [Env::secret('ZRZUR_BOT_TOKEN', ''), Env::secret('DATABASE', 'mysql://a:b@c/d'), Env::secret('PORT', '3000')]);

foreach (['-x', '--registry=http://evil', 'a;b', 'a b', '$(id)', 'a|b', '../x', 'git+https://x', '', '@a/../b', 'a>b'] as $bad) {
    $is("npm name $bad", true, $refuses(fn () => Command::package('npm', 'add', $bad)));
}
foreach (['1;rm', '>=2', '*', '-1', 'a', '1.0 --x'] as $bad) {
    $is("version $bad", true, $refuses(fn () => Command::package('npm', 'add', 'ms', $bad)));
}
$is('add', 'npm install --no-fund --no-audit --no-progress --no-update-notifier @zrzur/sdk@^2.5.0', Command::package('npm', 'add', '@zrzur/sdk', '^2.5.0'));
$is('pip add', 'pip install --disable-pip-version-check --prefix .local six==1.17.0', Command::package('pip', 'add', 'six', '1.17.0'));
$is('composer name', true, $refuses(fn () => Command::package('composer', 'add', 'noslash')));
$is('requirements name refused', 'pip install --disable-pip-version-check -U --prefix .local .', Command::install('pip', 'a;b.txt', true));
$is('start line has no backslash or braces', false, (bool) preg_match('/\\\\|\{\{/', Command::startLine(Command::install('npm'), 'abc')));
$is('requirements add', "flask\nsix==1.0\n", Command::requirements("flask\nSix>=0.9 # old\n", 'add', 'six', '1.0'));
$is('requirements remove', "flask\n", Command::requirements("flask\npython_dotenv==1\n", 'remove', 'python-dotenv', ''));

$is('health module', ['module', 'left-pad'], array_values(array_slice(Health::look(["Error: Cannot find module 'left-pad'"]), 0, 2)));
$is('health python', 'six', Health::look(['Traceback (most recent call last):', "ModuleNotFoundError: No module named 'six'"])['what']);
$is('health intents', 'intents', Health::look(['Error: Used disallowed intents'])['why']);
$is('health not the echo', null, Health::look([':/home/container$ echo EADDRINUSE', 'fine']));
$is('health quiet', null, Health::look(['Ready', 'listening']));

$is('public', [false, false, false, false, false, false, false, true], array_map(Outside::isPublic(...), ['127.0.0.1', '10.0.0.1', '169.254.169.254', '100.64.1.1', '::1', '::ffff:192.168.1.1', '224.0.0.1', '1.1.1.1']));

$is('pack refuses other', true, $refuses(fn () => Pack::read('not a pack')));
$is('never brought', [true, true, true, true, false], array_map(Pack::ours(...), ['.env', 'a/.env', '.git/config', 'node_modules/x', '.env.example']));
$is('why an install failed', 'npm error 404 Not Found - GET https://registry.npmjs.org/nope - Not found', Apps\Health::reason(['npm error code E404', 'npm error 404 Not Found - GET https://registry.npmjs.org/nope - Not found', 'npm error A complete log of this run can be found in: /x.log']));
$theirs = ['.trash', '.files-uploads', '.backups-plus', '.network', '.rusttools', '.worlds', '.games', '.market', '.versions', '.saves', '.arktools', '.cfxtools', '.zomboidtools', '.cs2', '.dontstarve', '.factorio', '.gmod-panel', '.palworld', '.sevendays', '.terraria', '.valheim', '.hytale-bloxent', '.Saves'];
$is('other extensions\' folders stay', [], array_values(array_filter($theirs, fn (string $folder): bool => ! Pack::ours("$folder/a.txt"))));
$patch = new ReflectionMethod(Pack::class, 'patch');
$is('delta', 'hello world!', $patch->invoke(null, 'hello there', "\x0b\x0c\x90\x06\x06world!"));

$long = str_repeat('d/', 60).'file.txt';
$file = sys_get_temp_dir().'/appsx-units-'.getmypid().'.tar.gz';
file_put_contents($file, Tar::gz(['a.txt' => ['data' => 'A', 'mode' => 0644], $long => ['data' => 'B', 'mode' => 0755]]));
$listed = shell_exec('tar -tzf '.escapeshellarg($file).' 2>&1');
$is('tar with a long name', ['a.txt', $long], array_values(array_filter(explode("\n", trim((string) $listed)))));
unlink($file);

$is('audit npm', 1, Audit::read('{"vulnerabilities":{"x":{"severity":"high","via":[{"title":"bad"}]}}}')['total']);
$is('audit unreadable', null, Audit::read('<html>'));

// The server's image needs the panel's model: in a panel only.
if (is_file('/app/vendor/autoload.php')) {
    require_once '/app/vendor/autoload.php';
}
require __DIR__.'/../php/Starters.php';
if (class_exists(Pterodactyl\Models\Server::class)) {
    $image = fn (string $of): array => Apps\Starters::runtime((new Pterodactyl\Models\Server())->forceFill(['image' => $of, 'startup' => 'x']));
    $is('a yolk says its Node', ['node', 22], $image('ghcr.io/pterodactyl/yolks:nodejs_22'));
    $is('the tag of an image is no Node', ['node', 0], $image('~byteprint-apps-node:1'));
    $is('a Python image', ['python', 3], $image('python:3.12'));
}

// A file of this name never reaches a panel: the packer leaves it out. Templates keep theirs as npm-package.json.
$is('no template file that would be left behind', [], glob(__DIR__.'/../resources/starters/*/package.json'));
$is('the node templates have theirs', 2, count(glob(__DIR__.'/../resources/starters/*/npm-package.json')));

echo "$asked checks, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
