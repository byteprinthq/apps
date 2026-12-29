<?php

declare(strict_types=1);

namespace Apps;

/** Reads the pack git sends, and the files of a commit out of it. */
final class Pack
{
    public const int MOST_FILES = 8000;

    public const int MOST_BYTES = 60 * 1024 * 1024;

    private const array TYPES = [1 => 'commit', 2 => 'tree', 3 => 'blob', 4 => 'tag'];

    /** @return array<string, array{type: int, data: string}> by object id (hex) */
    public static function read(string $pack): array
    {
        if (strncmp($pack, 'PACK', 4) !== 0) {
            throw new Refused('git_not');
        }
        $count = unpack('N', substr($pack, 8, 4))[1];
        $at = 12;
        $total = 0;
        $byOffset = [];
        $objects = [];
        for ($i = 0; $i < $count; $i++) {
            $start = $at;
            $byte = ord($pack[$at++]);
            $type = ($byte >> 4) & 7;
            while ($byte & 0x80) {
                $byte = ord($pack[$at++]);
            }
            $base = null;
            if ($type === 6) {
                $byte = ord($pack[$at++]);
                $back = $byte & 0x7F;
                while ($byte & 0x80) {
                    $byte = ord($pack[$at++]);
                    $back = (($back + 1) << 7) | ($byte & 0x7F);
                }
                $base = $byOffset[$start - $back] ?? throw new Refused('git_not');
            } elseif ($type === 7) {
                $base = bin2hex(substr($pack, $at, 20));
                $at += 20;
            }
            $data = self::inflate($pack, $at);
            if ($base !== null) {
                $from = $objects[$base] ?? throw new Refused('git_not');
                $type = $from['type'];
                $data = self::patch($from['data'], $data);
            }
            $total += strlen($data);
            if ($total > 2 * self::MOST_BYTES) {
                throw new Refused('too_large', 422, ['size' => 60]);
            }
            $id = sha1((self::TYPES[$type] ?? throw new Refused('git_not')).' '.strlen($data)."\0".$data);
            $objects[$id] = ['type' => $type, 'data' => $data];
            $byOffset[$start] = $id;
        }

        return $objects;
    }

    private static function inflate(string $pack, int &$at): string
    {
        $context = inflate_init(ZLIB_ENCODING_DEFLATE);
        $out = '';
        $from = $at;
        $end = strlen($pack);
        while (inflate_get_status($context) !== ZLIB_STREAM_END) {
            if ($from >= $end) {
                throw new Refused('git_not');
            }
            $piece = @inflate_add($context, substr($pack, $from, 4096), ZLIB_SYNC_FLUSH);
            if ($piece === false) {
                throw new Refused('git_not');
            }
            $out .= $piece;
            $from += 4096;
            if (strlen($out) > self::MOST_BYTES) {
                throw new Refused('too_large', 422, ['size' => 60]);
            }
        }
        $at += inflate_get_read_len($context);

        return $out;
    }

    private static function patch(string $base, string $delta): string
    {
        $at = 0;
        $size = function () use ($delta, &$at): int {
            $value = 0;
            $shift = 0;
            do {
                $byte = ord($delta[$at++]);
                $value |= ($byte & 0x7F) << $shift;
                $shift += 7;
            } while ($byte & 0x80);

            return $value;
        };
        $size();
        $result = $size();
        if ($result > self::MOST_BYTES) {
            throw new Refused('too_large', 422, ['size' => 60]);
        }
        $out = '';
        $end = strlen($delta);
        while ($at < $end) {
            $command = ord($delta[$at++]);
            if ($command & 0x80) {
                $offset = 0;
                $length = 0;
                for ($i = 0; $i < 4; $i++) {
                    if ($command & (1 << $i)) {
                        $offset |= ord($delta[$at++]) << (8 * $i);
                    }
                }
                for ($i = 0; $i < 3; $i++) {
                    if ($command & (0x10 << $i)) {
                        $length |= ord($delta[$at++]) << (8 * $i);
                    }
                }
                $out .= substr($base, $offset, $length ?: 0x10000);
            } else {
                $out .= substr($delta, $at, $command);
                $at += $command;
            }
            if (strlen($out) > $result) {
                throw new Refused('git_not');
            }
        }

        return $out;
    }

