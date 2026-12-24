<?php

declare(strict_types=1);

namespace Apps;

use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;

/** The server on its node, through Wings. No question is asked about a folder or file that is not there: the node would log an error. */
final class Machine
{
    public const int MOST_READ = 5 * 1024 * 1024;

    private const int MOST_ENTRIES = 50_000;

    private const int MOST_ANSWER = 24 * 1024 * 1024;

    private const int MOST_KEPT = 30_000;

    /** @var array<string, array<string, array{file: bool, size: int, time: int}>> */
    private array $listed = [];

    public function __construct(public readonly Server $server) {}

    /** @return array<string, array{file: bool, size: int}> name => what it is; empty when there is no such folder */
    public function list(string $folder = ''): array
    {
        if (isset($this->listed[$folder])) {
            return $this->listed[$folder];
        }
        if ($folder !== '') {
            $at = strrpos($folder, '/');
            $parent = $this->list($at === false ? '' : substr($folder, 0, $at));
            if (($parent[$at === false ? $folder : substr($folder, $at + 1)]['file'] ?? true) === true) {
                return $this->listed[$folder] = [];
            }
        }
        // Several large folders are never kept at once.
        if (array_sum(array_map(count(...), $this->listed)) > self::MOST_KEPT) {
            $this->listed = [];
        }

        return $this->listed[$folder] = $this->ask($folder);
    }

    /**
     * Not FilesClient::getDirectory(): it checks every entry with the validator, and with 20,000 files that ends the panel's
     * memory, in the queue together with the worker of the whole panel.
     *
     * @return array<string, array{file: bool, size: int, time: int}>
     */
    private function ask(string $folder): array
    {
        $body = DaemonConnection::forNode($this->server->node)
            ->request('GET', "/api/servers/{$this->server->uuid}/files/list-directory", ['query' => ['directory' => '/'.$folder]])
            ->body();
        if (strlen($body) > self::MOST_ANSWER) {
            throw new Refused('folder_too_many');
        }
        $entries = json_decode($body, true, 16);
        unset($body);
        if (! is_array($entries)) {
            throw new Refused('node');
        }
        if (count($entries) > self::MOST_ENTRIES) {
            throw new Refused('folder_too_many');
        }
        $found = [];
        foreach ($entries as $at => $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                $found[$entry['name']] = ['file' => (bool) ($entry['file'] ?? true), 'size' => (int) ($entry['size'] ?? 0), 'time' => (int) strtotime((string) ($entry['modified'] ?? ''))];
            }
            unset($entries[$at]);
        }

        return $found;
    }

    /** @return array{file: bool, size: int, time: int}|null */
    public function at(string $path): ?array
    {
        $at = strrpos($path, '/');

        return $this->list($at === false ? '' : substr($path, 0, $at))[$at === false ? $path : substr($path, $at + 1)] ?? null;
    }

    /** null when there is no such file or it is larger than $most */
    public function read(string $path, int $most = self::MOST_READ): ?string
    {
        $found = $this->at($path);
        if ($found === null || ! $found['file'] || $found['size'] > $most) {
            return null;
        }

        return Daemon::server($this->server)->files()->getContent('/'.$path);
    }

    public function write(string $path, string $content): void
    {
        Daemon::server($this->server)->files()->putContent('/'.$path, $content);
        $this->listed = [];
    }

    /** @param list<string> $paths */
    public function delete(array $paths): void
    {
        foreach (array_chunk($paths, 500) as $some) {
            Daemon::server($this->server)->files()->deleteFiles('/', $some);
        }
        $this->listed = [];
    }

    /** All files in one piece: an archive is written and unpacked on the node. @param array<string, array{data: string, mode: int}> $files */
    public function unpack(array $files): void
    {
        if ($files === []) {
            return;
        }
        $name = '.appsx-'.bin2hex(random_bytes(8)).'.tar.gz';
        $this->write($name, Tar::gz($files));
        try {
            Daemon::server($this->server)->files()->decompressFile('/', $name);
        } finally {
            $this->delete([$name]);
        }
    }

    /** offline, starting, running, stopping; null when the node does not answer */
    public function state(): ?string
    {
        return $this->details()['state'] ?? null;
    }

    /** @return array{state: string, uptime: int}|null */
    public function details(): ?array
    {
        try {
            $details = Daemon::server($this->server)->details();
        } catch (DaemonConnectionException) {
            return null;
        }

        return ['state' => (string) ($details['state'] ?? 'offline'), 'uptime' => (int) ($details['utilization']['uptime'] ?? 0)];
    }

    /** @return list<string> the last lines of the console, without colours */
    public function logs(): array
    {
        try {
            $lines = Daemon::server($this->server)->logs(100);
        } catch (DaemonConnectionException) {
            return [];
        }

        return array_map(fn (string $line): string => mb_scrub((string) preg_replace('/\x1b\[[0-9;?]*[A-Za-z]|[\x00-\x08\x0b-\x1f\x7f]/', '', $line)), $lines);
    }

    public function power(string $signal): void
    {
        Daemon::server($this->server)->power($signal);
    }
}
