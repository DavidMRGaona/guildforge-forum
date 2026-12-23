<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Mail;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Modules\Forum\Application\Services\ForumMailSubjects;
use Modules\Forum\Infrastructure\PersonalData\PlaceNames;

/**
 * What the categories and campaign spaces somebody muted are called now (core#1229), for whoever may
 * read them. Muted discussions need no source: their activity source describes every one the person
 * reads.
 */
final readonly class CategoryMailSubjectTitleSource implements MailSubjectTitleSourceInterface
{
    public function __construct(
        private PlaceNames $places,
    ) {}

    public function type(): string
    {
        return ForumMailSubjects::CATEGORY;
    }

    public function titles(array $ids, Authenticatable $account): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));

        if ($ids === [] || ! $account instanceof UserModel) {
            return [];
        }

        return array_filter($this->places->categories($account->id, $ids), static fn (?string $name): bool => $name !== null);
    }
}
