<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\Notifications;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Str;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Infrastructure\Mail\CategoryMailSubjectTitleSource;
use Modules\Forum\Infrastructure\Persistence\Eloquent\Models\CategoryModel;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Tests\Support\Mail\MailSubjectTitleSourceTestCase;

/**
 * What a muted category is called now (core#1229): the contract's checks, and who reads it.
 */
final class CategoryMailSubjectTitleSourceTest extends MailSubjectTitleSourceTestCase
{
    use BuildsForumContent;

    protected ?string $moduleName = 'forum';

    protected function mailSubjectTitleSource(): MailSubjectTitleSourceInterface
    {
        return $this->app->make(CategoryMailSubjectTitleSource::class);
    }

    protected function createTitledSubject(UserModel $account): string
    {
        return $this->categoryFor(CategoryAudience::signedIn());
    }

    protected function createTitledSubjectHiddenFrom(UserModel $account): string
    {
        return $this->categoryFor(CategoryAudience::associationMembers());
    }

    protected function changeSubjectTitle(string $id): string
    {
        CategoryModel::query()->findOrFail($id)->update(['name' => 'Charla libre']);

        return 'Charla libre';
    }

    public function test_a_subcategory_needs_reading_its_parent(): void
    {
        $user = UserModel::factory()->create();
        $open = $this->aCategoryFor(CategoryAudience::signedIn(), 'abierta');
        $closed = $this->aCategoryFor(CategoryAudience::associationMembers(), 'cerrada');

        $shown = $this->aCategoryFor(CategoryAudience::signedIn(), 'dentro-de-abierta', parent: $open);
        $hidden = $this->aCategoryFor(CategoryAudience::signedIn(), 'dentro-de-cerrada', parent: $closed);

        $this->assertSame($shown->name(), $this->mailSubjectTitleFor($user, $shown->id()->value));
        $this->assertNull($this->mailSubjectTitleFor($user, $hidden->id()->value));
    }

    public function test_whoever_moderates_the_forum_reads_any(): void
    {
        $id = $this->categoryFor(CategoryAudience::associationMembers());

        $this->assertNotNull($this->mailSubjectTitleFor($this->anAccount('forum:forum.moderate'), $id));
    }

    private function categoryFor(CategoryAudience $audience): string
    {
        return $this->aCategoryFor($audience, 'categoria-'.Str::lower(Str::random(8)))->id()->value;
    }
}
