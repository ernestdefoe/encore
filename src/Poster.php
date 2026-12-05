<?php

declare(strict_types=1);

namespace ErnestDefoe\Almanac;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\ValidationException;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Laminas\Diactoros\ServerRequest;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Posts one slot of a schedule.
 *
 * The slot is CLAIMED first: its run row is inserted under a unique (schedule, slot) key and
 * committed before the discussion is started. A second run that reaches the same slot (two
 * overlapping scheduler runs, a retry after a deploy restarted PHP mid-run) fails that insert
 * and posts nothing. The discussion is started through core's own discussion endpoint as the
 * author, so approval, tag permissions, mentions, subscriptions, notifications and search
 * indexing behave exactly as for a discussion from the composer.
 */
class Poster
{
    public function __construct(
        // JsonApi lazily: it builds every API resource, ours (which uses this class) included.
        private readonly Container $container,
        private readonly Authors $authors,
        private readonly Template $template,
        private readonly ExtensionManager $extensions,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $log,
    ) {
    }

    /** Null when the slot was already claimed (posted, or being posted, by another run). */
    public function post(Schedule $schedule, CarbonInterface $slot, int $missed = 0, bool $manual = false): ?Run
    {
        $count = $schedule->run_count + 1;
        $title = $this->title($schedule, $slot, $count);
        $key = ($manual ? 'manual ' : '').$slot->copy()->utc()->format('Y-m-d H:i');

        $run = new Run();
        $run->schedule_id = $schedule->id;
        $run->slot_key = $key;
        $run->slot_at = $slot->copy()->utc();
        $run->status = Run::PENDING;
        $run->title = $title;
        $run->missed = $missed;
        $run->created_at = Carbon::now();

        try {
            // In its own (nested) transaction: on PostgreSQL a failed insert aborts the transaction
            // around it, so inside someone else's the claim must roll back to a savepoint alone.
            $run->getConnection()->transaction(fn () => $run->save());
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        try {
            $discussion = $this->start($schedule, $title, $this->template->render($schedule->body, $schedule, $slot, $count));
        } catch (\Throwable $e) {
            $message = $this->describe($e);
            $run->status = Run::FAILED;
            $run->message = mb_substr($message, 0, 500);
            $run->save();

            $schedule->last_error = mb_substr($message, 0, 500);
            $schedule->save();
            $this->log->warning('[almanac] schedule '.$schedule->id.' slot '.$key.' not posted: '.$message);

            return $run;
        }

        $this->tidyPrevious($schedule);

        $run->status = Run::POSTED;
        $run->discussion_id = (int) $discussion->id;
        $run->save();

        $schedule->run_count = $count;
        $schedule->last_run_at = Carbon::now();
        $schedule->last_discussion_id = (int) $discussion->id;
        $schedule->last_error = null;
        $schedule->save();

        return $run;
    }

    public function title(Schedule $schedule, CarbonInterface $slot, int $count): string
    {
        return mb_substr(trim($this->template->render($schedule->title, $schedule, $slot, $count)), 0, 200);
    }

    private function start(Schedule $schedule, string $title, string $content): Discussion
    {
        $author = $schedule->author_id !== null ? User::query()->find($schedule->author_id) : null;
        if (! $author instanceof User) {
            throw new ValidationException(['author' => $this->translator->trans('ernestdefoe-almanac.api.author_gone')]);
        }

        if (! $this->authors->allows($schedule->user_id, (int) $author->id)) {
            throw new ValidationException(['author' => $this->translator->trans('ernestdefoe-almanac.api.author_not_allowed', ['name' => $author->display_name])]);
        }

        $tagIds = $schedule->tagIds();
        if (($problem = $this->authors->problem($author, $tagIds)) !== null) {
            throw new ValidationException(['author' => $problem]);
        }

        $data = ['type' => 'discussions', 'attributes' => ['title' => $title, 'content' => $content]];
        if ($tagIds !== [] && $this->extensions->isEnabled('flarum-tags')) {
            $data['relationships'] = ['tags' => ['data' => array_map(fn (int $id): array => ['type' => 'tags', 'id' => (string) $id], $tagIds)]];
        }

        // A fresh request: process() merges the base request's body into ours, and the request
        // this runs in (Post now) carries the schedule's.
        $discussion = $this->container->make(JsonApi::class)->forResource(DiscussionResource::class)
            ->forEndpoint('create')
            ->withRequest(new ServerRequest())
            ->process(['data' => $data], [], ['actor' => $author]);

        if (! $discussion instanceof Discussion) {
            throw new \RuntimeException('The discussion endpoint returned no discussion.');
        }

        // Quietly, as part of the post: no "stickied the discussion" event post under it.
        $changed = false;
        if ($schedule->sticky && $this->extensions->isEnabled('flarum-sticky')) {
            $discussion->setAttribute('is_sticky', true);
            $changed = true;
        }
        if ($schedule->locked && $this->extensions->isEnabled('flarum-lock')) {
            $discussion->setAttribute('is_locked', true);
            $changed = true;
        }
        if ($changed) {
            $discussion->save();
        }

        return $discussion;
    }

    /** Unsticky and/or lock the discussion the schedule posted last time. */
    private function tidyPrevious(Schedule $schedule): void
    {
        if ($schedule->last_discussion_id === null) {
            return;
        }

        $attributes = [];
        if ($schedule->unsticky_previous && $this->extensions->isEnabled('flarum-sticky')) {
            $attributes['is_sticky'] = false;
        }
        if ($schedule->lock_previous && $this->extensions->isEnabled('flarum-lock')) {
            $attributes['is_locked'] = true;
        }

        if ($attributes !== []) {
            Discussion::query()->whereKey($schedule->last_discussion_id)->update($attributes);
        }
    }

    private function describe(\Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return implode(' ', array_map('strval', array_merge(array_values($e->getAttributes()), array_values($e->getRelationships()))));
        }

        if ($e instanceof \Tobyz\JsonApiServer\Exception\UnprocessableEntityException) {
            return implode(' ', array_map(fn (mixed $error): string => is_array($error) && is_string($error['detail'] ?? null) ? $error['detail'] : '', $e->errors));
        }

        return $e->getMessage() !== '' ? $e->getMessage() : $e::class;
    }
}
