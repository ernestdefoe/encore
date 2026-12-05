import app from 'flarum/forum/app';
import Page from 'flarum/common/components/Page';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import humanTime from 'flarum/common/helpers/humanTime';
import classList from 'flarum/common/utils/classList';
import IndexSidebar from 'flarum/forum/components/IndexSidebar';
import PageStructure from 'flarum/forum/components/PageStructure';
import type Mithril from 'mithril';
import type Schedule from '../models/Schedule';
import type Run from '../models/Run';
import ScheduleModal from './ScheduleModal';
import { describe, discussionUrl, t, text, when } from '../util';

const STATUS: Record<string, string> = {
  posted: 'ernestdefoe-almanac.forum.log.status_posted',
  failed: 'ernestdefoe-almanac.forum.log.status_failed',
  pending: 'ernestdefoe-almanac.forum.log.status_pending',
};

/** `/almanac`: the schedules, what each posts next and posted last, and the run log. */
export default class SchedulesPage extends Page {
  private schedules: Schedule[] = [];
  private runs: Run[] = [];
  private loading = true;
  private moreRuns = false;
  private moreSchedules = false;
  private loadingRuns = false;
  private busy: Record<string, boolean> = {};

  oninit(vnode: Mithril.Vnode) {
    super.oninit(vnode);
    app.setTitle(text('ernestdefoe-almanac.forum.page.title'));

    if (!app.forum.attribute<boolean>('almanacCanManage')) {
      m.route.set(app.route('index'));
      return;
    }

    Promise.all([this.loadSchedules(), this.loadRuns(0)]).finally(() => {
      this.loading = false;
      m.redraw();
    });
  }

  loadSchedules(offset = 0): Promise<void> {
    return app.store
      .find<Schedule[]>('almanac-schedules', { page: { offset, limit: 50 } })
      .then((schedules) => {
        this.schedules = offset ? [...this.schedules, ...schedules] : schedules;
        this.moreSchedules = !!schedules.payload?.links?.next;
      })
      .catch(() => {
        // app.request already showed the error alert.
      });
  }

  loadRuns(offset: number): Promise<void> {
    this.loadingRuns = true;
    return app.store
      .find<Run[]>('almanac-runs', { page: { offset } })
      .then((runs) => {
        this.runs = offset ? [...this.runs, ...runs] : runs;
        this.moreRuns = !!runs.payload?.links?.next;
      })
      .catch(() => {
        // app.request already showed the error alert.
      })
      .finally(() => {
        this.loadingRuns = false;
        m.redraw();
      });
  }

  view() {
    return (
      <PageStructure className="AlmanacPage" sidebar={() => <IndexSidebar />}>
        <div className="AlmanacPage-header">
          <h1 className="AlmanacPage-heading">{t('ernestdefoe-almanac.forum.page.title')}</h1>
          <Button className="Button Button--primary" icon="fas fa-plus" onclick={() => this.edit()}>
            {t('ernestdefoe-almanac.forum.page.new_button')}
          </Button>
        </div>
        <p className="AlmanacPage-intro">{t('ernestdefoe-almanac.forum.page.intro')}</p>

        {this.loading ? <LoadingIndicator /> : this.list()}

        <h2 className="AlmanacPage-subheading">{t('ernestdefoe-almanac.forum.log.heading')}</h2>
        {this.log()}
      </PageStructure>
    );
  }

  list(): Mithril.Children {
    if (!this.schedules.length) return <p className="AlmanacPage-empty">{t('ernestdefoe-almanac.forum.page.empty')}</p>;

    return [
      <ul className="AlmanacList">{this.schedules.map((schedule) => this.card(schedule))}</ul>,
      this.moreSchedules ? (
        <Button className="Button" onclick={() => this.loadSchedules(this.schedules.length).finally(() => m.redraw())}>
          {t('ernestdefoe-almanac.forum.log.load_more')}
        </Button>
      ) : null,
    ];
  }

  card(schedule: Schedule): Mithril.Children {
    const id = schedule.id()!;
    const tz = schedule.timezone();
    const paused = schedule.isPaused();

    return (
      <li className={classList('AlmanacCard', paused && 'is-paused')} key={id}>
        <div className="AlmanacCard-main">
          <h3 className="AlmanacCard-title">
            {schedule.title()}
            {paused ? <span className="AlmanacBadge">{t('ernestdefoe-almanac.forum.card.paused')}</span> : null}
          </h3>
          <p className="AlmanacCard-rule">
            {describe({
              frequency: schedule.frequency(),
              intervalDays: schedule.intervalDays(),
              weekdays: schedule.weekdays(),
              monthDay: schedule.monthDay(),
              timeOfDay: schedule.timeOfDay(),
              startsOn: schedule.startsOn(),
            })}{' '}
            <span className="AlmanacCard-tz">({tz.replace(/_/g, ' ')})</span>
          </p>
          {this.facts(schedule)}
          {schedule.lastError() ? (
            <p className="AlmanacCard-error" role="alert">
              {schedule.lastError()}
            </p>
          ) : null}
        </div>
        {this.actions(schedule)}
      </li>
    );
  }

