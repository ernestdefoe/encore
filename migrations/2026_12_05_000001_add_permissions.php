<?php

declare(strict_types=1);

use Flarum\Database\Migration;
use Flarum\Group\Group;

// Members may add items by default; the admin changes it on the Permissions page.
return Migration::addPermissions([
    'ernestdefoe-almanac.create' => Group::MEMBER_ID,
]);
