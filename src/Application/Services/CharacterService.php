<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Services;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\AccountHoldsInterface;
use Modules\Forum\Application\DTOs\CharacterInputDTO;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Character;
use Modules\Forum\Domain\Enums\ModerationAction;
use Modules\Forum\Domain\Exceptions\CharacterNotFoundException;
use Modules\Forum\Domain\Exceptions\ForumActionDeniedException;
use Modules\Forum\Domain\Exceptions\InvalidCharacterException;
use Modules\Forum\Domain\Repositories\CharacterRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\CharacterId;

/**
 * What people do with characters: their owner creates, changes, retires, brings back and
 * deletes them (one with posts is retired instead); moderators change, retire, bring back and
 * delete any they moderate; what moderation does goes to the moderation log, with the
 * character's name. A character the person may neither own nor moderate answers as if it did
 * not exist. Who may do what is CharacterRules'.
 */
final readonly class CharacterService
{
    /** Characters one account may have, retired ones included */
    public const int MAX_PER_ACCOUNT = 30;

    public function __construct(
        private CharacterRepositoryInterface $characters,
        private CharacterRules $rules,
        private CharacterPortraitUploader $portraits,
        private ModerationLogger $logger,
        private AccountHoldsInterface $holds,
        private AccountDirectoryInterface $accounts,
    ) {}

    /**
     * The person's characters, retired ones included, by name.
     *
     * @return list<Character>
     */
    public function ownedBy(Authenticatable $owner): array
    {
        return $this->characters->ownedBy((string) ForumBrowser::accountId($owner));
    }

    /**
     * @throws ForumActionDeniedException when characters are off for the person
     * @throws InvalidCharacterException
     */
    public function create(Authenticatable $owner, CharacterInputDTO $input): Character
    {
        if (! $this->rules->mayHaveCharacters($owner)) {
            throw ForumActionDeniedException::because('have characters');
        }

        $ownerId = (string) ForumBrowser::accountId($owner);
        if ($this->characters->countOwnedBy($ownerId) >= self::MAX_PER_ACCOUNT) {
            throw InvalidCharacterException::because(InvalidCharacterException::TOO_MANY, 'name', 'Too many characters for one account.');
        }

        $now = CarbonImmutable::now();
        $character = Character::create(CharacterId::generate(), $ownerId, $input->name, $input->description, $this->bindableCategory($owner, $input->categoryId, null), $now);
        if ($input->portrait !== null) {
            $character->changePortrait($this->portraits->upload($input->portrait), $now);
        }

        $this->characters->save($character);

        return $character;
    }

    /**
     * The shared characters of a campaign space, retired ones included, by name: for whoever
     * directs the campaign and whoever moderates the space.
     *
     * @return list<Character>
     *
     * @throws ForumActionDeniedException unless the person directs or moderates the space
     */
    public function sharedIn(Authenticatable $actor, Category $space): array
    {
        if (! $this->rules->mayManageSharedIn($actor, $space)) {
            throw ForumActionDeniedException::because('manage the shared characters of this space');
        }

        return $this->characters->sharedIn($space->id());
    }

    /**
     * A shared character of the campaign space, for whoever directs the campaign.
     *
     * @throws ForumActionDeniedException unless the person directs the campaign and characters are on for them
     * @throws InvalidCharacterException
     */
    public function createShared(Authenticatable $director, Category $space, CharacterInputDTO $input): Character
    {
        if (! $this->rules->mayShareIn($director, $space)) {
            throw ForumActionDeniedException::because('share characters in this space');
        }

        if ($this->characters->countSharedIn($space->id()) >= CharacterRules::MAX_SHARED_PER_SPACE) {
            throw InvalidCharacterException::because(InvalidCharacterException::TOO_MANY, 'name', 'Too many shared characters for one space.');
        }

        $now = CarbonImmutable::now();
        $character = Character::createNpc(CharacterId::generate(), $input->name, $input->description, $space->id(), $now);
        if ($input->portrait !== null) {
            $character->changePortrait($this->portraits->upload($input->portrait), $now);
        }

        $this->characters->save($character);

        return $character;
    }

    /**
     * Its owner changes all of it; a moderator its name, description and portrait (the category
     * it is tied to stays).
     *
     * @throws CharacterNotFoundException
     * @throws ForumActionDeniedException when its owner may no longer have characters
     * @throws InvalidCharacterException also for another name, a description or a portrait once its owner's account is erased
     */
    public function update(Authenticatable $actor, string $id, CharacterInputDTO $input): Character
    {
        $character = $this->manageable($actor, $id);
        $owner = $this->rules->owns($actor, $character);
        if ($owner && ! $this->rules->mayHaveCharacters($actor) && ! $this->rules->moderates($actor, $character)) {
            throw ForumActionDeniedException::because('change characters');
        }

        $categoryId = $owner ? $this->bindableCategory($actor, $input->categoryId, $character->categoryId()) : $character->categoryId();
        $now = CarbonImmutable::now();
        // Before anything is uploaded, and again under the lock
        if ($this->accounts->anonymizedAmong(array_filter([$character->ownerId()])) !== []) {
            $this->assertGivesNothingBack($character, $input);
        }
        $portrait = $input->portrait === null ? null : $this->portraits->upload($input->portrait);

        return $this->changeLogged($actor, $character->id(), ModerationAction::CharacterEdited, function (Character $character, bool $ownerErased) use ($input, $categoryId, $portrait, $now): void {
            if ($ownerErased) {
                $this->assertGivesNothingBack($character, $input);
            }
            $character->change($input->name, $ownerErased ? null : $input->description, $categoryId, $now);

            if ($portrait !== null) {
                $character->changePortrait($portrait, $now);
            } elseif ($input->removePortrait) {
                $character->changePortrait(null, $now);
            }
        });
    }

    /**
     * Of an erased account only the name it was left with stays: a form opened before gives nothing back,
     * and is told so rather than logged as an edit that was not. Taking the description or the portrait away is allowed.
     *
     * @throws InvalidCharacterException
     */
    private function assertGivesNothingBack(Character $character, CharacterInputDTO $input): void
    {
        $field = match (true) {
            trim($input->name) !== $character->name() => 'name',
            ! in_array(trim((string) $input->description), ['', trim((string) $character->description())], true) => 'description',
            $input->portrait !== null => 'portrait',
            default => null,
        };
        if ($field !== null) {
            throw InvalidCharacterException::because(InvalidCharacterException::NAME_CHANGED, $field, 'The character of an erased account stays as it was left.');
        }
    }

    /**
     * Nobody writes as it any more. Retired by a moderator (not its owner), its owner cannot
     * bring it back.
     *
     * @throws CharacterNotFoundException
     * @throws InvalidCharacterException when it is retired already
     */
    public function retire(Authenticatable $actor, string $id): Character
    {
        $character = $this->manageable($actor, $id);
        // Retired by someone who does not direct its campaign, a shared one stays retired for the directors
        $byModeration = $character->isNpc() ? ! $this->rules->leads($actor, $character) : ! $this->rules->owns($actor, $character);

        return $this->changeLogged($actor, $character->id(), ModerationAction::CharacterRetired, static fn (Character $character) => $character->retire(CarbonImmutable::now(), $byModeration));
    }

    /**
     * @throws CharacterNotFoundException
     * @throws ForumActionDeniedException when its owner may no longer have characters
     * @throws InvalidCharacterException unless it is retired, or when moderation retired it and its owner asks
     */
    public function restore(Authenticatable $actor, string $id): Character
    {
        $character = $this->manageable($actor, $id);
        $moderates = $character->isNpc() ? ! $this->rules->leads($actor, $character) : $this->rules->moderates($actor, $character);
        if ($this->rules->owns($actor, $character) && ! $moderates && ! $this->rules->mayHaveCharacters($actor)) {
            throw ForumActionDeniedException::because('bring characters back');
        }

        return $this->changeLogged($actor, $character->id(), ModerationAction::CharacterRestored, static fn (Character $character) => $character->restore(CarbonImmutable::now(), $moderates));
    }

    /**
     * Its owner deletes it only while no post speaks as it (otherwise it is retired); a
     * moderator deletes any. Its posts then name their writer by the public name only, or say
     * the character was deleted (forum#139).
     *
     * @throws CharacterNotFoundException
     * @throws InvalidCharacterException when its owner deletes one with posts
     */
    public function delete(Authenticatable $actor, string $id): void
    {
        $character = $this->manageable($actor, $id);
        $hasPosts = $this->characters->hasPosts($character->id());
        // A shared one with posts is never deleted: its posts would show who wrote them
        if (($character->isNpc() || ! $this->rules->moderates($actor, $character)) && $hasPosts) {
            throw InvalidCharacterException::because(InvalidCharacterException::HAS_POSTS, 'character', "Character {$id} has posts: it is retired instead.");
        }

        DB::transaction(function () use ($actor, $character, $hasPosts): void {
            $this->holds->hold([$character->ownerId()]);
            // As it is under the lock: the log copies its name, which an erasure may have taken away since
            $character = $this->characters->findForUpdate($character->id());
            $this->characters->delete($character->id());
            $this->logIfModeration($actor, $character, ModerationAction::CharacterDeleted, ['had_posts' => $hasPosts]);
        });
    }

    /**
     * Changes the character as it is under the lock, its owner's account held first, so what an
     * erasure took away since it was read is not written back (forum#184). When moderation changed
     * it (not its owner), what was done is logged in the same transaction.
     *
     * @param  Closure(Character, bool): void  $change  the character, and whether its owner was erased
     *
     * @throws CharacterNotFoundException when it was deleted meanwhile
     */
    private function changeLogged(Authenticatable $actor, CharacterId $id, ModerationAction $action, Closure $change): Character
    {
        return DB::transaction(function () use ($actor, $id, $action, $change): Character {
            $ownerErased = $this->holds->hold([$this->characters->findOrFail($id)->ownerId()]) !== [];
            $character = $this->characters->findForUpdate($id);
            $change($character, $ownerErased);

            $this->characters->save($character);
            $this->logIfModeration($actor, $character, $action);

            return $character;
        });
    }

    /**
     * @param  array<string, string|int|bool|null>  $details
     */
    private function logIfModeration(Authenticatable $actor, Character $character, ModerationAction $action, array $details = []): void
    {
        // What the directors do with their shared characters is theirs, not moderation's; whoever
        // moderates without directing the campaign is logged, with its space instead of an owner
        if ($this->rules->owns($actor, $character) || $this->rules->leads($actor, $character)) {
            return;
        }

        $this->logger->recordForAccount($action, $actor, $character->ownerId(), details: [
            'character_id' => $character->id()->value,
            'character_name' => $character->name(),
            ...$details,
        ], categoryId: $character->categoryId()?->value);
    }

    /**
     * Whether a post or more speak as it (deleting it then retires it, for its owner).
     *
     * @throws CharacterNotFoundException
     */
    public function hasPosts(Authenticatable $actor, string $id): bool
    {
        return $this->characters->hasPosts($this->manageable($actor, $id)->id());
    }

    /**
     * Which of the characters any post speaks as (their owner retires them instead of deleting).
     *
     * @param  list<Character>  $characters
     * @return list<string> their ids
     */
    public function idsWithPosts(array $characters): array
    {
        return $this->characters->idsWithPosts(array_map(static fn (Character $character): CharacterId => $character->id(), $characters));
    }

    /**
     * A character the person owns or moderates.
     *
     * @throws CharacterNotFoundException
     */
    public function manageable(Authenticatable $actor, string $id): Character
    {
        $character = Str::isUuid($id) ? $this->characters->find(CharacterId::fromString(strtolower($id))) : null;
        if (! $character instanceof Character || (! $this->rules->owns($actor, $character) && ! $this->rules->moderates($actor, $character))) {
            throw CharacterNotFoundException::withId($id);
        }

        return $character;
    }

    /**
     * The category to tie it to: none, the one it already has, or one the owner may write in.
     *
     * @throws InvalidCharacterException
     */
    private function bindableCategory(Authenticatable $owner, ?string $wanted, ?CategoryId $current): ?CategoryId
    {
        if ($wanted === null || $wanted === '') {
            return null;
        }

        $wanted = strtolower($wanted);
        if ($current instanceof CategoryId && $current->value === $wanted) {
            return $current;
        }

        foreach ($this->rules->bindableCategories($owner) as $category) {
            if ($category->id()->value === $wanted) {
                return $category->id();
            }
        }

        throw InvalidCharacterException::because(InvalidCharacterException::CATEGORY, 'category', "Category {$wanted} cannot hold characters of this account.");
    }

    /**
     * The categories a character of the person may be tied to.
     *
     * @return list<Category>
     */
    public function bindableCategories(Authenticatable $owner): array
    {
        return $this->rules->bindableCategories($owner);
    }
}
