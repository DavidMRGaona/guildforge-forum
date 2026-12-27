<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * Who an account being erased is. The core renames the account after every source ran, so the forum
 * says itself which name takes the place of theirs.
 */
final readonly class ErasedPeople
{
    public function __construct(
        private SettingsServiceInterface $settings,
    ) {}

    public function find(string $userId): ErasedPerson
    {
        return $this->describe($userId, UserModel::query()->withTrashed()->find($userId));
    }

    /**
     * The same for an account already read.
     */
    public function describe(string $userId, ?UserModel $user): ErasedPerson
    {
        $name = $this->settings->get('anonymized_user_name', 'Anónimo');
        $anonymous = is_string($name) && trim($name) !== '' ? $name : 'Anónimo';

        // Once anonymized, what the account says of itself is nobody's
        if (! $user instanceof UserModel || $user->anonymized_at !== null) {
            $since = $user?->getRawOriginal('anonymized_at');

            return new ErasedPerson($userId, $anonymous, is_string($since) ? $since : null, [], null, null);
        }

        return new ErasedPerson($userId, $anonymous, null, $user->pending_email === null ? [$user->email] : [$user->email, $user->pending_email], $user->name, $user->display_name);
    }
}
