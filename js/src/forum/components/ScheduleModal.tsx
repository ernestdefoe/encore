import app from 'flarum/forum/app';
import FormModal, { type IFormModalAttrs } from 'flarum/common/components/FormModal';
import Button from 'flarum/common/components/Button';
import Select from 'flarum/common/components/Select';
import Checkbox from 'flarum/common/components/Checkbox';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import classList from 'flarum/common/utils/classList';
import type Model from 'flarum/common/Model';
import type Mithril from 'mithril';
import type Schedule from '../models/Schedule';
import { defaultTimezone, t, text, timezones, weekdayName, when } from '../util';

interface Attrs extends IFormModalAttrs {
  schedule?: Schedule;
  onsave: (schedule: Schedule) => void;
}

interface Form {
  title: string;
  body: string;
  tagIds: number[];
  authorId: number;
  frequency: string;
  intervalDays: string;
  weekdays: number[];
  monthDay: string;
  timeOfDay: string;
  timezone: string;
  startsOn: string;
  ends: string;
  endsOn: string;
  maxRuns: string;
  sticky: boolean;
  locked: boolean;
  unstickyPrevious: boolean;
  lockPrevious: boolean;
}

interface Preview {
  nextRunAt: string | null;
  following: string[];
  title: string;
  bodyHtml: string;
}

const today = () => {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
};

/** New or edit: the schedule's text, where and as whom it posts, when, and a live preview. */
export default class ScheduleModal extends FormModal<Attrs> {
  form!: Form;
  preview: Preview | null = null;
  previewing = false;
  timer: number | null = null;

  oninit(vnode: Mithril.Vnode<Attrs, this>) {
    super.oninit(vnode);

    const s = this.attrs.schedule;
    const me = Number(app.session.user!.id());
    this.form = {
      title: s?.title() ?? '',
      body: s?.body() ?? '',
      tagIds: s?.tagIds() ?? [],
      authorId: s?.authorId() ?? me,
      frequency: s?.frequency() ?? 'weekly',
      intervalDays: String(s?.intervalDays() ?? 7),
      weekdays: s?.weekdays() ?? [1],
      monthDay: String(s?.monthDay() ?? 1),
      timeOfDay: s?.timeOfDay() ?? '09:00',
      timezone: s?.timezone() ?? defaultTimezone(),
      startsOn: s?.startsOn() ?? today(),
      ends: s?.maxRuns() ? 'count' : s?.endsOn() ? 'date' : 'never',
      endsOn: s?.endsOn() ?? '',
      maxRuns: String(s?.maxRuns() ?? 10),
      sticky: s?.sticky() ?? false,
      locked: s?.locked() ?? false,
      unstickyPrevious: s?.unstickyPrevious() ?? false,
      lockPrevious: s?.lockPrevious() ?? false,
    };

    this.refresh(0);
  }

  className() {
    return 'AlmanacModal Modal--large';
  }

  title() {
    return this.attrs.schedule ? t('ernestdefoe-almanac.forum.modal.edit_title') : t('ernestdefoe-almanac.forum.modal.new_title');
  }

  /** Change a field and refresh the preview a moment after typing stops. */
  set<K extends keyof Form>(key: K, value: Form[K]) {
    this.form[key] = value;
    this.refresh(500);
  }

