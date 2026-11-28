<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Services;

use App\Application\Bots\Services\BotsInterface;
use App\Application\Services\SettingsServiceInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Infrastructure\Bots\ForumPublisherBot;

/**
 * The account the forum writes with: the core's bot `forum.publisher`.
 *
 * - The core keeps the account (no roles, no profile, no sign-in, hidden from people's queries) and
 *   names it after the site.
 * - Sites that had the forum's own system account before bots existed adopt it, so its posts keep
 *   their author: the id kept in the settings is offered to the core, which only takes an account
 *   that could never have belonged to a person.
 * - The setting stays written with the bot's id (uninstalling forgets it).
 */
final readonly class EloquentSystemAccount implements SystemAccountInterface
{
    public const string SETTING = 'forum_system_account_id';

    public function __construct(
        private SettingsServiceInterface $settings,
        private BotsInterface $bots,
    ) {}

    public function id(): string
    {
        $stored = $this->settings->get(self::SETTING);

        if (is_string($stored) && Str::isUuid($stored) && ! $this->bots->isBot($stored)) {
            // On a refusal the bot is created fresh below and the account is left as it was
            if (! $this->bots->adopt(ForumPublisherBot::KEY, $stored)) {
                Log::warning('[Forum] The stored system account could not become the forum\'s bot; a new bot is used.', ['user_id' => $stored]);
            }
        }

        $id = $this->bots->id(ForumPublisherBot::KEY);

        if (! is_string($stored) || strtolower($stored) !== $id) {
            $this->settings->set(self::SETTING, $id);
        }

        return $id;
    }

    public function isSystemAccount(?string $accountId): bool
    {
        // Read from the (cached) setting, never the database: callers ask once per author on every page.
        // id() keeps it equal to the bot's id; before the first id() it is still the forum's own account.
        $stored = $this->settings->get(self::SETTING);

        return $accountId !== null && is_string($stored) && $stored !== '' && strtolower($accountId) === strtolower($stored);
    }
}
