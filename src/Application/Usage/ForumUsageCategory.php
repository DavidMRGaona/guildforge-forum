<?php

declare(strict_types=1);

namespace Modules\Forum\Application\Usage;

use Modules\Forum\Domain\Entities\Category;
use Modules\Forum\Domain\Enums\SystemCategory;
use Modules\Forum\Domain\ValueObjects\CategorySubject;

/**
 * The only thing about a category that leaves as a usage property (core#943). Categories are
 * the administrators' data, so their names and slugs never go: a system category is told by its
 * fixed key, any other public one is «other», and one not everybody reads, whatever it holds, is
 * «private» (so its existence is not revealed either, not even by a system category that was
 * narrowed down).
 */
final class ForumUsageCategory
{
    public const string OTHER = 'other';

    public const string PRIVATE = 'private';

    /** The declared choices, in the catalogue's order */
    public const array VALUES = [
        'game-tables',
        'campaigns',
        'events',
        self::OTHER,
        self::PRIVATE,
    ];

    public static function of(Category $category): string
    {
        // A child is never wider than its parent (CategoryManager), so reading this one alone is
        // enough. A category tied to a subject (a campaign's space) is private whatever its rule
        if ($category->subject() instanceof CategorySubject || ! $category->viewAudience()->allowsGuests()) {
            return self::PRIVATE;
        }

        $key = $category->systemKey();

        return $key instanceof SystemCategory ? $key->value : self::OTHER;
    }
}
