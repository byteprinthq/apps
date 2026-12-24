<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

/** One piece of work on a server: a deploy or a change of packages, in steps a person can watch. */
final class Task extends Model
{
    protected $table = 'appsx_jobs';

    protected $guarded = [];

    public const null UPDATED_AT = null;

    protected $casts = ['data' => 'array', 'touched' => 'integer'];

    /** @param list<string> $steps @param array<string, mixed> $data */
    public static function begin(Server $server, ?int $user, string $kind, array $steps, array $data): self
    {
        // One thing at a time on a server, also when two people press at once.
        return Cache::lock("appsx:begin:{$server->id}", 10)->block(5, function () use ($server, $user, $kind, $steps, $data): self {
            if (self::query()->where('server_id', $server->id)->where('state', 'running')->exists()) {
                throw new Refused('busy', 409);
            }
            $task = self::query()->create([
                'uuid' => (string) Str::uuid(), 'server_id' => $server->id, 'user_id' => $user, 'kind' => $kind, 'state' => 'running', 'touched' => time(),
                'data' => $data + ['steps' => array_map(fn (string $key): array => ['key' => $key, 'state' => 'waiting'], $steps), 'at' => 0],
            ]);
            self::query()->where('server_id', $server->id)->where('state', '!=', 'running')->where('id', '<', $task->id - 0)->where('created_at', '<', now()->subDays(30))->delete();
            Step::dispatch($task->id);

            return $task;
        });
    }

    public function put(string $key, mixed $value): void
    {
        $data = $this->data;
        $data[$key] = $value;
        $this->data = $data;
    }

    /** @return array<string, mixed> what the browser may know */
    public function shown(bool $console): array
    {
        $data = $this->data;

        return [
            'id' => $this->uuid, 'kind' => $this->kind, 'state' => $this->state, 'steps' => $data['steps'], 'result' => $data['result'] ?? null,
            'output' => $console ? ($data['output'] ?? []) : [], 'problem' => $data['problem'] ?? null, 'label' => $data['label'] ?? '',
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