  content() {
    const f = this.form;
    const once = f.frequency === 'once';

    return (
      <div className="Modal-body AlmanacModal-body">
        <div className="Form AlmanacModal-fields">
          <div className="Form-group">
            <label for="almanac-title">{t('ernestdefoe-almanac.forum.modal.title_label')}</label>
            <input
              id="almanac-title"
              className="FormControl"
              maxlength={200}
              value={f.title}
              oninput={(e: InputEvent) => this.set('title', (e.target as HTMLInputElement).value)}
            />
          </div>
          <div className="Form-group">
            <label for="almanac-body">{t('ernestdefoe-almanac.forum.modal.body_label')}</label>
            <textarea
              id="almanac-body"
              className="FormControl"
              rows={6}
              value={f.body}
              oninput={(e: InputEvent) => this.set('body', (e.target as HTMLTextAreaElement).value)}
            />
            <p className="helpText">
              {t('ernestdefoe-almanac.forum.modal.placeholders_help', {
                list: '{date} {weekday} {day} {month} {year} {week} {time} {count} {date:MMM D}',
              })}
            </p>
          </div>

          {this.tagPicker()}

          <div className="Form-group">
            <label for="almanac-author">{t('ernestdefoe-almanac.forum.modal.author_label')}</label>
            <Select
              id="almanac-author"
              value={`u${f.authorId}`}
              options={this.authorOptions()}
              onchange={(value: string) => this.set('authorId', Number(value.slice(1)))}
            />
          </div>

          <fieldset className="AlmanacModal-when">
            <legend>{t('ernestdefoe-almanac.forum.modal.when_legend')}</legend>
            <div className="AlmanacModal-row">
              <div className="Form-group">
                <label for="almanac-frequency">{t('ernestdefoe-almanac.forum.modal.repeat_label')}</label>
                <Select
                  id="almanac-frequency"
                  value={f.frequency}
                  options={{
                    once: text('ernestdefoe-almanac.forum.repeat.once'),
                    daily: text('ernestdefoe-almanac.forum.repeat.daily'),
                    weekly: text('ernestdefoe-almanac.forum.repeat.weekly'),
                    monthly: text('ernestdefoe-almanac.forum.repeat.monthly'),
                    interval: text('ernestdefoe-almanac.forum.repeat.interval'),
                  }}
                  onchange={(value: string) => this.set('frequency', value)}
                />
              </div>
              <div className="Form-group">
                <label for="almanac-starts">
                  {once ? t('ernestdefoe-almanac.forum.modal.date_label') : t('ernestdefoe-almanac.forum.modal.starts_label')}
                </label>
                <input
                  id="almanac-starts"
                  type="date"
                  className="FormControl"
                  value={f.startsOn}
                  oninput={(e: InputEvent) => this.set('startsOn', (e.target as HTMLInputElement).value)}
                />
              </div>
              <div className="Form-group">
                <label for="almanac-time">{t('ernestdefoe-almanac.forum.modal.time_label')}</label>
                <input
                  id="almanac-time"
                  type="time"
                  className="FormControl"
                  value={f.timeOfDay}
                  oninput={(e: InputEvent) => this.set('timeOfDay', (e.target as HTMLInputElement).value)}
                />
              </div>
            </div>

            {f.frequency === 'weekly' ? (
              <div className="Form-group">
                <span className="AlmanacModal-label" id="almanac-days-label">
                  {t('ernestdefoe-almanac.forum.modal.days_label')}
                </span>
                <div className="AlmanacModal-days" role="group" aria-labelledby="almanac-days-label">
                  {[1, 2, 3, 4, 5, 6, 7].map((day) => {
                    const on = f.weekdays.includes(day);
                    return (
                      <button
                        type="button"
                        className={classList('AlmanacChip', on && 'is-on')}
                        aria-pressed={on ? 'true' : 'false'}
                        title={weekdayName(day, 'long')}
                        onclick={() => this.set('weekdays', on ? f.weekdays.filter((d) => d !== day) : [...f.weekdays, day].sort())}
                      >
                        {weekdayName(day)}
                      </button>
                    );
                  })}
                </div>
              </div>
            ) : null}

            {f.frequency === 'monthly' ? (
              <div className="Form-group">
                <label for="almanac-monthday">{t('ernestdefoe-almanac.forum.modal.month_day_label')}</label>
                <input
                  id="almanac-monthday"
                  type="number"
                  min={1}
                  max={31}
                  className="FormControl AlmanacModal-number"
                  value={f.monthDay}
                  oninput={(e: InputEvent) => this.set('monthDay', (e.target as HTMLInputElement).value)}
                />
                <p className="helpText">{t('ernestdefoe-almanac.forum.modal.month_day_help')}</p>
              </div>
            ) : null}

            {f.frequency === 'interval' ? (
              <div className="Form-group">
                <label for="almanac-interval">{t('ernestdefoe-almanac.forum.modal.interval_label')}</label>
                <input
                  id="almanac-interval"
                  type="number"
                  min={1}
                  max={365}
                  className="FormControl AlmanacModal-number"
                  value={f.intervalDays}
                  oninput={(e: InputEvent) => this.set('intervalDays', (e.target as HTMLInputElement).value)}
                />
              </div>
            ) : null}

            <div className="Form-group">
              <label for="almanac-timezone">{t('ernestdefoe-almanac.forum.modal.timezone_label')}</label>
              <Select
                id="almanac-timezone"
                value={f.timezone}
                options={Object.fromEntries(timezones().map((zone) => [zone, zone.replace(/_/g, ' ')]))}
                onchange={(value: string) => this.set('timezone', value)}
              />
            </div>

            {once ? null : (
              <div className="AlmanacModal-row">
                <div className="Form-group">
                  <label for="almanac-ends">{t('ernestdefoe-almanac.forum.modal.ends_label')}</label>
                  <Select
                    id="almanac-ends"
                    value={f.ends}
                    options={{
                      never: text('ernestdefoe-almanac.forum.modal.ends_never'),
                      date: text('ernestdefoe-almanac.forum.modal.ends_date'),
                      count: text('ernestdefoe-almanac.forum.modal.ends_count'),
                    }}
                    onchange={(value: string) => this.set('ends', value)}
                  />
                </div>
                {f.ends === 'date' ? (
                  <div className="Form-group">
                    <label for="almanac-ends-on">{t('ernestdefoe-almanac.forum.modal.ends_on_label')}</label>
                    <input
                      id="almanac-ends-on"
                      type="date"
                      className="FormControl"
                      value={f.endsOn}
                      oninput={(e: InputEvent) => this.set('endsOn', (e.target as HTMLInputElement).value)}
                    />
                  </div>
                ) : null}
                {f.ends === 'count' ? (
                  <div className="Form-group">
                    <label for="almanac-max-runs">{t('ernestdefoe-almanac.forum.modal.max_runs_label')}</label>
                    <input
                      id="almanac-max-runs"
                      type="number"
                      min={1}
                      className="FormControl AlmanacModal-number"
                      value={f.maxRuns}
                      oninput={(e: InputEvent) => this.set('maxRuns', (e.target as HTMLInputElement).value)}
                    />
                  </div>
                ) : null}
              </div>
            )}
          </fieldset>

          {this.options()}

          <div className="Form-group AlmanacModal-actions">
            <Button type="submit" className="Button Button--primary" loading={this.loading}>
              {this.attrs.schedule ? t('ernestdefoe-almanac.forum.modal.save') : t('ernestdefoe-almanac.forum.modal.create')}
            </Button>
          </div>
        </div>

        <aside className="AlmanacPreview" aria-live="polite">
          <h4 className="AlmanacPreview-heading">{t('ernestdefoe-almanac.forum.modal.preview_heading')}</h4>
          {this.previewView()}
        </aside>
      </div>
    );
  }

