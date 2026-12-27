<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Modules\Forum\Application\Contracts\OwnNamesInterface;
use Modules\Forum\Application\DTOs\OwnNamesDTO;
use Modules\Forum\Domain\ValueObjects\AccountId;

/**
 * The same search as the erasure's, so what it would take out is what is declared.
 */
final readonly class OwnNames implements OwnNamesInterface
{
    public function __construct(
        private ErasedPeople $people,
    ) {}

    public function among(array $accountIds): OwnNamesDTO
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (?string $id): ?string => $id === null ? null : AccountId::normalize($id), $accountIds),
            is_string(...),
        )));
        $erased = [];
        $named = [];
        foreach ($ids === [] ? [] : UserModel::query()->withTrashed()->whereKey($ids)->get(['id', 'name', 'display_name', 'email', 'pending_email', 'anonymized_at']) as $user) {
            $id = strtolower($user->id);
            if ($user->anonymized_at !== null) {
                $erased[] = $id;

                continue;
            }

            $named[$id] = $this->finderOf($id, $user);
        }

        return new OwnNamesDTO($erased, $named);
    }

    /**
     * @return Closure(string $text, ?string $character): bool
     */
    private function finderOf(string $id, UserModel $user): Closure
    {
        // How somebody is looked for takes a while to work out: only when they are asked about
        $person = null;

        return function (string $text, ?string $character) use ($id, $user, &$person): bool {
            $person ??= $this->people->describe($id, $user);

            return $person->isKnown() && ($person->namedIn($text) !== [] || ($character !== null && $person->isCalled($character)));
        };
    }
}
