<?php

declare(strict_types=1);

/*
 * Almanac for Flarum 2: discussions that post themselves on a schedule.
 *
 * Moderators with "Manage scheduled discussions" keep schedules on the /almanac page
 * (Api\ScheduleResource). The scheduler runs `almanac:run` every minute (Console\RunSchedulesCommand),
 * which posts each due slot once through core's own discussion endpoint (Poster).
 *
 * String literals only below, never one of our class constants read at load time: it would
 * autoload during boot and fatal every request while a deploy swaps composer's autoload map.
 */

use ErnestDefoe\Almanac\Api\ForumFields;
use ErnestDefoe\Almanac\Api\RunResource;
use ErnestDefoe\Almanac\Api\ScheduleResource;
use ErnestDefoe\Almanac\Console\RunSchedulesCommand;
use Flarum\Api\Resource\ForumResource;
use Flarum\Extend;
use Illuminate\Console\Scheduling\Event;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        // The schedules page is a lazy chunk, fetched when first opened.
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/less/forum.less')
        ->route('/almanac', 'ernestdefoe-almanac.schedules'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    new Extend\Locales(__DIR__.'/locale'),

    new Extend\ApiResource(ScheduleResource::class),
    new Extend\ApiResource(RunResource::class),

    (new Extend\ApiResource(ForumResource::class))
        ->fields(ForumFields::class),

    // Every minute; the command posts only what is due. No arguments: a keyed `--flag` would be
    // rendered `--flag='1'`, which a value-less option refuses (silently, output goes nowhere).
    (new Extend\Console())
        ->command(RunSchedulesCommand::class)
        ->schedule(RunSchedulesCommand::class, function (Event $event): void {
            $event->everyMinute()->withoutOverlapping(10);
        }),
];
