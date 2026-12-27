<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\PeriodTotals;

use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use LogicException;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Application\Services\ForumModeration;
use Modules\Forum\Application\Services\ForumWriter;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Entities\Discussion;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Infrastructure\PeriodTotals\ForumPeriodTotalsSource;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Tests\Support\PeriodTotals\PeriodTotalsSourceTestCase;

/**
 * `forum.activity` keeps the core's period totals contract (core#1333). What it counts is written in
 * a category nobody signed in for the checks reads: a figure says nothing about it.
 */
final class ForumPeriodTotalsSourceTest extends PeriodTotalsSourceTestCase
{
    use BuildsForumContent;

    protected ?string $moduleName = 'forum';

    private ?Category $members = null;

    private ?Discussion $counted = null;

    private int $created = 0;

    protected function periodTotalsSource(): PeriodTotalsSourceInterface
    {
        return $this->app->make(ForumPeriodTotalsSource::class);
    }

    protected function createCountedInPeriodTotals(DateTimeImmutable $at): void
    {
        [$this->counted] = $this->aDiscussion($this->members(), $at->format(DATE_ATOM), $this->someone(), title: 'Cena de socios '.++$this->created);
    }

    protected function createUncountedInPeriodTotals(DateTimeImmutable $at): void
    {
        $when = $at->format(DATE_ATOM);
        $moderator = $this->anAccount('forum:forum.moderate');
        $moderation = app(ForumModeration::class);
        // Replies go in a discussion that counts: nothing else keeps them out
        $counted = $this->counted ?? throw new LogicException('The checks create what counts first.');

        $this->aReply($counted, $when, needsApproval: true, text: 'Pendiente');
        app(ForumWriter::class)->deletePostByAuthor($this->aReply($counted, $when, text: 'Borrado')->id(), $at);
        $moderation->hidePost($moderator, $this->aReply($counted, $when, text: 'Oculto')->id(), 'Spam');

        $this->aDiscussion($this->members(), $when, $this->someone(), needsApproval: true, title: 'Pendiente de aprobar');
        [$hidden] = $this->aDiscussion($this->members(), $when, $this->someone(), title: 'Tema oculto');
        $moderation->hide($moderator, $hidden->id(), 'Spam');
        [$deleted] = $this->aDiscussion($this->members(), $when, $this->someone(), title: 'Tema borrado');
        $moderation->delete($moderator, $deleted->id(), 'Spam');
        $this->aDiscussion($this->members(), $when, app(SystemAccountInterface::class)->id(), title: 'Tema del sitio');
    }

    private function members(): Category
    {
        return $this->members ??= $this->aCategoryFor(CategoryAudience::associationMembers(), 'socios');
    }

    private function someone(): string
    {
        return strtolower((string) UserModel::factory()->create()->id);
    }
}
