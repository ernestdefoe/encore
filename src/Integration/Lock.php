<?php

declare(strict_types=1);

namespace ErnestDefoe\Almanac\Integration;

use ErnestDefoe\Almanac\Event\Posted;

/** flarum/lock, wired in only while it is enabled: lock the new discussion and/or the last one. */
class Lock extends Tidy
{
    protected function wanted(Posted $event): array
    {
        return [$event->schedule->locked, $event->schedule->lock_previous];
    }

    protected function ability(): string
    {
        return 'lock';
    }

    protected function column(): string
    {
        return 'is_locked';
    }

    /** @return array{0: bool, 1: bool} */
    protected function values(): array
    {
        return [true, true];
    }

    protected function refusedKey(): string
    {
        return 'ernestdefoe-almanac.api.cannot_lock';
    }
}
