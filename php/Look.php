<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** The look of every minute after the apps. It asks nodes and repositories, so it is done in the queue, one at a time. */
final class Look implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;

    public int $tries = 1;

    /** The worker of the panel stops everything after 60 seconds. */
    public int $timeout = 55;

    public int $uniqueFor = 120;

    public string $queue = 'standard';

    public function handle(): void
    {
        Tick::run(microtime(true) + 30);
    }
}
