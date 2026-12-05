<?php

declare(strict_types=1);

namespace ErnestDefoe\Almanac;

use ErnestDefoe\Almanac\Tags\NoTags;
use ErnestDefoe\Almanac\Tags\TagRules;
use Flarum\Foundation\AbstractServiceProvider;

/** Defaults the integrations replace while their extensions are enabled. */
class AlmanacServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        // bindIf: Tags\TagsServiceProvider may have bound the real one already.
        $this->container->bindIf(TagRules::class, NoTags::class);
    }
}
