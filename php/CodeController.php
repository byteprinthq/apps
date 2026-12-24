<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;

final class CodeController
{
    public function save(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'code');
        $data = $request->validate([
            'address' => ['required', 'string', 'max:500'],
            'branch' => ['nullable', 'string', 'max:200', 'regex:~^[^\s\x00-\x1f\\\\^:?*\[]+$~'],
            'folder' => ['nullable', 'string', 'max:200', 'regex:~^[A-Za-z0-9._/ -]+$~', 'not_regex:~(^|/)\.\.?(/|$)~'],
            'username' => ['nullable', 'string', 'max:100', 'regex:~^[A-Za-z0-9._@+-]+$~'],
            'token' => ['nullable', 'string', 'max:400', 'regex:~^[\x21-\x7e]+$~'],
        ]);
        $address = rtrim(trim($data['address']), '/');
        $app = App::of($server);
        // A token belongs to one address. Somebody who may change the address must not be able to send the stored token elsewhere.
        $moved = $address !== $app->address;
        $token = ($data['token'] ?? '') !== '' ? $data['token'] : (! $moved && $app->token ? Crypt::decryptString($app->token) : '');
        if ($token !== '' && ! Allowed::limit($server, 'private', true)) {
            throw new Refused('plan_private', 403);
        }
        $git = new Git($address, (string) ($data['username'] ?? ''), $token);
        $branches = $git->branches();
        $branch = ($data['branch'] ?? '') !== '' ? $data['branch'] : ($branches['HEAD'] ?? 'main');
        if (! isset($branches[$branch])) {
            throw new Refused('git_branch', 422, ['branch' => $branch]);
        }
        $app->forceFill([
            'address' => $address, 'branch' => $branch, 'folder' => trim((string) ($data['folder'] ?? ''), '/'), 'username' => (string) ($data['username'] ?? ''),
            'token' => $token === '' ? null : Crypt::encryptString($token),
        ] + ($moved ? ['commit' => '', 'auto' => 'off', 'hook' => null, 'secret' => null, 'paused' => false] : []))->save();
        unset($branches['HEAD']);
        Activity::event('server:apps.code')->subject($server)->property(['address' => self::label($address), 'branch' => $branch])->log();

        return new JsonResponse(['branches' => array_slice(array_keys($branches), 0, 100), 'branch' => $branch]);
    }

    public function forget(Request $request, Server $server): Response
    {
        Rights::need($request->user(), $server, 'code');
        App::of($server)->forceFill(['address' => null, 'branch' => '', 'folder' => '', 'username' => '', 'token' => null, 'auto' => 'off', 'hook' => null, 'secret' => null, 'paused' => false, 'commit' => '', 'manifest' => null, 'history' => null])->save();
        Activity::event('server:apps.forget')->subject($server)->log();

        return response()->noContent();
    }

    /** What would happen: nothing is written. */
    public function look(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'code');
        $data = $request->validate(['commit' => ['nullable', 'string', 'regex:/^[0-9a-f]{40}$/']]);
        $app = App::of($server);
        $commit = $data['commit'] ?? $app->head();
        $plan = Deploy::compare($app, new Machine($server), $commit);
        // What stays as it is here is named apart, not among what changes.
        foreach (['changed', 'removed'] as $list) {
            $plan[$list] = array_values(array_diff($plan[$list], array_map(strval(...), array_keys($plan['kept']))));
        }
        $cut = fn (array $list): array => array_slice($list, 0, 300);
        $kept = [];
        foreach ($cut(array_keys($plan['kept'])) as $path) {
            $kept[] = ['path' => (string) $path, 'why' => $plan['kept'][$path]];
        }

        return new JsonResponse([
            'commit' => $commit, 'message' => $plan['message'], 'author' => $plan['author'],
            'added' => $cut($plan['added']), 'changed' => $cut($plan['changed']), 'removed' => $cut($plan['removed']), 'kept' => $kept,
            'left' => array_slice($plan['left'], 0, 50),
            'counts' => ['added' => count($plan['added']), 'changed' => count($plan['changed']), 'removed' => count($plan['removed'])],
        ]);
    }

    public function get(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'code');
        $data = $request->validate([
            'commit' => ['required', 'string', 'regex:/^[0-9a-f]{40}$/'], 'restart' => ['required', 'boolean'],
            'theirs' => ['array', 'max:300'], 'theirs.*' => ['string', 'max:250'],
        ]);
        $app = App::of($server);
        $user = $request->user();
        if ($data['restart'] && (! $user->can('control.start', $server) || ! $user->can('control.stop', $server))) {
            throw new Refused('right', 403);
        }
        // Going back to an earlier version pauses the automatic one, or it would be undone at once.
        $back = in_array($data['commit'], array_column((array) $app->history, 'commit'), true) && $data['commit'] !== $app->commit;
        $steps = $user->can('control.start', $server) && $user->can('control.stop', $server) ? ['files', 'install', 'start'] : ['files'];
        $task = Task::begin($server, $user->id, 'deploy', $steps, ['commit' => $data['commit'], 'theirs' => $data['theirs'] ?? [], 'restart' => (bool) $data['restart']]);
        if ($app->auto !== 'off') {
            $app->forceFill(['paused' => $back])->save();
        }

        return new JsonResponse(['job' => $task->shown(false)], 202);
    }

    public function auto(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'code');
        $data = $request->validate(['auto' => ['required', 'in:off,hook,time'], 'every' => ['integer', 'between:5,10080']]);
        $app = App::of($server);
        if ($data['auto'] !== 'off') {
            if (! $app->address) {
                throw new Refused('no_repository');
            }
            if ((int) Allowed::limit($server, 'autodeploys', 48) === 0) {
                throw new Refused('plan_auto', 403);
            }
        }
        $app->forceFill(['auto' => $data['auto'], 'every' => max((int) Rules::get('every'), (int) ($data['every'] ?? $app->every)), 'paused' => false, 'auto_user' => $request->user()->id, 'checked' => time()])->save();
        if ($data['auto'] === 'hook' && $app->hook === null) {
            $app->newHook();
        }
        Activity::event('server:apps.auto')->subject($server)->property(['how' => $data['auto']])->log();

        return new JsonResponse(['ok' => true]);
    }

    /** The address and the secret to type in at GitHub, GitLab or Gitea; `new` makes the old ones worthless. */
    public function hook(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'code');
        $app = App::of($server);
        if ($app->auto !== 'hook') {
            throw new Refused($app->address ? 'no_hook' : 'no_repository');
        }
        if ($request->boolean('new') || $app->hook === null) {
            $app->newHook();
            Activity::event('server:apps.hook')->subject($server)->log();
        }

        return new JsonResponse(['url' => rtrim((string) config('app.url'), '/')."/extensions/apps/hook/{$app->hook}", 'secret' => $app->secretText()]);
    }

    /** Host and path, for people and logs. */
    private static function label(string $address): string
    {
        $parts = parse_url($address) ?: [];

        return mb_substr(($parts['host'] ?? '').($parts['path'] ?? ''), 0, 200);
    }
}
