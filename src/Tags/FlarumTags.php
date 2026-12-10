<?php

declare(strict_types=1);

namespace ErnestDefoe\Encore\Tags;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Symfony\Contracts\Translation\TranslatorInterface;

/** flarum/tags is on (bound by TagsServiceProvider through Extend\Conditional). */
class FlarumTags implements TagRules
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    public function relationship(array $tagIds): ?array
    {
        return $tagIds === [] ? null : ['data' => array_map(fn (int $id): array => ['type' => 'tags', 'id' => (string) $id], $tagIds)];
    }

    public function problem(User $author, array $tagIds): ?string
    {
        // A member's new discussion must carry a tag; an empty list is refused too.
        if ($tagIds === []) {
            return $author->hasPermission('bypassTagCounts') ? null : $this->translator->trans('ernestdefoe-encore.api.needs_tag');
        }

        $tags = Tag::query()->whereIn('id', $tagIds)->get();
        if ($tags->count() !== count(array_unique($tagIds))) {
            return $this->translator->trans('ernestdefoe-encore.api.tag_missing');
        }

        // A restricted tag must be visible to the account as well, or core answers 404.
        $refused = $tags->reject(fn (Tag $tag): bool => $author->can('viewForum', $tag) && $author->can('startDiscussion', $tag));

        if ($refused->isNotEmpty()) {
            return $this->translator->trans(
                'ernestdefoe-encore.api.author_cannot_start_in_tags',
                ['name' => $author->display_name, 'tags' => $refused->pluck('name')->implode(', ')]
            );
        }

        if ($author->hasPermission('bypassTagCounts')) {
            return null;
        }

        // The forum's tag counts, counted as core counts them (DiscussionResourceFields): a primary tag
        // is a top-level tag with a position; children and secondary tags count as secondary.
        $primary = $tags->filter(fn (Tag $tag): bool => $tag->position !== null && $tag->parent_id === null)->count();

        return $this->countProblem('primary', $primary) ?? $this->countProblem('secondary', $tags->count() - $primary);
    }

    /** @param 'primary'|'secondary' $kind */
    private function countProblem(string $kind, int $count): ?string
    {
        $min = $this->number("flarum-tags.min_{$kind}_tags");
        $max = $this->number("flarum-tags.max_{$kind}_tags");
        if ($count >= $min && $count <= $max) {
            return null;
        }

        $words = ['kind' => $this->translator->trans("ernestdefoe-encore.api.tag_kind_$kind"), 'count' => $count, 'min' => $min, 'max' => $max];
        $key = match (true) {
            $max === 0 => 'tag_count_none',
            $min === $max => 'tag_count_exact',
            default => 'tag_count_between',
        };

        return $this->translator->trans("ernestdefoe-encore.api.$key", $words);
    }

    private function number(string $key): int
    {
        $value = $this->settings->get($key);

        return is_numeric($value) ? (int) $value : 0;
    }
}