  /** Post now, pause or resume, edit, delete. */
  actions(schedule: Schedule): Mithril.Children {
    const id = schedule.id()!;
    const paused = schedule.isPaused();

    return (
      <div className="AlmanacCard-actions">
        <Button className="Button" icon="fas fa-paper-plane" loading={this.busy[`post${id}`]} onclick={() => this.postNow(schedule)}>
          {t('ernestdefoe-almanac.forum.card.post_now')}
        </Button>
        <Button
          className="Button"
          icon={paused ? 'fas fa-play' : 'fas fa-pause'}
          loading={this.busy[`pause${id}`]}
          onclick={() => this.togglePause(schedule)}
        >
          {paused ? t('ernestdefoe-almanac.forum.card.resume') : t('ernestdefoe-almanac.forum.card.pause')}
        </Button>
        <Button className="Button" icon="fas fa-pencil-alt" onclick={() => this.edit(schedule)}>
          {t('ernestdefoe-almanac.forum.card.edit')}
        </Button>
        <Button className="Button Button--danger" icon="fas fa-trash-alt" onclick={() => this.remove(schedule)}>
          {t('ernestdefoe-almanac.forum.card.delete')}
        </Button>
      </div>
    );
  }

  /** Next post, last post, who posts it and how many so far. */
  facts(schedule: Schedule): Mithril.Children {
    const tz = schedule.timezone();
    const next = schedule.nextRunAt();
    const slug = schedule.lastDiscussionSlug();
    const author = schedule.author();

    return (
      <dl className="AlmanacCard-facts">
        <div>
          <dt>{t('ernestdefoe-almanac.forum.card.next')}</dt>
          <dd>{next ? when(next, tz) : t('ernestdefoe-almanac.forum.card.finished')}</dd>
        </div>
        <div>
          <dt>{t('ernestdefoe-almanac.forum.card.last')}</dt>
          <dd>
            {slug ? (
              <Link className="AlmanacCard-link" href={discussionUrl(slug)}>
                {schedule.lastDiscussionTitle()}
              </Link>
            ) : (
              t('ernestdefoe-almanac.forum.card.never')
            )}
            {schedule.lastRunAt() ? <span className="AlmanacCard-ago"> · {humanTime(schedule.lastRunAt()!)}</span> : null}
          </dd>
        </div>
        <div>
          <dt>{t('ernestdefoe-almanac.forum.card.posted_as')}</dt>
          <dd>{author ? author.displayName() : t('ernestdefoe-almanac.forum.card.no_author')}</dd>
        </div>
        <div>
          <dt>{t('ernestdefoe-almanac.forum.card.count')}</dt>
          <dd>{schedule.runCount()}</dd>
        </div>
      </dl>
    );
  }

  log(): Mithril.Children {
    if (!this.runs.length)
      return this.loadingRuns ? <LoadingIndicator /> : <p className="AlmanacPage-empty">{t('ernestdefoe-almanac.forum.log.empty')}</p>;

    return (
      <div className="AlmanacLog">
        <ul className="AlmanacLog-list">
          {this.runs.map((run) => {
            const slug = run.discussionSlug();
            return (
              <li className={classList('AlmanacLog-item', `is-${run.status()}`)} key={run.id()}>
                <span className={classList('AlmanacStatus', `AlmanacStatus--${run.status()}`)}>
                  {STATUS[run.status()] ? t(STATUS[run.status()]) : run.status()}
                </span>
                <span className="AlmanacLog-title">
                  {slug ? (
                    <Link className="AlmanacLog-link" href={discussionUrl(slug)}>
                      {run.title()}
                    </Link>
                  ) : (
                    run.title()
                  )}
                </span>
                <span className="AlmanacLog-meta">
                  {humanTime(run.createdAt())}
                  {run.manual() ? ` · ${text('ernestdefoe-almanac.forum.log.manual')}` : ''}
                  {run.missed() ? ` · ${text('ernestdefoe-almanac.forum.log.missed', { count: run.missed() })}` : ''}
                </span>
                {run.message() ? <span className="AlmanacLog-message">{run.message()}</span> : null}
              </li>
            );
          })}
        </ul>
        {this.moreRuns ? (
          <Button className="Button" loading={this.loadingRuns} onclick={() => this.loadRuns(this.runs.length)}>
            {t('ernestdefoe-almanac.forum.log.load_more')}
          </Button>
        ) : null}
      </div>
    );
  }

  edit(schedule?: Schedule) {
    app.modal.show(ScheduleModal, {
      schedule,
      onsave: (saved: Schedule) => {
        if (!this.schedules.includes(saved)) this.schedules = [saved, ...this.schedules];
        m.redraw();
      },
    });
  }

  postNow(schedule: Schedule) {
    if (!confirm(text('ernestdefoe-almanac.forum.card.post_now_confirm'))) return;

    const key = `post${schedule.id()}`;
    this.busy[key] = true;
    app
      .request<{ data: { discussionId: number | null } }>({
        method: 'POST',
        url: `${app.forum.attribute('apiUrl')}/almanac-schedules/${schedule.id()}/post`,
      })
      .then(() => {
        app.alerts.show({ type: 'success' }, text('ernestdefoe-almanac.forum.card.posted'));
        return Promise.all([app.store.find('almanac-schedules', schedule.id()!), this.loadRuns(0)]);
      })
      .catch(() => {
        // app.request already showed the reason; the card and the run log have it too.
        return Promise.all([app.store.find('almanac-schedules', schedule.id()!), this.loadRuns(0)]);
      })
      .finally(() => {
        this.busy[key] = false;
        m.redraw();
      });
  }

  togglePause(schedule: Schedule) {
    const key = `pause${schedule.id()}`;
    this.busy[key] = true;
    schedule
      .save({ isPaused: !schedule.isPaused() })
      .catch(() => {
        // app.request already showed the error alert.
      })
      .finally(() => {
        this.busy[key] = false;
        m.redraw();
      });
  }

  remove(schedule: Schedule) {
    if (!confirm(text('ernestdefoe-almanac.forum.card.delete_confirm'))) return;

    schedule
      .delete()
      .then(() => {
        this.schedules = this.schedules.filter((other) => other !== schedule);
      })
      .catch(() => {
        // app.request already showed the error alert.
      })
      .finally(() => m.redraw());
  }
}
