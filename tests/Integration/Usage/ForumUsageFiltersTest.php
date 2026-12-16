<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Usage;

use Tests\Support\Analytics\UsageFilterTestCase;

/**
 * The filters the forum's pages declare (core#944): what the browser may say was applied.
 * Categories are administrators' data and some are private, so no list ever names one.
 */
final class ForumUsageFiltersTest extends UsageFilterTestCase
{
    protected ?string $moduleName = 'forum';

    public function test_the_index_and_a_category_declare_what_they_filter_by(): void
    {
        foreach (['Forum/Index', 'Forum/Category'] as $page) {
            $this->assertUsageFilters($page, ['show' => ['unread', 'following'], 'topic' => null, 'q' => null, 'category' => null]);
        }
    }

    public function test_the_search_declares_its_text_and_category_as_open_filters(): void
    {
        $this->assertUsageFilters('Forum/Search', ['q' => null, 'category' => null]);
    }
}