  tagPicker(): Mithril.Children {
    if (!app.initializers.has('flarum-tags')) return null;

    const tags = (app.store.all('tags') as Model[])
      .filter((tag) => !tag.attribute('isHidden') || this.form.tagIds.includes(Number(tag.id())))
      .sort((a, b) => (a.attribute<number | null>('position') ?? 999) - (b.attribute<number | null>('position') ?? 999));

    return (
      <div className="Form-group">
        <span className="AlmanacModal-label" id="almanac-tags-label">
          {t('ernestdefoe-almanac.forum.modal.tags_label')}
        </span>
        <div className="AlmanacModal-tags" role="group" aria-labelledby="almanac-tags-label">
          {tags.map((tag) => {
            const id = Number(tag.id());
            const on = this.form.tagIds.includes(id);
            return (
              <button
                type="button"
                className={classList('AlmanacChip', on && 'is-on')}
                aria-pressed={on ? 'true' : 'false'}
                onclick={() => this.set('tagIds', on ? this.form.tagIds.filter((other) => other !== id) : [...this.form.tagIds, id])}
              >
                {tag.attribute<string>('name')}
              </button>
            );
          })}
        </div>
      </div>
    );
  }

  /** Myself, the admin's accounts, and whoever the schedule posts as now. Keys are strings so the order holds. */
  authorOptions(): Record<string, string> {
    const me = app.session.user!;
    const options: Record<string, string> = { [`u${me.id()}`]: text('ernestdefoe-almanac.forum.modal.author_me', { name: me.displayName() }) };

    for (const account of app.forum.attribute<{ id: number; name: string }[]>('almanacAuthors') ?? []) {
      options[`u${account.id}`] ??= account.name;
    }

    const current = this.attrs.schedule?.author();
    if (current) options[`u${current.id()}`] ??= current.displayName();

    return options;
  }

