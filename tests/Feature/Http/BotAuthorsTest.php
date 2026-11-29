<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\Http;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\PostId;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * Posts and discussion rows tell which authors are bots (forum#170), so the page draws the «Bot» label
 * next to them; a bot never has a card.
 */
final class BotAuthorsTest extends ModuleTestCase
{
    use BuildsForumContent;
    use UsesUtcStorage;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    private Category $general;

    private UserModel $ana;

    private string $botId;

    private Discussion $botDiscussion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->general = $this->aCategoryFor(CategoryAudience::everyone(), 'general');
        $this->ana = UserModel::factory()->create(['display_name' => 'Ana']);
        // The forum's own account is the bot forum.publisher
        $this->botId = strtolower(app(SystemAccountInterface::class)->id());

        // Ana's discussion first; the bot's one, newer, comes first in the list
        $this->aDiscussion($this->general, '2026-11-10 18:00:00', strtolower($this->ana->id), title: 'Mesa de Ana');
        [$this->botDiscussion] = $this->aDiscussion($this->general, '2026-11-12 09:00:00', $this->botId, title: 'Nueva mesa publicada');
    }

    public function test_the_bots_posts_are_marked_and_have_no_card(): void
    {
        app(ForumWriter::class)->reply($this->botDiscussion->id(), PostId::generate(), strtolower($this->ana->id), self::aBody('Me apunto'), new DateTimeImmutable('2026-11-12 10:00:00'), false);

        $this->actingAs($this->ana)->get($this->url($this->botDiscussion))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('posts.0.authorId', $this->botId)
                ->where('posts.0.authorIsBot', true)
                ->where('posts.0.authorCardUrl', null)
                ->where('posts.1.authorIsBot', false)
                ->where('posts.1.authorCardUrl', fn (?string $url): bool => $url !== null)
                ->etc());
    }

    public function test_the_list_marks_a_bot_that_started_or_last_wrote_in_a_discussion(): void
    {
        $this->actingAs($this->ana)->get('/foro/c/general')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('discussions.items.0.title', 'Nueva mesa publicada')
                ->where('discussions.items.0.authorIsBot', true)
                ->where('discussions.items.0.lastPost.authorIsBot', true)
                ->where('discussions.items.1.title', 'Mesa de Ana')
                ->where('discussions.items.1.authorIsBot', false)
                ->where('discussions.items.1.lastPost.authorIsBot', false)
                ->etc());
    }

    public function test_a_person_answering_the_bot_is_no_bot_in_the_list(): void
    {
        app(ForumWriter::class)->reply($this->botDiscussion->id(), PostId::generate(), strtolower($this->ana->id), self::aBody('Me apunto'), new DateTimeImmutable('2026-11-12 10:00:00'), false);

        $this->actingAs($this->ana)->get('/foro/c/general')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('discussions.items.0.authorIsBot', true)
                ->where('discussions.items.0.lastPost.authorName', 'Ana')
                ->where('discussions.items.0.lastPost.authorIsBot', false)
                ->etc());
    }

    public function test_the_category_card_marks_a_last_post_the_bot_wrote(): void
    {
        $this->actingAs($this->ana)->get('/foro')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories.0.lastPost.discussionTitle', 'Nueva mesa publicada')
                ->where('categories.0.lastPost.authorIsBot', true)
                ->etc());

        app(ForumWriter::class)->reply($this->botDiscussion->id(), PostId::generate(), strtolower($this->ana->id), self::aBody('Me apunto'), new DateTimeImmutable('2026-11-12 10:00:00'), false);

        $this->actingAs($this->ana)->get('/foro')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories.0.lastPost.authorName', 'Ana')
                ->where('categories.0.lastPost.authorIsBot', false)
                ->etc());
    }

    private function url(Discussion $discussion): string
    {
        return '/foro/t/'.(int) $discussion->number().'-'.str($discussion->title()->value)->slug();
    }
}
