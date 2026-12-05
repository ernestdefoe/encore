<?php

declare(strict_types=1);

namespace ErnestDefoe\Almanac;

use Flarum\Extension\ExtensionManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Support\Collection;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Who a schedule may post as: the moderator who set it up, or one of the accounts the admin lists
 * under "Accounts moderators may post as" (a bot, say). And, in words a moderator can act on,
 * why an account cannot start a discussion in the schedule's tags.
 */
class Authors
{
    /** @var list<int>|null */
    private ?array $allowed = null;

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly ExtensionManager $extensions,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /** @return Collection<int, User> the admin's accounts, in one query */
    public function accounts(): Collection
    {
        $names = $this->names();
        if ($names === []) {
            return new Collection();
        }

        $ids = array_map('intval', array_filter($names, 'ctype_digit'));
        $usernames = array_values(array_filter($names, fn (string $name): bool => ! ctype_digit($name)));

        return User::query()
            ->where(fn ($query) => $query->whereIn('id', $ids)->orWhereIn('username', $usernames))
            ->orderBy('username')
            ->get();
    }

    /** May a schedule owned by $ownerId post as $authorId? */
    public function allows(?int $ownerId, int $authorId): bool
    {
        if ($ownerId !== null && $ownerId === $authorId) {
            return true;
        }

        $this->allowed ??= array_values(array_map(fn (User $user): int => (int) $user->id, $this->accounts()->all()));

        return in_array($authorId, $this->allowed, true);
    }

    /**
     * Why $author cannot start a discussion in these tags; null when it can.
     *
     * @param list<int> $tagIds
     */
    public function problem(User $author, array $tagIds): ?string
    {
        $account = ['name' => $author->display_name];

        if (! $author->can('startDiscussion')) {
            return $this->translator->trans('ernestdefoe-almanac.api.author_cannot_start', $account);
        }

        if (! $this->extensions->isEnabled('flarum-tags')) {
            return null;
        }

        if ($tagIds === []) {
            return $author->hasPermission('bypassTagCounts') ? null : $this->translator->trans('ernestdefoe-almanac.api.needs_tag');
        }

        $tags = Tag::query()->whereIn('id', $tagIds)->get();
        if ($tags->count() !== count(array_unique($tagIds))) {
            return $this->translator->trans('ernestdefoe-almanac.api.tag_missing');
        }

        // A restricted tag must be visible to the account as well, or core answers 404.
        $refused = $tags->reject(fn (Tag $tag): bool => $author->can('viewForum', $tag) && $author->can('startDiscussion', $tag));

        return $refused->isEmpty() ? null : $this->translator->trans(
            'ernestdefoe-almanac.api.author_cannot_start_in_tags',
            $account + ['tags' => $refused->pluck('name')->implode(', ')]
        );
    }

    /** @return list<string> */
    private function names(): array
    {
        $raw = $this->settings->get('ernestdefoe-almanac.authors');

        $parts = preg_split('/[\s,]+/', is_string($raw) ? $raw : '');

        return array_values(array_unique(array_filter(is_array($parts) ? $parts : [], fn (string $part): bool => $part !== '')));
    }
}