    /**
     * The files of one commit, below one folder.
     *
     * @param  array<string, array{type: int, data: string}>  $objects
     * @return array{message: string, author: string, time: int, files: array<string, array{sha: string, mode: int}>, left: list<string>}
     */
    public static function commit(array $objects, string $commit, string $folder = ''): array
    {
        $data = $objects[$commit]['data'] ?? throw new Refused('git_no_commit');
        if (! preg_match('/^tree ([0-9a-f]{40})/', $data, $tree)) {
            throw new Refused('git_not');
        }
        $tree = $tree[1];
        foreach (array_filter(explode('/', $folder)) as $part) {
            $entry = self::entries($objects, $tree)[$part] ?? null;
            if ($entry === null || $entry['mode'] !== '40000') {
                throw new Refused('git_folder');
            }
            $tree = $entry['sha'];
        }
        $files = [];
        $left = [];
        $bytes = 0;
        self::walk($objects, $tree, '', $files, $left, $bytes, 0);
        preg_match('/^author (.*) <[^>]*> (\d+)/m', $data, $author);
        $message = trim((string) strstr($data, "\n\n"));

        return [
            'message' => mb_substr(mb_scrub((string) strtok($message, "\n")), 0, 160),
            'author' => mb_substr(mb_scrub($author[1] ?? ''), 0, 60),
            'time' => (int) ($author[2] ?? 0),
            'files' => $files,
            'left' => $left,
        ];
    }

    /** What the panel's extensions keep in a server (the list of importer/php/Closed.php), our own copies and installed packages. */
    private const array CLOSED = ['node_modules', '.local', '.appsx', '.trash', '.files-uploads', '.backups-plus', '.network', '.rusttools', '.worlds', '.games', '.market', '.versions', '.saves', '.arktools', '.cfxtools', '.zomboidtools', '.terraria', '.palworld', '.factorio', '.cs2', '.dontstarve', '.gmod-panel', '.sevendays', '.valheim', '.hytale-bloxent', '.templates'];

    /** Names that never come from a repository: the person's secrets, installed packages, and folders of the panel's extensions. */
    public static function ours(string $path): bool
    {
        $parts = explode('/', $path);

        return in_array('.git', $parts, true) || end($parts) === '.env' || in_array(strtolower($parts[0]), self::CLOSED, true);
    }

    private static function walk(array $objects, string $tree, string $under, array &$files, array &$left, int &$bytes, int $depth): void
    {
        if ($depth > 30) {
            throw new Refused('too_many');
        }
        foreach (self::entries($objects, $tree) as $name => $entry) {
            $name = (string) $name;
            $path = $under.$name;
            if ($name === '.' || $name === '..' || str_contains($name, '\\') || preg_match('/[\x00-\x1f\x7f]/', $name) || ! mb_check_encoding($name, 'UTF-8') || strlen($name) > 200 || strlen($path) > 250) {
                $left[] = mb_scrub($path);
            } elseif (self::ours($path)) {
                $left[] = $path;
            } elseif ($entry['mode'] === '40000') {
                self::walk($objects, $entry['sha'], "$path/", $files, $left, $bytes, $depth + 1);
            } elseif ($entry['mode'] === '100644' || $entry['mode'] === '100755') {
                $bytes += strlen($objects[$entry['sha']]['data'] ?? throw new Refused('git_not'));
                $files[$path] = ['sha' => $entry['sha'], 'mode' => $entry['mode'] === '100755' ? 0755 : 0644];
                if (count($files) > self::MOST_FILES) {
                    throw new Refused('too_many');
                }
                if ($bytes > self::MOST_BYTES) {
                    throw new Refused('too_large', 422, ['size' => 60]);
                }
            } else {
                // Links and submodules are not brought.
                $left[] = $path;
            }
        }
    }

    /** @return array<array-key, array{mode: string, sha: string}> */
    private static function entries(array $objects, string $tree): array
    {
        $data = $objects[$tree]['data'] ?? throw new Refused('git_not');
        $found = [];
        for ($at = 0, $end = strlen($data); $at < $end;) {
            $space = strpos($data, ' ', $at);
            $zero = strpos($data, "\0", $space);
            $found[substr($data, $space + 1, $zero - $space - 1)] = ['mode' => substr($data, $at, $space - $at), 'sha' => bin2hex(substr($data, $zero + 1, 20))];
            $at = $zero + 21;
        }

        return $found;
    }

    public static function blobId(string $content): string
    {
        return sha1('blob '.strlen($content)."\0".$content);
    }
}
