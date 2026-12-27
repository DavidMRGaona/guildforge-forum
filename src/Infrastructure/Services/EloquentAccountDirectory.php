<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Services;

use App\Application\Bots\Services\BotsInterface;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Auth\Authenticatable;
use Modules\Forum\Application\Contracts\AccountDirectoryInterface;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Domain\ValueObjects\AccountId;

/**
 * Accounts read from the core's users. Deactivated accounts are soft deleted; anonymized ones
 * keep a row with a generic name. The forum's system account is never mentionable.
 */
final readonly class EloquentAccountDirectory implements AccountDirectoryInterface
{
    public function __construct(
        private SystemAccountInterface $systemAccount,
        private BotsInterface $bots,
    ) {}

    public function active(string $accountId): ?Authenticatable
    {
        $id = AccountId::normalize($accountId);
        $user = $id === null ? null : UserModel::query()->find($id);

        return $user instanceof UserModel && $user->anonymized_at === null ? $user : null;
    }

    public function namesOf(array $accountIds): array
    {
        $ids = $this->valid($accountIds);
        if ($ids === []) {
            return [];
        }

        $names = [];
        $bots = [];
        foreach (UserModel::query()->withBots()->withTrashed()->whereKey($ids)->get(['id', 'name', 'display_name', 'anonymized_at', 'bot_key']) as $user) {
            $id = strtolower($user->id);
            if ($user->bot_key !== null) {
                // A bot's row name is its label: the core says what to call it
                $bots[] = $id;

                continue;
            }
            $names[$id] = $this->publicNameOf($user) ?? (string) __('forum::messages.no_public_name');
        }

        foreach ($this->bots->describe($bots) as $id => $bot) {
            $names[$id] = $bot->name;
        }

        return $names;
    }

    public function publicNamesOf(array $accountIds): array
    {
        $ids = $this->valid($accountIds);
        if ($ids === []) {
            return [];
        }

        $names = [];
        foreach (UserModel::query()->withTrashed()->whereKey($ids)->get(['id', 'name', 'display_name', 'anonymized_at']) as $user) {
            $name = $this->publicNameOf($user);
            if ($name !== null) {
                $names[strtolower($user->id)] = $name;
            }
        }

        return $names;
    }

    public function avatarsOf(array $accountIds): array
    {
        $ids = $this->valid($accountIds);
        if ($ids === []) {
            return [];
        }

        $avatars = [];
        $bots = [];
        foreach (UserModel::query()->withBots()->whereKey($ids)->whereNull('anonymized_at')->get(['id', 'avatar_public_id', 'bot_key']) as $user) {
            if ($user->bot_key !== null) {
                $bots[] = strtolower($user->id);

                continue;
            }
            $avatar = $user->avatar_public_id;
            if (is_string($avatar) && $avatar !== '') {
                $avatars[strtolower($user->id)] = $avatar;
            }
        }

        foreach ($this->bots->describe($bots) as $id => $bot) {
            if ($bot->avatarPublicId !== null && $bot->avatarPublicId !== '') {
                $avatars[$id] = $bot->avatarPublicId;
            }
        }

        return $avatars;
    }

    public function mentionable(array $accountIds): array
    {
        $ids = $this->valid($accountIds);
        if ($ids === []) {
            return [];
        }

        return array_values(array_filter(
            array_map(
                static fn (mixed $id): string => strtolower(is_scalar($id) ? (string) $id : ''),
                UserModel::query()->whereKey($ids)->whereNull('anonymized_at')->pluck('id')->all(),
            ),
            fn (string $id): bool => ! $this->systemAccount->isSystemAccount($id),
        ));
    }

    public function anonymizedAmong(array $accountIds): array
    {
        $ids = $this->valid($accountIds);
        if ($ids === []) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $id): string => strtolower(is_scalar($id) ? (string) $id : ''),
            UserModel::query()->withTrashed()->whereKey($ids)->whereNotNull('anonymized_at')->pluck('id')->all(),
        ));
    }

    public function withPublicName(array $accountIds): array
    {
        $ids = $this->valid($accountIds);
        if ($ids === []) {
            return [];
        }

        $named = [];
        foreach (UserModel::query()->whereKey($ids)->whereNull('anonymized_at')->get(['id', 'display_name']) as $user) {
            if (! PublicName::isMissing($user->display_name)) {
                $named[] = strtolower($user->id);
            }
        }

        return $named;
    }

    /**
     * Null without one, never the account name (forum#227). An anonymized account goes by the name the site
     * gave it, which is nobody's.
     */
    private function publicNameOf(UserModel $user): ?string
    {
        return match (true) {
            ! PublicName::isMissing($user->display_name) => (string) $user->display_name,
            $user->anonymized_at !== null => $user->name,
            default => null,
        };
    }

    /**
     * @param  list<string>  $accountIds
     * @return list<string>
     */
    private function valid(array $accountIds): array
    {
        // A malformed uuid would make PostgreSQL throw
        return array_values(array_unique(array_filter(array_map(AccountId::normalize(...), $accountIds), is_string(...))));
    }
}
