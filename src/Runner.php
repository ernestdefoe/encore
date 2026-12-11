<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One scheduler tick: posts every slot that has come due.
 *
 * Catch-up: when the scheduler was down and a schedule passed several slots, only the newest one
 * is posted; the run log records how many were skipped.
 */
class Runner
{
    /** A pending claim older than this was cut off (a deploy, a crash) and is settled, never retried. */
    private const STALE_MINUTES = 10;

    /** Run log retention (setting `ernestdefoe-encore.log_days`), clamped; each schedule's last post stays on the schedule itself. */
    public const KEEP_DAYS_DEFAULT = 365;

    private const KEEP_DAYS_MIN = 7;

    private const KEEP_DAYS_MAX = 3650;

    /** How many schedules one tick posts; the rest wait a minute. */
    private const BATCH = 25;

    public function __construct(
        private readonly Recurrence $recurrence,
        private readonly Poster $poster,
        private readonly LoggerInterface $log,
        private readonly TranslatorInterface $translator,
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /** @return list<Run> the runs this tick made */
    public function tick(?CarbonInterface $now = null): array
    {
        $now ??= Carbon::now();
        $this->settleInterrupted($now);
        Run::query()->where('created_at', '<', $now->copy()->subDays($this->keepDays()))->delete();

        $due = Schedule::query()
            ->where('is_paused', false)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now)
            ->orderBy('next_run_at')
            ->limit(self::BATCH)
            ->get();

        $runs = [];
        foreach ($due as $schedule) {
            $latest = $this->recurrence->latestDue($schedule, $now);
            if ($latest === null) {
                continue;
            }
            [$slot, $missed] = $latest;

            if ($missed > 0) {
                $this->log->info('[encore] schedule '.$schedule->id.' missed '.$missed.' slot(s) while the scheduler was down; posting only '.$slot->toIso8601String());
            }

            $run = $this->poster->post($schedule, $slot, $missed);
            if ($run !== null) {
                $runs[] = $run;
            }

            // Whoever posted the slot, the next one is after it and after now.
            $schedule->refresh();
            $schedule->next_run_at = $this->recurrence->next($schedule, $slot->greaterThan($now) ? $slot : $now);
            $schedule->save();
        }

        return $runs;
    }

    /**
     * Claims that never finished: the process died between claiming the slot and recording the
     * discussion. Match the discussion it may have started (same author, same title, just after
     * the claim); otherwise mark the slot failed. Either way it is never posted again.
     *
     * The same few queries however many claims are stale: one for the candidate discussions,
     * then one write each for the failed claims, the matched claims and their schedules.
     */
    private function settleInterrupted(CarbonInterface $now): void
    {
        $stale = Run::query()
            ->where('status', Run::PENDING)
            ->where('created_at', '<', $now->copy()->subMinutes(self::STALE_MINUTES))
            ->with('schedule')
            ->orderBy('id')
            ->limit(50)
            ->get();
        if ($stale->isEmpty()) {
            return;
        }

        $matched = $this->startedDiscussions($stale);
        $failed = $stale->reject(fn (Run $run): bool => isset($matched[$run->id]));

        Run::query()->getConnection()->transaction(function () use ($stale, $matched, $failed): void {
            if ($failed->isNotEmpty()) {
                Run::query()->whereKey($failed->modelKeys())->update([
                    'status' => Run::FAILED,
                    'message' => $this->translator->trans('ernestdefoe-encore.api.interrupted'),
                ]);
            }
            if ($matched === []) {
                return;
            }

            // Each matched claim has its own discussion: one upsert of the rows as loaded, changed.
            $runs = $stale->filter(fn (Run $run): bool => isset($matched[$run->id]));
            Run::query()->toBase()->upsert(
                $runs->map(fn (Run $run): array => ['status' => Run::POSTED, 'discussion_id' => (int) $matched[$run->id]->id] + $run->getRawOriginal())->values()->all(),
                ['id'],
                ['status', 'discussion_id']
            );

            $schedules = $this->settledSchedules($runs, $matched);
            if ($schedules !== []) {
                Schedule::query()->toBase()->upsert($schedules, ['id'], ['run_count', 'last_discussion_id', 'last_run_at', 'updated_at']);
            }
        });
    }

    /**
     * The schedules of claims that turned out to have posted, as rows: each counts the posts it
     * hadn't counted yet, and its last post moves forward only, never back to an older thread
     * (Post now may have made a newer one while the claim was stuck).
     *
     * @param Collection<int, Run> $runs
     * @param array<int, Discussion> $matched
     * @return list<array<string, mixed>>
     */
    private function settledSchedules(Collection $runs, array $matched): array
    {
        $rows = [];
        foreach ($runs as $run) {
            $schedule = $run->schedule;
            $discussion = $matched[$run->id];
            if ($schedule === null || $schedule->last_discussion_id === (int) $discussion->id) {
                continue;
            }
            // Later claims of the same schedule build on the row the earlier ones changed.
            $schedule->run_count++;
            if ((int) $discussion->id > (int) $schedule->last_discussion_id) {
                $schedule->last_discussion_id = (int) $discussion->id;
                $schedule->last_run_at = $discussion->created_at;
            }
            $schedule->updated_at = Carbon::now();
            $rows[$schedule->id] = $schedule;
        }

        // Attribute values as the database takes them (dates formatted, casts undone).
        return array_values(array_map(fn (Schedule $schedule): array => $schedule->getAttributes(), $rows));
    }

    /**
     * The discussion each stale claim may have started, keyed by the claim's id: one query for
     * every claim's author, title and time window, matched here.
     *
     * @param Collection<int, Run> $stale
     * @return array<int, Discussion>
     */
    private function startedDiscussions(Collection $stale): array
    {
        $claims = $stale->filter(fn (Run $run): bool => $run->schedule?->author_id !== null);
        if ($claims->isEmpty()) {
            return [];
        }

        $candidates = Discussion::query()
            ->whereIn('user_id', $claims->map(fn (Run $run): int => (int) $run->schedule?->author_id)->unique()->values()->all())
            ->whereIn('title', $claims->pluck('title')->unique()->values()->all())
            ->whereBetween('created_at', [
                $claims->min(fn (Run $run): CarbonInterface => $run->created_at),
                $claims->max(fn (Run $run): CarbonInterface => $run->created_at->copy()->addMinutes(self::STALE_MINUTES)),
            ])
            ->orderBy('id')
            ->get(['id', 'user_id', 'title', 'created_at']);

        $matched = [];
        $used = [];
        foreach ($claims as $run) {
            $end = $run->created_at->copy()->addMinutes(self::STALE_MINUTES);
            $discussion = $candidates->first(fn (Discussion $d): bool => ! isset($used[$d->id])
                && (int) $d->user_id === (int) $run->schedule?->author_id
                && $d->title === $run->title
                && $d->created_at?->between($run->created_at, $end) === true);
            if ($discussion instanceof Discussion) {
                $matched[(int) $run->id] = $discussion;
                $used[$discussion->id] = true;
            }
        }

        return $matched;
    }

    private function keepDays(): int
    {
        $value = $this->settings->get('ernestdefoe-encore.log_days');
        $days = is_numeric($value) ? (int) $value : 0;

        return $days > 0 ? max(self::KEEP_DAYS_MIN, min(self::KEEP_DAYS_MAX, $days)) : self::KEEP_DAYS_DEFAULT;
    }
}
