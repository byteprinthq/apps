<?php

declare(strict_types=1);

namespace Apps;

/** One commit and one server side by side, and then the files brought over. */
final class Deploy
{
    private const int MOST_ASKED = 700;

    private const int MOST_KEPT_BYTES = 30 * 1024 * 1024;

    /** @return array<string, mixed> the files of the commit and what each of them means for the server */
    public static function compare(App $app, Machine $machine, string $commit): array
    {
        ini_set('memory_limit', '512M');
        [, $objects] = $app->git()->fetch($commit);
        $new = Pack::commit($objects, $commit, (string) $app->folder);
        $old = (array) $app->manifest;
        $added = $changed = $removed = $kept = $originals = [];
        $asked = 0;
        $weight = 0;
        $theirs = function (string $path) use ($machine, &$originals, &$asked, &$weight): ?string {
            if (++$asked > self::MOST_ASKED) {
                throw new Refused('too_many_changes');
            }
            $content = $machine->read($path);
            if ($content !== null && ($weight += strlen($content)) <= self::MOST_KEPT_BYTES) {
                $originals[$path] = $content;
            }

            return $content;
        };
        // When the last deploy wrote the files: what is newer than that may have been edited here.
        $deployed = 0;
        foreach ((array) $app->history as $one) {
            if (($one['commit'] ?? '') === $app->commit) {
                $deployed = (int) $one['time'];
            }
        }
        foreach ($new['files'] as $path => $file) {
            $path = (string) $path;
            $found = $machine->at($path);
            $before = $old[$path] ?? null;
            if ($found === null) {
                $added[] = $path;
            } elseif ($before !== $file['sha']) {
                if (! $found['file']) {
                    throw new Refused('folder_in_way', 422, ['path' => $path]);
                }
                $content = $theirs($path);
                $now = $content === null ? null : Pack::blobId($content);
                if ($now === $file['sha']) {
                    continue;
                }
                $changed[] = $path;
                if ($now !== $before) {
                    // Changed here since the last time, or a file that was here before any deploy. Too large to keep a copy of: it stays.
                    $kept[$path] = $content === null || ! isset($originals[$path]) ? 'large' : ($before === null ? 'here' : 'edited');
                } elseif (! isset($originals[$path])) {
                    $kept[$path] = 'large';
                }
            } elseif ($found['file'] && ($found['size'] !== strlen($objects[$file['sha']]['data']) || $found['time'] > $deployed) && $asked < self::MOST_ASKED) {
                // The repository did not change it, but somebody here did: it is listed, and stays unless ticked.
                $content = $theirs($path);
                if ($content !== null && Pack::blobId($content) !== $file['sha']) {
                    $changed[] = $path;
                    $kept[$path] = isset($originals[$path]) ? 'edited' : 'large';
                }
            }
        }
        foreach ($old as $path => $sha) {
            $path = (string) $path;
            if (isset($new['files'][$path]) || Pack::ours($path) || $machine->at($path) === null) {
                continue;
            }
            $content = $theirs($path);
            $removed[] = $path;
            if ($content === null || Pack::blobId($content) !== $sha || ! isset($originals[$path])) {
                $kept[$path] = 'edited';
            }
        }

        return $new + ['objects' => $objects, 'added' => $added, 'changed' => $changed, 'removed' => $removed, 'kept' => $kept, 'originals' => $originals];
    }

    /**
     * @param  list<string>  $theirs  files the person wants replaced although they were changed here
     * @return array{added: int, changed: int, removed: int, kept: list<string>, copy: string|null, message: string}
     */
    public static function apply(App $app, Machine $machine, string $commit, array $theirs): array
    {
        $plan = self::compare($app, $machine, $commit);
        $kept = array_filter($plan['kept'], fn (string $why, string $path): bool => $why === 'large' || ! in_array($path, $theirs, true), ARRAY_FILTER_USE_BOTH);
        $write = [];
        foreach (array_merge($plan['added'], $plan['changed']) as $path) {
            if (! isset($kept[$path])) {
                $write[$path] = ['data' => $plan['objects'][$plan['files'][$path]['sha']]['data'], 'mode' => $plan['files'][$path]['mode']];
            }
        }
        $gone = array_values(array_filter($plan['removed'], fn (string $path): bool => ! isset($kept[$path])));
        // What is replaced or removed is kept first, in one archive beside the program.
        $copy = null;
        $save = [];
        foreach (array_merge(array_intersect($plan['changed'], array_keys($write)), $gone) as $path) {
            if (isset($plan['originals'][$path])) {
                $save[$path] = ['data' => $plan['originals'][$path], 'mode' => 0644];
            }
        }
        if ($save !== []) {
            $copy = '.appsx/before-'.date('Y-m-d-His').'.tar.gz';
            $machine->write($copy, Tar::gz($save));
            $old = array_values(array_filter(array_keys($machine->list('.appsx')), fn ($name): bool => str_starts_with((string) $name, 'before-')));
            rsort($old);
            $machine->delete(array_map(fn ($name): string => ".appsx/$name", array_slice($old, 5)));
        }
        $machine->unpack($write);
        if ($gone !== []) {
            $machine->delete($gone);
        }
        // One entry for each version: going back and forth does not fill the list.
        $history = array_values(array_filter((array) $app->history, fn ($one) => $one['commit'] !== $commit));
        array_unshift($history, ['commit' => $commit, 'message' => $plan['message'], 'author' => $plan['author'], 'time' => time(), 'address' => $app->address]);
        $app->forceFill([
            'commit' => $commit,
            'manifest' => array_map(fn (array $file): string => $file['sha'], $plan['files']),
            'history' => array_slice($history, 0, 20),
        ])->save();

        return [
            'added' => count(array_intersect($plan['added'], array_keys($write))), 'changed' => count(array_intersect($plan['changed'], array_keys($write))),
            'removed' => count($gone), 'kept' => array_slice(array_map(strval(...), array_keys($kept)), 0, 100), 'copy' => $copy, 'message' => $plan['message'],
        ];
    }
}
