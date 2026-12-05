<?php

declare(strict_types=1);

namespace ErnestDefoe\Almanac\Integration;

use ErnestDefoe\Almanac\Event\Posted;
use Flarum\Discussion\Discussion;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * flarum/lock, wired in only while it is enabled: lock the new discussion and/or the last one.
 * Quietly, on the column: no "locked the discussion" event post.
 */
class Lock
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function handle(Posted $event): void
    {
        $schedule = $event->schedule;
        if (! $schedule->locked && ! $schedule->lock_previous) {
            return;
        }

        if (! $event->moderator->can('lock', $event->discussion)) {
            $event->notes[] = $this->translator->trans('ernestdefoe-almanac.api.cannot_lock', ['name' => $event->moderator->display_name]);

            return;
        }

        if ($schedule->locked) {
            $event->discussion->setAttribute('is_locked', true);
            $event->discussion->save();
        }

        if ($schedule->lock_previous && $event->previousId !== null) {
            Discussion::query()->whereKey($event->previousId)->update(['is_locked' => true]);
        }
    }
}
