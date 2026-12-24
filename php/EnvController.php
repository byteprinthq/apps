<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;

/** The .env file. Secret values do not go to the browser unless one of them is asked for by somebody who may see it. */
final class EnvController
{
    private const int MOST = 64 * 1024;

    public function show(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'settings');
        $machine = new Machine($server);
        $values = Env::parse($this->read($machine));
        $example = Env::parse((string) $machine->read('.env.example', self::MOST));
        $rows = [];
        foreach ($values + array_fill_keys(array_keys($example), null) as $name => $value) {
            $name = (string) $name;
            $secret = Env::secret($name, (string) $value);
            $rows[] = [
                'name' => $name, 'secret' => $secret, 'there' => $value !== null, 'set' => (string) $value !== '',
                'value' => $secret ? null : (string) $value, 'expected' => array_key_exists($name, $example),
                // What an example file suggests is shown, unless it looks like somebody's real secret.
                'example' => Env::secret($name, (string) ($example[$name] ?? '')) ? '' : (string) ($example[$name] ?? ''),
            ];
        }

        return new JsonResponse(['rows' => $rows, 'example' => $example !== []]);
    }

    public function reveal(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'secrets');
        $name = $request->validate(['name' => ['required', 'string', 'max:100']])['name'];
        $values = Env::parse($this->read(new Machine($server)));
        Activity::event('server:apps.reveal')->subject($server)->property(['name' => $name])->log();

        return new JsonResponse(['value' => $values[$name] ?? '']);
    }

    public function save(Request $request, Server $server): JsonResponse
    {
        Rights::need($request->user(), $server, 'settings');
        $data = $request->validate([
            'set' => ['array', 'max:200'], 'set.*' => ['nullable', 'string', 'max:4000', 'not_regex:/[\r\n\x00]/'],
            'remove' => ['array', 'max:200'], 'remove.*' => ['string', 'max:100'],
        ]);
        $set = [];
        foreach ($data['set'] ?? [] as $name => $value) {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_.]{0,99}$/', (string) $name)) {
                throw new Refused('env_name');
            }
            $set[(string) $name] = (string) $value;
        }
        $remove = array_values($data['remove'] ?? []);
        if ($set === [] && $remove === []) {
            return new JsonResponse(['ok' => true]);
        }
        $machine = new Machine($server);
        $machine->write('.env', Env::change($this->read($machine), $set, $remove));
        // Names only: a value never reaches the activity log.
        Activity::event('server:apps.env')->subject($server)->property(['names' => mb_substr(implode(', ', array_merge(array_keys($set), $remove)), 0, 200)])->log();

        return new JsonResponse(['ok' => true]);
    }

    private function read(Machine $machine): string
    {
        $found = $machine->at('.env');
        if ($found !== null && (! $found['file'] || $found['size'] > self::MOST)) {
            throw new Refused('env_large');
        }

        return (string) $machine->read('.env', self::MOST);
    }
}
