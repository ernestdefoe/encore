import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';

/* Every setting and permission. */
export default [
  new Extend.Admin()
    .setting(
      () => ({
        setting: 'ernestdefoe-almanac.authors',
        type: 'text',
        label: app.translator.trans('ernestdefoe-almanac.admin.settings.authors'),
        help: app.translator.trans('ernestdefoe-almanac.admin.settings.authors_help'),
        placeholder: 'forumbot',
      }),
      100
    )
    .setting(
      () => ({
        setting: 'ernestdefoe-almanac.timezone',
        type: 'text',
        label: app.translator.trans('ernestdefoe-almanac.admin.settings.timezone'),
        help: app.translator.trans('ernestdefoe-almanac.admin.settings.timezone_help'),
        placeholder: 'America/New_York',
      }),
      90
    )
    .permission(
      () => ({
        permission: 'ernestdefoe-almanac.manage',
        icon: 'fas fa-calendar-alt',
        label: app.translator.trans('ernestdefoe-almanac.admin.permissions.manage'),
      }),
      'moderate',
      50
    ),
];
