<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Services;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\ForumAccessInterface;
use Modules\Forum\Application\Contracts\MentionCandidatesInterface;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Modules\Forum\Tests\Support\FakeForumAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * A public name of nothing but spaces of any kind is none, as the core's PublicName::isMissing()
 * says: the forum never shows it, and never takes its owner for somebody with a name.
 */
final class BlankPublicNamesTest extends ModuleTestCase
{
    use BuildsForumContent;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankNames(): iterable
    {
        yield 'ordinary spaces' => ['   '];
        yield 'a no-break space' => ["\u{A0}"];
        yield 'spaces of several kinds' => ["\t\u{2003}\u{A0} \u{3000}"];
    }

    #[DataProvider('blankNames')]
    public function test_an_account_with_a_blank_public_name_is_said_to_have_none(string $blank): void
    {
        $account = UserModel::factory()->create(['name' => 'Ana Account', 'display_name' => $blank]);

        $this->assertSame([strtolower($account->id) => __('forum::messages.no_public_name')], app(AccountDirectoryInterface::class)->namesOf([$account->id]));
    }

    #[DataProvider('blankNames')]
    public function test_a_blank_public_name_is_not_among_the_public_names(string $blank): void
    {
        $account = UserModel::factory()->create(['name' => 'Ana Account', 'display_name' => $blank]);
        $named = UserModel::factory()->create(['name' => 'Luis Account', 'display_name' => "Luis\u{A0}Reader"]);
        $directory = app(AccountDirectoryInterface::class);

        $this->assertSame([strtolower($named->id) => "Luis\u{A0}Reader"], $directory->publicNamesOf([$account->id, $named->id]));
        $this->assertSame([strtolower($named->id)], $directory->withPublicName([$account->id, $named->id]));
    }

    public function test_an_anonymized_account_with_a_blank_public_name_keeps_its_generic_name(): void
    {
        $account = UserModel::factory()->create(['name' => 'Anónimo', 'display_name' => "\u{A0}", 'anonymized_at' => now()]);

        $this->assertSame([strtolower($account->id) => 'Anónimo'], app(AccountDirectoryInterface::class)->publicNamesOf([$account->id]));
    }

    public function test_nobody_with_a_blank_public_name_is_offered_in_mentions(): void
    {
        $access = new FakeForumAccess;
        $this->app->instance(ForumAccessInterface::class, $access);
        $blank = UserModel::factory()->create(['name' => 'Ana Account', 'display_name' => "\u{A0}\u{A0}"]);
        $named = UserModel::factory()->create(['name' => 'Luis Account', 'display_name' => "Luis\u{A0}Reader"]);
        $access->letRead($blank, $named);
        [$discussion] = $this->aDiscussion($this->aCategoryFor(CategoryAudience::everyone(), 'general'), authorId: $named->id);

        $found = app(MentionCandidatesInterface::class)->search($discussion, "\u{A0}", 10);

        $this->assertSame(["Luis\u{A0}Reader"], array_column($found, 'name'));
    }
}
