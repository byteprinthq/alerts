<?php

declare(strict_types=1);

namespace Alerts;

/** What Alerts does every minute, as one job of the schedule. */
final class Minute
{
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => Send::waits() || Panel::waits() || Beat::waits() || Look::waits(), false, false);
    }

    public static function run(): void
    {
        // What is due goes first. An error in one does not reach the others.
        rescue(function (): void {
            if (Send::waits()) {
                Send::wake();
            }
        });
        rescue(function (): void {
            if (Panel::waits()) {
                Panel::read();
            }
        });
        rescue(function (): void {
            if (Beat::waits() || Look::waits()) {
                Round::dispatch('ask');
            }
        });
    }
}
