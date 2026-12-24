<?php

declare(strict_types=1);

namespace Apps;

/** A small tar.gz, so that all files reach the node in one piece. */
final class Tar
{
    /** @param array<string, array{data: string, mode: int}> $files */
    public static function gz(array $files): string
    {
        $out = '';
        foreach ($files as $path => $file) {
            $path = (string) $path;
            if (strlen($path) > 100) {
                // The long name extension of GNU tar, which Wings reads.
                $out .= self::entry('././@LongLink', $path."\0", 0644, 'L');
            }
            $out .= self::entry(substr($path, 0, 100), $file['data'], $file['mode'], '0');
        }

        return (string) gzencode($out.str_repeat("\0", 1024), 6);
    }

    private static function entry(string $name, string $data, int $mode, string $type): string
    {
        $header = pack('a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12', $name, sprintf('%07o', $mode), '0000000', '0000000',
            sprintf('%011o', strlen($data)), sprintf('%011o', time()), '        ', $type, '', 'ustar', '00', '', '', '', '', '', '');
        $sum = array_sum(array_map(ord(...), str_split($header)));
        $header = substr_replace($header, sprintf("%06o\0 ", $sum), 148, 8);

        return $header.$data.str_repeat("\0", (512 - strlen($data) % 512) % 512);
    }
}
