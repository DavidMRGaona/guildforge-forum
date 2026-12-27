<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Forum\ForumServiceProvider;
use Throwable;

/**
 * The safety net behind the erasure (forum#184): goes over the accounts already anonymized of which
 * something is still here, and erases it as the core would. Accounts anonymized before the forum
 * erased all this, which the panel does not offer again, what a request on its way wrote after, and
 * the notes of reports settled since. An account with nothing left is never touched.
 */
final readonly class ErasedAccountsCleaner
{
    public function __construct(
        private Container $container,
    ) {}

    /**
     * One that fails is logged, by its id only, and left for the next night.
     *
     * @return array{cleaned: int, failed: int}
     */
    public function clean(): array
    {
        $cleaned = 0;
        $failed = 0;
        foreach ($this->leftBehind($failed) as $userId => $sources) {
            try {
                DB::transaction(static function () use ($userId, $sources): void {
                    // As the core holds it while it erases (core#1057)
                    UserModel::query()->withTrashed()->whereKey($userId)->lock('for no key update')->first(['id']);
                    // And in its order, so an erasure at the same time never holds what this one needs next
                    ksort($sources, SORT_STRING);
                    foreach ($sources as $source) {
                        $source->eraseFor(PersonalDataSubject::forAccount($userId));
                    }
                });
                $cleaned++;
            } catch (Throwable $exception) {
                $failed++;
                Log::warning('[Forum] What is left of an anonymized account could not be erased.', ['user_id' => $userId, 'exception' => $exception::class]);
            }
        }

        return ['cleaned' => $cleaned, 'failed' => $failed];
    }

    /**
     * @return array<string, array<string, AccountPersonalDataSource>> by account id and key
     */
    private function leftBehind(int &$failed): array
    {
        $accounts = [];
        foreach (ForumServiceProvider::PERSONAL_DATA_SOURCES as $class) {
            try {
                $source = $this->container->make($class);
                foreach ($source->accountsLeftBehind() as $userId) {
                    $accounts[strtolower($userId)][$source->key()] = $source;
                }
            } catch (Throwable $exception) {
                $failed++;
                Log::warning('[Forum] A personal data source could not say what is left of anonymized accounts.', ['source' => $class, 'exception' => $exception::class]);
            }
        }

        return $accounts;
    }
}
