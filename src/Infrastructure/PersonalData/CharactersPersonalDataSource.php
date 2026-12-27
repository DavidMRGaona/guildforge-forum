<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\Media\Services\MediaFileReleaserInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Forum\Application\Contracts\CharacterPortraitStorageInterface;
use Modules\Forum\Domain\Entities\Character;
use Modules\Forum\Domain\Enums\PostStatus;
use Modules\Forum\Domain\Repositories\CharacterRepositoryInterface;
use Modules\Forum\Domain\ValueObjects\CharacterId;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\PostModel;

/**
 * The person's characters. The ones their posts speak as keep their name, so the conversation still
 * reads, without description or portrait and retired by moderation for good. The rest are deleted.
 */
final class CharactersPersonalDataSource extends AccountPersonalDataSource
{
    public const string KEY = 'forum.characters';

    public function __construct(
        private readonly CharacterRepositoryInterface $characters,
        private readonly CharacterPortraitStorageInterface $portraits,
        private readonly MediaFileReleaserInterface $files,
        private readonly ErasedPeople $people,
        private readonly PersonalDataText $text,
    ) {}

    /** What a character called as its owner is left with */
    public static function unnamed(): string
    {
        return __('forum::personal_data.characters.unnamed');
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('forum::personal_data.characters.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('forum::personal_data.characters.category'),
            __('forum::personal_data.characters.purpose'),
            PersonalDataLegalBasis::Contract,
        )];
    }

    public function accountsLeftBehind(): array
    {
        return array_values(array_filter(DB::table('forum_characters as characters')
            ->join('users', 'users.id', '=', 'characters.owner_id')
            ->whereNotNull('users.anonymized_at')
            ->whereNull('users.bot_key')
            ->where(static fn ($left) => $left
                ->whereNotNull('characters.description')
                ->orWhereNotNull('characters.portrait_path')
                ->orWhere('characters.retirement_locked', false)
                ->orWhere(static fn ($unused) => $unused
                    ->whereNotExists(static fn ($posts) => $posts->selectRaw('1')->from('forum_posts')->whereColumn('forum_posts.character_id', 'characters.id'))
                    ->whereNotExists(static fn ($versions) => $versions->selectRaw('1')->from('forum_post_revisions')->whereColumn('forum_post_revisions.character_id', 'characters.id'))))
            ->distinct()
            ->pluck('characters.owner_id')
            ->all(), is_string(...)));
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $field = static fn (string $name): string => __('forum::personal_data.characters.fields.'.$name);
        $data = [];
        $records = [];
        foreach ($this->characters->ownedBy($userId) as $character) {
            $portrait = $character->portraitPath() === null ? null : $this->portraits->url($character->portraitPath());
            $data[] = [
                'name' => $character->name(),
                'description' => $character->description(),
                'portrait' => $portrait,
                'created_at' => $this->text->iso($character->createdAt()),
                'retired_at' => $this->text->iso($character->retiredAt()),
            ];
            $records[] = new PersonalDataRecordDTO(__('forum::personal_data.characters.record', ['name' => $character->name()]), [
                $field('description') => $this->text->text($character->description()),
                $field('portrait') => $this->text->text($portrait),
                $field('created_at') => $this->text->when($character->createdAt()),
                $field('retired_at') => $this->text->when($character->retiredAt()),
            ]);
        }

        return $data === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO(['characters' => $data], $records);
    }

    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        $person = $this->people->find($userId);
        $ids = array_map(static fn (Character $character): CharacterId => $character->id(), $this->characters->ownedBy($userId));
        usort($ids, static fn (CharacterId $a, CharacterId $b): int => $a->value <=> $b->value);
        $speaking = $this->speakingOnceErased($ids);
        $kept = false;

        foreach ($ids as $id) {
            $character = $this->characters->findForUpdate($id);
            $portrait = $character->portraitPath();

            if (isset($speaking[$id->value])) {
                $this->close($character, $person);
                $kept = true;
            } else {
                $this->characters->delete($id);
            }

            if ($portrait !== null) {
                $this->files->release($portrait);
            }
        }

        return $kept ? PersonalDataErasureDTO::anonymized() : PersonalDataErasureDTO::erased();
    }

    /**
     * The characters some post is left with once everything of the person is erased. This source runs before
     * the one of the posts, which takes away the ones awaiting approval and every earlier version.
     *
     * @param  list<CharacterId>  $ids
     * @return array<string, true>
     */
    private function speakingOnceErased(array $ids): array
    {
        $speaking = PostModel::query()
            ->whereIn('character_id', array_map(static fn (CharacterId $id): string => $id->value, $ids))
            ->where('status', '!=', PostStatus::Pending->value)
            ->distinct()
            ->pluck('character_id')
            ->all();

        return array_fill_keys(array_filter($speaking, is_string(...)), true);
    }

    private function close(Character $character, ErasedPerson $person): void
    {
        $now = CarbonImmutable::now();
        $character->stripPersonalDetails($now);
        if ($person->isCalled($character->name())) {
            $character->change(self::unnamed(), null, $character->categoryId(), $now);
        }
        if (! $character->isRetired() || ! $character->isRetirementLocked()) {
            $character->retire($now, byModeration: true);
        }

        $this->characters->save($character);
    }
}
