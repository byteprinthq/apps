<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Git over https (protocol version 2), in PHP: no git program, no shell, and a token that is only ever a request header,
 * so it is in no process list and in no file on any server.
 */
final class Git
{
    public const int MOST_PACK = 40 * 1024 * 1024;

    public function __construct(private readonly string $address, private readonly string $user = '', private readonly string $token = '') {}

    /** @return array<string, string> branch name => commit, and "HEAD" => the name of the default branch */
    public function branches(): array
    {
        $body = self::line("command=ls-refs\n").self::line("agent=byteprint-apps\n").'0001'
            .self::line("symrefs\n").self::line("ref-prefix HEAD\n").self::line("ref-prefix refs/heads/\n").'0000';
        $found = [];
        foreach (self::lines($this->ask($body)) as $line) {
            [$commit, $name] = explode(' ', rtrim($line, "\n"), 3) + [1 => ''];
            if (! preg_match('/^[0-9a-f]{40}$/', $commit)) {
                continue;
            }
            if ($name === 'HEAD' && preg_match('~symref-target:refs/heads/(\S+)~', $line, $target)) {
                $found['HEAD'] = $target[1];
            } elseif (str_starts_with($name, 'refs/heads/')) {
                $found[substr($name, 11)] = $commit;
            }
        }

        return $found;
    }

    /** @return array{0: string, 1: array<string, array{type: int, data: string}>} */
    public function fetch(string $commit): array
    {
        $body = self::line("command=fetch\n").self::line("agent=byteprint-apps\n").'0001'
            .self::line("no-progress\n").self::line("ofs-delta\n").self::line("want $commit\n").self::line("deepen 1\n").self::line("done\n").'0000';
        $pack = '';
        $in = false;
        foreach (self::lines($this->ask($body, 50)) as $line) {
            if ($line === "packfile\n") {
                $in = true;
            } elseif ($in) {
                if ($line[0] === "\x01") {
                    $pack .= substr($line, 1);
                } elseif ($line[0] === "\x03") {
                    throw new Refused('git_refused');
                }
            }
        }
        if ($pack === '') {
            throw new Refused('git_no_commit');
        }

        return [$commit, Pack::read($pack)];
    }

    private function ask(string $body, int $seconds = 25): string
    {
        $url = rtrim($this->address, '/').'/git-upload-pack';
        $request = Outside::to($url, $seconds)->withHeaders([
            'Git-Protocol' => 'version=2', 'Accept' => 'application/x-git-upload-pack-result',
        ]);
        if ($this->token !== '') {
            $request->withBasicAuth($this->user !== '' ? $this->user : 'git', $this->token);
        }
        $request->withOptions(['progress' => static function ($total, $done): void {
            if ($done > self::MOST_PACK) {
                throw new Refused('too_large', 422, ['size' => 40]);
            }
        }])->withBody($body, 'application/x-git-upload-pack-request');
        // Reading changes nothing, so a connection that did not come about is tried once more.
        for ($try = 1; ; $try++) {
            try {
                $answer = $request->post($url);
                break;
            } catch (ConnectionException $trouble) {
                // Guzzle wraps what the progress callback throws.
                $inner = $trouble->getPrevious()?->getPrevious();
                if ($inner instanceof Refused || $try >= 2) {
                    throw $inner instanceof Refused ? $inner : new Refused('git_silent');
                }
                sleep(2);
            }
        }
        $this->judge($answer);

        return $answer->body();
    }

    private function judge(Response $answer): void
    {
        $status = $answer->status();
        if ($status === 200 && str_contains($answer->header('Content-Type'), 'git-upload-pack')) {
            return;
        }
        throw new Refused(match (true) {
            $status === 401, $status === 403 => $this->token === '' ? 'git_private' : 'git_token',
            $status === 404 => 'git_missing',
            $status >= 300 && $status < 400 => 'git_moved',
            default => 'git_not',
        });
    }

    private static function line(string $text): string
    {
        return sprintf('%04x', strlen($text) + 4).$text;
    }

    /** @return iterable<string> */
    private static function lines(string $data): iterable
    {
        for ($at = 0, $end = strlen($data); $at + 4 <= $end;) {
            $length = (int) hexdec(substr($data, $at, 4));
            if ($length < 4) {
                $at += 4;

                continue;
            }
            yield substr($data, $at + 4, $length - 4);
            $at += $length;
        }
    }
}
