<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\PersonalData;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Forum\Application\Contracts\OwnNamesInterface;
use Tests\Support\Modules\ModuleTestCase;

final class OwnNamesTest extends ModuleTestCase
{
    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    public function test_each_account_is_only_named_by_its_own_name(): void
    {
        $ana = $this->account('Ana Pérez');
        $luis = $this->account('Luis Gómez');
        $names = $this->app->make(OwnNamesInterface::class)->among([$ana, strtoupper($luis), null, $ana]);

        // Whichever is asked about first
        foreach ([[$ana, 'Ana Pérez', 'Luis Gómez'], [$luis, 'Luis Gómez', 'Ana Pérez'], [$ana, 'Ana Pérez', 'Luis Gómez']] as [$account, $own, $other]) {
            $this->assertTrue($names->isNamed($account, "Soy {$own}"));
            $this->assertTrue($names->isNamed($account, '', $own));
            $this->assertFalse($names->isNamed($account, "Soy {$other}", $other));
        }
        $this->assertFalse($names->isNamed(null, 'Soy Ana Pérez'));
        $this->assertSame([], $names->erased);
    }

    public function test_a_name_of_one_word_an_erased_account_and_one_not_asked_for_name_nobody(): void
    {
        $sol = $this->account('Sol');
        $gone = $this->account('Marta Gil', ['anonymized_at' => now()]);
        $names = $this->app->make(OwnNamesInterface::class)->among([$sol, $gone]);

        $this->assertFalse($names->isNamed($sol, 'Hoy hace Sol', 'Sol'));
        $this->assertFalse($names->isNamed($gone, 'Marta Gil', 'Marta Gil'));
        $this->assertFalse($names->isNamed($this->account('Ana Pérez'), 'Ana Pérez'));
        $this->assertSame([$gone], $names->erased);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function account(string $name, array $with = []): string
    {
        return strtolower((string) UserModel::factory()->create(['name' => $name, 'display_name' => null, ...$with])->id);
    }
}
