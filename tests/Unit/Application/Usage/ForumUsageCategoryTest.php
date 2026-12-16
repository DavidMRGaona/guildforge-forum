<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Unit\Application\Usage;

use Modules\Forum\Application\Usage\ForumUsageCategory;
use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Enums\SystemCategory;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Domain\ValueObjects\CategoryId;
use Modules\Forum\Domain\ValueObjects\CategorySlug;
use Modules\Forum\Domain\ValueObjects\CategorySubject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The only thing about a category that leaves as a usage property: a system category's key, or
 * «other», or «private». Never a slug, a name or an id, which are the administrators' data.
 */
final class ForumUsageCategoryTest extends TestCase
{
    /**
     * @return array<string, array{SystemCategory, string}>
     */
    public static function systemCategories(): array
    {
        return [
            'game tables' => [SystemCategory::GameTables, 'game-tables'],
            'campaigns' => [SystemCategory::Campaigns, 'campaigns'],
            'events' => [SystemCategory::Events, 'events'],
        ];
    }

    #[DataProvider('systemCategories')]
    public function test_a_system_category_is_named_by_its_key(SystemCategory $key, string $expected): void
    {
        $category = Category::system(CategoryId::generate(), $key, 'Un nombre', new CategorySlug('un-slug'), 1);

        $this->assertSame($expected, ForumUsageCategory::of($category));
    }

    public function test_any_other_public_category_is_other_whatever_its_name(): void
    {
        $category = new Category(CategoryId::generate(), 'Taberna', new CategorySlug('taberna'));

        $this->assertSame('other', ForumUsageCategory::of($category));
    }

    public function test_a_category_not_everybody_reads_is_private(): void
    {
        $signedIn = new Category(CategoryId::generate(), 'Socios', new CategorySlug('socios'), viewAudience: CategoryAudience::signedIn());
        $members = new Category(CategoryId::generate(), 'Junta', new CategorySlug('junta'), viewAudience: CategoryAudience::associationMembers());

        $this->assertSame('private', ForumUsageCategory::of($signedIn));
        $this->assertSame('private', ForumUsageCategory::of($members));
    }

    public function test_a_system_category_that_became_private_is_still_private(): void
    {
        $category = Category::system(CategoryId::generate(), SystemCategory::Campaigns, 'Campañas', new CategorySlug('campanas'), 1);
        $category->changeAccess(CategoryAudience::signedIn(), CategoryAudience::signedIn(), $category->moderators());

        $this->assertSame('private', ForumUsageCategory::of($category));
    }

    public function test_a_roles_audience_is_private(): void
    {
        $category = new Category(CategoryId::generate(), 'Mods', new CategorySlug('mods'), viewAudience: CategoryAudience::roles(['11111111-1111-4111-8111-111111111111']));

        $this->assertSame('private', ForumUsageCategory::of($category));
    }

    public function test_a_roster_audience_on_a_subject_is_private(): void
    {
        $subject = new CategorySubject('campaign', 'a1b2c3d4-0000-4000-8000-000000000001');
        $roster = new Category(CategoryId::generate(), 'Espacio', new CategorySlug('espacio'), viewAudience: CategoryAudience::roster(), subject: $subject);
        $leaders = new Category(CategoryId::generate(), 'Dirección', new CategorySlug('direccion'), viewAudience: CategoryAudience::rosterLeaders(), subject: $subject);

        $this->assertSame('private', ForumUsageCategory::of($roster));
        $this->assertSame('private', ForumUsageCategory::of($leaders));
    }

    public function test_a_category_tied_to_a_subject_is_private_even_when_everybody_reads_it(): void
    {
        $subject = new CategorySubject('campaign', 'a1b2c3d4-0000-4000-8000-000000000001');
        $category = new Category(CategoryId::generate(), 'Pública', new CategorySlug('publica'), viewAudience: CategoryAudience::everyone(), subject: $subject);

        $this->assertSame('private', ForumUsageCategory::of($category));
    }
}
