<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Feature\Filament;

use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Modules\Forum\Domain\ValueObjects\CategoryAudience;
use Modules\Forum\Filament\Resources\CategoryResource;
use Modules\Forum\Tests\Support\BuildsForumContent;
use Tests\Support\Filament\AdminPanel;
use Tests\Support\Filament\AssertsGlobalSearchConvention;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The panel search (Cmd/Ctrl+K) finds forum categories by name, with their parent category as
 * the detail (forum#181).
 */
final class PanelSearchTest extends ModuleTestCase
{
    use AssertsGlobalSearchConvention;
    use BuildsForumContent;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([CategoryResource::class]);
        $this->actingAs($this->anAccount('forum:categories.manage'));
    }

    public function test_every_resource_says_how_the_panel_search_finds_it(): void
    {
        $this->assertPanelResourcesDeclareGlobalSearch('Modules\\Forum\\');
    }

    public function test_a_category_is_found_by_its_name_with_its_parent(): void
    {
        $parent = $this->aCategoryFor(CategoryAudience::everyone(), 'juegos-de-mesa');
        $child = $this->aCategoryFor(CategoryAudience::everyone(), 'estrategia', parent: $parent);

        $result = $this->only($this->search('estrategia'));

        $this->assertSame('Estrategia', $this->title($result));
        $this->assertSame([__('forum::messages.categories.fields.parent') => 'Juegos de mesa'], $result->details);
        $this->assertSame(CategoryResource::getUrl('edit', ['record' => $child->id()->value]), $result->url);
    }

    public function test_a_top_level_category_has_no_details(): void
    {
        $this->aCategoryFor(CategoryAudience::everyone(), 'juegos-de-mesa');

        $result = $this->only($this->search('mesa'));

        $this->assertSame([], $result->details);
    }

    public function test_nobody_without_the_categories_permission_finds_them(): void
    {
        $this->actingAs($this->anAccount('forum:forum.moderate'));
        $this->aCategoryFor(CategoryAudience::everyone(), 'juegos-de-mesa');

        $this->assertSame([], $this->group($this->search('mesa')));
    }

    /**
     * @return array<string, list<GlobalSearchResult>>
     */
    private function search(string $query): array
    {
        $provider = AdminPanel::get()->getGlobalSearchProvider();
        $this->assertNotNull($provider);
        $results = $provider->getResults($query);
        $this->assertNotNull($results);

        $groups = [];

        foreach ($results->getCategories() as $group => $groupResults) {
            $groups[(string) $group] = array_values(array_filter(
                $groupResults instanceof Collection ? $groupResults->all() : (array) $groupResults,
                static fn (mixed $result): bool => $result instanceof GlobalSearchResult,
            ));
        }

        return $groups;
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @return list<GlobalSearchResult>
     */
    private function group(array $results): array
    {
        return $results[mb_ucfirst(CategoryResource::getPluralModelLabel())] ?? [];
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     */
    private function only(array $results): GlobalSearchResult
    {
        $group = $this->group($results);
        $this->assertCount(1, $group);

        return $group[0];
    }

    private function title(GlobalSearchResult $result): string
    {
        return $result->title instanceof Htmlable ? $result->title->toHtml() : $result->title;
    }
}
