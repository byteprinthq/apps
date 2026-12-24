<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** Carries a task one short piece further, and asks to be called again until it has ended. */
final class Step implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 58;

    public int $tries = 1;

    public function __construct(public readonly int $task) {}

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        $lock = Cache::lock("appsx:step:{$this->task}", 70);
        if (! $lock->get()) {
            return;
        }
        try {
            $wait = Work::step($this->task);
        } finally {
            $lock->release();
        }
        if ($wait !== null) {
            self::dispatch($this->task)->delay(now()->addSeconds($wait));
        }
    }
}
