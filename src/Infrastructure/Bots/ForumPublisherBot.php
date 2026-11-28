<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Bots;

use App\Application\Bots\Contracts\BotInterface;

/**
 * The account the forum writes with when it speaks for the site: discussions of publications and their notices.
 */
final class ForumPublisherBot implements BotInterface
{
    public const string KEY = 'forum.publisher';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('forum::messages.bots.publisher');
    }

    public function description(): string
    {
        return __('forum::messages.bots.publisher_description');
    }

    public function name(): ?string
    {
        // The site's name
        return null;
    }
}
