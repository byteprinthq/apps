<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

/** What we know of one server. The token and the webhook secret are stored encrypted and never sent to a browser. */
final class App extends Model
{
    protected $table = 'appsx_apps';

    protected $guarded = [];

    public $timestamps = false;

    protected $hidden = ['token', 'secret'];

    protected $casts = ['manifest' => 'array', 'history' => 'array', 'watch' => 'array', 'paused' => 'boolean', 'every' => 'integer', 'checked' => 'integer'];

    public static function of(Server $server): self
    {
        $app = self::query()->firstOrCreate(['server_id' => $server->id]);

        return $app->wasRecentlyCreated ? $app->refresh() : $app;
    }

    public function git(): Git
    {
        if (! $this->address) {
            throw new Refused('no_repository');
        }

        return new Git($this->address, (string) $this->username, $this->token ? Crypt::decryptString($this->token) : '');
    }

    /** The commit a branch stands on now. */
    public function head(?Git $git = null): string
    {
        $found = ($git ?? $this->git())->branches();
        $branch = $this->branch !== '' ? $this->branch : ($found['HEAD'] ?? 'main');

        return $found[$branch] ?? throw new Refused('git_branch', 422, ['branch' => $branch]);
    }

    public function newHook(): void
    {
        $this->forceFill(['hook' => Str::random(40), 'secret' => Crypt::encryptString(Str::random(48))])->save();
    }

    public function secretText(): string
    {
        return $this->secret ? Crypt::decryptString($this->secret) : '';
    }
}
