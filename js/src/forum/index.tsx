import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import LinkButton from 'flarum/common/components/LinkButton';
import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';

export { default as extend } from './extend';

app.initializers.add('ernestdefoe-almanac', () => {
  // The schedules page in the sidebar, for those who manage schedules. Read inside the hook: the
  // forum payload is not loaded yet when initializers run.
  extend('flarum/forum/components/IndexSidebar', 'navItems', function (items: ItemList<Mithril.Children>) {
    if (!app.forum.attribute<boolean>('almanacCanManage')) return;

    items.add(
      'ernestdefoe-almanac',
      <LinkButton href={app.route('ernestdefoe-almanac.schedules')} icon="fas fa-calendar-alt">
        {app.translator.trans('ernestdefoe-almanac.forum.nav.schedules')}
      </LinkButton>,
      -5
    );
  });
});
