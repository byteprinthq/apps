<?php

// The address of the webhook, asked for while automatic updates are off: the answer says what is missing, not that no
// repository is connected. Inside a test panel with the extension installed: php hook-off.php (rolled back).
declare(strict_types=1);

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});
config(['cache.limiter' => 'array']);
Illuminate\Support\Facades\DB::beginTransaction();
$admin = Pterodactyl\Models\User::query()->where('root_admin', true)->firstOrFail();
$admin->forceFill(['language' => 'en'])->save();
$say = function ($server) use ($app, $kernel, $admin): string {
    $app->forgetScopedInstances();
    $request = Illuminate\Http\Request::create("/api/client/servers/$server->uuid/extensions/apps/code/hook", 'POST', server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: '{}');
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($admin->fresh());
    $answer = $kernel->handle($request);
    $said = json_decode((string) $answer->getContent(), true);

    return $answer->getStatusCode().' '.($said['errors'][0]['detail'] ?? $said['message'] ?? '');
};
// The owner of a panel may offer Apps for some eggs only: a server where it is offered.
$server = Pterodactyl\Models\Server::query()->whereNull('status')->get()->first(fn ($one) => ! str_contains($say($one), 'not available')) ?? exit("no server with Apps on this panel\n");
$wrong = 0;
$web = Apps\App::of($server);
foreach (['no repository' => ['', 'repository'], 'connected, updates off' => ['https://example.com/a.git', 'webhook']] as $what => [$address, $word]) {
    $web->forceFill(['address' => $address ?: null, 'auto' => 'off'])->save();
    $said = $say($server);
    $right = str_contains(strtolower($said), $word);
    $wrong += $right ? 0 : 1;
    echo $right ? 'right' : 'WRONG', " $what: $said\n";
}
Illuminate\Support\Facades\DB::rollBack();
echo "2 asked, $wrong wrong\n";
exit($wrong === 0 ? 0 : 1);
