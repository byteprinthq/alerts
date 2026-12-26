<?php

declare(strict_types=1);

namespace Alerts;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * What the schedule of the panel only asks for, because it asks nodes: it runs in the queue, one of each kind at a time, so that a
 * node that is slow holds up no schedule of any server.
 */
final class Round implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Seconds after which nothing further is asked. What is left comes the next time. */
    private const int SECONDS = 25;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 120;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(): void
    {
        $until = microtime(true) + self::SECONDS;
        // One does not keep the other from being asked.
        if (Beat::waits()) {
            rescue(fn () => Beat::all($until));
        }
        if (Look::waits()) {
            rescue(fn () => Look::now($until));
        }
    }
}
