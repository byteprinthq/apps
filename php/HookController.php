<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;

/**
 * A push was made. What is deployed is always the head of the branch, read anew from the repository: nothing in this call is
 * taken as the code to run, so an old call sent again can never bring back an old version.
 */
final class HookController
{
    public function __invoke(Request $request, string $hook): JsonResponse
    {
        $app = App::query()->where('hook', $hook)->first();
        $body = $request->getContent();
        if (strlen($body) > 5 * 1024 * 1024 || $app === null || ! self::signed($request, $body, $app->secretText())) {
            // One answer for an unknown address and a wrong signature.
            return new JsonResponse(['ok' => false], 404);
        }
        if ($app->auto !== 'hook' || $app->paused) {
            return new JsonResponse(['ok' => true, 'did' => 'off']);
        }
        if (! Cache::add('appsx:hook:'.hash('sha256', $hook.$body), 1, 86400)) {
            return new JsonResponse(['ok' => true, 'did' => 'seen']);
        }
        $data = json_decode($request->isJson() ? $body : (string) $request->input('payload'), true);
        if (($data['ref'] ?? null) !== "refs/heads/{$app->branch}") {
            return new JsonResponse(['ok' => true, 'did' => 'other']);
        }
        $server = Server::query()->find($app->server_id);
        if ($server === null) {
            return new JsonResponse(['ok' => false], 404);
        }
        $did = Tick::deploy($app, $server);
        if ($did === 'busy') {
            // Let the sender try again.
            Cache::forget('appsx:hook:'.hash('sha256', $hook.$body));
        }

        return new JsonResponse(['ok' => $did === 'started', 'did' => $did], ['started' => 202, 'busy' => 409, 'limit' => 429, 'right' => 403][$did]);
    }

    private static function signed(Request $request, string $body, string $secret): bool
    {
        if ($secret === '') {
            return false;
        }
        $mac = hash_hmac('sha256', $body, $secret);
        if ($sent = $request->header('X-Hub-Signature-256')) {
            return hash_equals("sha256=$mac", $sent);
        }
        if ($sent = $request->header('X-Gitea-Signature')) {
            return hash_equals($mac, $sent);
        }
        // GitLab sends the secret itself.
        $sent = $request->header('X-Gitlab-Token');

        return is_string($sent) && hash_equals($secret, $sent);
    }
}