  options(): Mithril.Children {
    const sticky = app.initializers.has('flarum-sticky');
    const lock = app.initializers.has('flarum-lock');
    if (!sticky && !lock) return null;

    const box = (key: 'sticky' | 'locked' | 'unstickyPrevious' | 'lockPrevious', label: string) => (
      <Checkbox state={this.form[key]} onchange={(value: boolean) => this.set(key, value)}>
        {t(label)}
      </Checkbox>
    );

    return (
      <fieldset className="AlmanacModal-options">
        <legend>{t('ernestdefoe-almanac.forum.modal.options_legend')}</legend>
        {sticky ? box('sticky', 'ernestdefoe-almanac.forum.modal.sticky') : null}
        {lock ? box('locked', 'ernestdefoe-almanac.forum.modal.locked') : null}
        {sticky && this.form.frequency !== 'once' ? box('unstickyPrevious', 'ernestdefoe-almanac.forum.modal.unsticky_previous') : null}
        {lock && this.form.frequency !== 'once' ? box('lockPrevious', 'ernestdefoe-almanac.forum.modal.lock_previous') : null}
      </fieldset>
    );
  }

  previewView(): Mithril.Children {
    const p = this.preview;
    if (!p) return this.previewing ? <LoadingIndicator size="small" display="inline" /> : null;

    return (
      <div className={classList('AlmanacPreview-content', this.previewing && 'is-stale')}>
        <p className="AlmanacPreview-when">
          {p.nextRunAt
            ? t('ernestdefoe-almanac.forum.modal.preview_next', { when: when(new Date(p.nextRunAt), this.form.timezone) })
            : t('ernestdefoe-almanac.forum.modal.preview_none')}
        </p>
        {p.following.length ? (
          <p className="AlmanacPreview-following">
            {t('ernestdefoe-almanac.forum.modal.preview_then', { when: p.following.map((at) => when(new Date(at), this.form.timezone)).join(' · ') })}
          </p>
        ) : null}
        <h3 className="AlmanacPreview-title">
          {p.title || <span className="AlmanacPreview-empty">{t('ernestdefoe-almanac.forum.modal.preview_no_title')}</span>}
        </h3>
        <div className="AlmanacPreview-body Post-body">{m.trust(p.bodyHtml)}</div>
      </div>
    );
  }

  attributes(): Record<string, unknown> {
    const f = this.form;
    const once = f.frequency === 'once';

    return {
      title: f.title,
      body: f.body,
      tagIds: f.tagIds,
      authorId: f.authorId,
      frequency: f.frequency,
      intervalDays: f.frequency === 'interval' ? Number(f.intervalDays) || null : null,
      weekdays: f.frequency === 'weekly' ? f.weekdays : [],
      monthDay: f.frequency === 'monthly' ? Number(f.monthDay) || null : null,
      timeOfDay: f.timeOfDay,
      timezone: f.timezone,
      startsOn: f.startsOn,
      endsOn: !once && f.ends === 'date' && f.endsOn ? f.endsOn : null,
      maxRuns: !once && f.ends === 'count' ? Number(f.maxRuns) || null : null,
      sticky: f.sticky,
      locked: f.locked,
      unstickyPrevious: !once && f.unstickyPrevious,
      lockPrevious: !once && f.lockPrevious,
    };
  }

  refresh(delay: number) {
    if (this.timer) clearTimeout(this.timer);
    this.timer = window.setTimeout(() => {
      this.previewing = true;
      m.redraw();
      app
        .request<{ data: Preview }>({
          method: 'POST',
          url: `${app.forum.attribute('apiUrl')}/almanac-schedules/preview`,
          body: { data: { id: this.attrs.schedule?.id(), attributes: this.attributes() } },
          // A half-typed form is not an error worth an alert; the preview just stays as it was.
          errorHandler: () => {},
        })
        .then((response) => {
          this.preview = response.data;
        })
        .catch(() => {
          // A half-typed form: keep the last preview, no alert.
        })
        .finally(() => {
          this.previewing = false;
          m.redraw();
        });
    }, delay);
  }

  onremove(vnode: Mithril.VnodeDOM<Attrs, this>) {
    super.onremove(vnode);
    if (this.timer) clearTimeout(this.timer);
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();
    this.loading = true;

    const schedule = this.attrs.schedule ?? app.store.createRecord<Schedule>('almanac-schedules');
    schedule
      .save(this.attributes())
      .then((saved) => {
        this.attrs.onsave(saved);
        this.hide();
      })
      .catch((error) => {
        this.loading = false;
        this.onerror(error);
        m.redraw();
      });
  }
}
