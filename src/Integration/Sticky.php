<?php

declare(strict_types=1);

namespace ErnestDefoe\Almanac\Integration;

use ErnestDefoe\Almanac\Event\Posted;
use Flarum\Discussion\Discussion;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * flarum/sticky, wired in only while it is enabled: sticky the new discussion, unsticky the last one.
 * Quietly, on the column: no "stickied the discussion" event post under a thread that just started.
 */
class Sticky
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function handle(Posted $event): void
    {
        $schedule = $event->schedule;
        if (! $schedule->sticky && ! $schedule->unsticky_previous) {
            return;
        }

        if (! $event->moderator->can('sticky', $event->discussion)) {
            $event->notes[] = $this->translator->trans('ernestdefoe-almanac.api.cannot_sticky', ['name' => $event->moderator->display_name]);

            return;
        }

        if ($schedule->sticky) {
            $event->discussion->setAttribute('is_sticky', true);
            $event->discussion->save();
        }

        if ($schedule->unsticky_previous && $event->previousId !== null) {
            Discussion::query()->whereKey($event->previousId)->update(['is_sticky' => false]);
        }
    }
}
