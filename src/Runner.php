<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Expression;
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
     * A fixed number of queries however many claims are stale: one for the candidate discussions,
     * one update for the failed claims, and for the matched ones one update each for the claims
     * and their schedules.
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

        $failed = $stale->pluck('id')->diff(array_keys($matched))->values()->all();
        if ($failed !== []) {
            Run::query()->whereKey($failed)->update([
                'status' => Run::FAILED,
                'message' => $this->translator->trans('ernestdefoe-encore.api.interrupted'),
            ]);
        }
        if ($matched === []) {
            return;
        }

        Run::query()->whereKey(array_keys($matched))->update([
            'status' => Run::POSTED,
            'discussion_id' => $this->byId('id', array_map(fn (Discussion $d): int => (int) $d->id, $matched)),
        ]);

        // Each schedule counts the posts it hadn't counted yet and points at the newest of them.
        $counts = [];
        $latest = [];
        foreach ($stale as $run) {
            $schedule = $run->schedule;
            $discussion = $matched[$run->id] ?? null;
            if ($discussion === null || $schedule === null || $schedule->last_discussion_id === (int) $discussion->id) {
                continue;
            }
            $counts[$schedule->id] = ($counts[$schedule->id] ?? 0) + 1;
            $latest[$schedule->id] = max($latest[$schedule->id] ?? 0, (int) $discussion->id);
        }
        if ($counts === []) {
            return;
        }

        $schedules = Schedule::query()->whereKey(array_keys($counts));
        $grammar = $schedules->getQuery()->getGrammar();
        $schedules->update([
            'run_count' => $this->sql($grammar->wrap('run_count').' + '.$this->byId('id', $counts)->getValue($grammar)),
            'last_discussion_id' => $this->byId('id', $latest),
        ]);
        // The post time comes from the discussion itself, so no date literal goes into the SQL.
        $createdAt = Discussion::query()->select('created_at')->whereColumn('discussions.id', 'encore_schedules.last_discussion_id');
        Schedule::query()->whereKey(array_keys($counts))->update(['last_run_at' => $this->sql('('.$createdAt->toSql().')')]);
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
        $claims = $stale->filter(fn (Run $run): bool => $run->schedule?->author_id !== null && $run->created_at !== null);
        if ($claims->isEmpty()) {
            return [];
        }

        $from = $claims->min(fn (Run $run) => $run->created_at);
        $until = $claims->max(fn (Run $run) => $run->created_at)?->copy()->addMinutes(self::STALE_MINUTES);
        $candidates = Discussion::query()
            ->whereIn('user_id', $claims->map(fn (Run $run): int => (int) $run->schedule?->author_id)->unique()->values()->all())
            ->whereIn('title', $claims->pluck('title')->unique()->values()->all())
            ->whereBetween('created_at', [$from, $until])
            ->orderBy('id')
            ->get(['id', 'user_id', 'title', 'created_at']);

        $matched = [];
        foreach ($claims as $run) {
            $start = $run->created_at;
            $end = $start->copy()->addMinutes(self::STALE_MINUTES);
            $discussion = $candidates->first(fn (Discussion $d): bool => (int) $d->user_id === (int) $run->schedule?->author_id
                && mb_strtolower((string) $d->title) === mb_strtolower($run->title)
                && $d->created_at !== null && $d->created_at->between($start, $end)
                && ! in_array((int) $d->id, array_map(fn (Discussion $m): int => (int) $m->id, $matched), true));
            if ($discussion instanceof Discussion) {
                $matched[(int) $run->id] = $discussion;
            }
        }

        return $matched;
    }

    /**
     * CASE <column> WHEN <key> THEN <value> … END over whole numbers only, so nothing a member
     * typed reaches the SQL.
     *
     * @param array<int, int> $values
     */
    private function byId(string $column, array $values): Expression
    {
        $grammar = Run::query()->getQuery()->getGrammar();
        $cases = '';
        foreach ($values as $key => $value) {
            $cases .= ' WHEN '.(int) $key.' THEN '.(int) $value;
        }

        return $this->sql('CASE '.$grammar->wrap($column).$cases.' END');
    }

    /** Raw SQL built here only from grammar-wrapped names, whole numbers and a binding-free subquery. */
    private function sql(string $sql): Expression
    {
        /** @var literal-string $sql */
        return new Expression($sql);
    }

    private function keepDays(): int
    {
        $value = $this->settings->get('ernestdefoe-encore.log_days');
        $days = is_numeric($value) ? (int) $value : 0;

        return $days > 0 ? max(self::KEEP_DAYS_MIN, min(self::KEEP_DAYS_MAX, $days)) : self::KEEP_DAYS_DEFAULT;
    }
}
