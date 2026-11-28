<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Bots;

use App\Application\Bots\Services\BotsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Forum\Application\Contracts\SystemAccountInterface;
use Modules\Forum\Infrastructure\Bots\ForumPublisherBot;
use Modules\Forum\Infrastructure\Services\EloquentSystemAccount;
use Tests\Support\Modules\ModuleTestCase;

final class ForumPublisherBotTest extends ModuleTestCase
{
    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    public function test_the_legacy_system_account_in_the_setting_is_adopted(): void
    {
        $id = (string) Str::uuid();
        UserModel::query()->create([
            'id' => $id,
            'name' => 'Club',
            'display_name' => 'Club',
            'email' => "forum-system-{$id}@system.invalid",
            'password' => Str::random(64),
        ]);
        app(SettingsServiceInterface::class)->set(EloquentSystemAccount::SETTING, $id);

        $this->assertSame($id, app(SystemAccountInterface::class)->id());
        $this->assertSame($id, app(SettingsServiceInterface::class)->get(EloquentSystemAccount::SETTING));

        $this->assertSame(ForumPublisherBot::KEY, DB::table('users')->where('id', $id)->value('bot_key'));
        $this->assertSame(0, DB::table('user_profiles')->where('user_id', $id)->count());
        $this->assertNull(UserModel::query()->find($id));
        $this->assertNotNull(UserModel::query()->withBots()->find($id));
    }

    public function test_without_a_setting_the_bot_is_created_once_and_remembered(): void
    {
        $first = app(SystemAccountInterface::class)->id();

        $this->assertSame($first, app(SettingsServiceInterface::class)->get(EloquentSystemAccount::SETTING));
        $this->assertSame($first, app(SystemAccountInterface::class)->id());
        $this->assertSame(1, DB::table('users')->where('bot_key', ForumPublisherBot::KEY)->count());
    }

    public function test_it_knows_its_own_account_and_nobody_else(): void
    {
        $system = app(SystemAccountInterface::class);
        $id = $system->id();
        $registered = UserModel::factory()->create(['email' => 'forum-system@system.invalid']);

        $this->assertTrue($system->isSystemAccount($id));
        $this->assertTrue($system->isSystemAccount(strtoupper($id)));
        $this->assertFalse($system->isSystemAccount($registered->id));
        $this->assertFalse($system->isSystemAccount(UserModel::factory()->create()->id));
        $this->assertFalse($system->isSystemAccount(null));
    }

    public function test_a_person_with_the_reserved_looking_address_is_never_adopted(): void
    {
        $someone = UserModel::factory()->create(['email' => 'forum-system@system.invalid']);

        $id = app(SystemAccountInterface::class)->id();

        $this->assertNotSame($someone->id, $id);
        $this->assertNull(DB::table('users')->where('id', $someone->id)->value('bot_key'));
    }

    public function test_it_carries_the_site_name_through_the_core(): void
    {
        $id = app(SystemAccountInterface::class)->id();
        app(SettingsServiceInterface::class)->set('guild_name', 'Club de ejemplo');

        $this->assertSame('Club de ejemplo', app(BotsInterface::class)->describe([$id])[$id]->name);
    }

    public function test_asking_whether_an_account_is_the_system_account_runs_no_queries(): void
    {
        $system = app(SystemAccountInterface::class);
        $id = $system->id();
        $person = UserModel::factory()->create()->id;
        $system->isSystemAccount($id);

        DB::enableQueryLog();
        DB::flushQueryLog();
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($system->isSystemAccount($id));
            $this->assertFalse($system->isSystemAccount($person));
        }
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $queries);
    }
}
