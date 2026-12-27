<?php

declare(strict_types=1);

namespace Modules\Forum\Infrastructure\Persistence\Eloquent\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Saves or deletes many rows with one query. Whoever listens to the model (the site search, the activity
 * contract, the media library) is told of each as save() and delete() do, once it commits: nobody waits for
 * it with the rows held, and nobody is told of what is undone.
 *
 * @phpstan-require-extends Model
 */
trait WritesTogether
{
    /**
     * The rows there are, each held until the transaction ends so nobody writes in it meanwhile, in id order.
     *
     * @param  list<string>  $ids  a few hundred at most
     * @return list<static>
     */
    public static function heldTogether(array $ids): array
    {
        return array_values(static::query()->whereKey($ids)->orderBy('id')->lock('for no key update')->get()->all());
    }

    /**
     * Rows read whole and held since, so what was not changed is written as it is, and none is gone.
     *
     * @param  list<static>  $rows  a few hundred at most: each column is a parameter of the query
     */
    public static function saveTogether(array $rows): void
    {
        $changed = [];
        $columns = [];
        foreach ($rows as $row) {
            if ($row->usesTimestamps() && $row->isDirty()) {
                $row->updateTimestamps();
            }
            $dirty = $row->getDirty();
            if ($dirty !== []) {
                $changed[] = $row->getAttributes();
                $columns += $dirty;
            }
        }

        if ($changed !== []) {
            // They all exist, so nothing is ever inserted
            static::query()->toBase()->upsert($changed, ['id'], array_keys($columns));
        }

        self::tellOnceCommitted($rows, static function (self $row): void {
            if ($row->isDirty()) {
                $row->syncChanges();
                $row->fireModelEvent('updated', false);
            }
            $row->fireModelEvent('saved', false);
            $row->syncOriginal();
        });
    }

    /**
     * @param  list<static>  $rows
     */
    public static function deleteTogether(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        static::query()->whereKey(array_map(static fn (self $row): mixed => $row->getKey(), $rows))->toBase()->delete();
        self::tellOnceCommitted($rows, static function (self $row): void {
            $row->exists = false;
            $row->fireModelEvent('deleted', false);
        });
    }

    /**
     * In one transaction, so what several rows say of the same thing is told once, as when they are saved
     * in one. The rows are written by then: whatever fails is logged, and never reaches who wrote them.
     *
     * @param  list<static>  $rows
     * @param  Closure(static): void  $tell
     */
    private static function tellOnceCommitted(array $rows, Closure $tell): void
    {
        if ($rows === []) {
            return;
        }

        DB::afterCommit(static function () use ($rows, $tell): void {
            try {
                DB::transaction(static fn () => array_walk($rows, static fn (self $row) => $tell($row)));
            } catch (Throwable $exception) {
                Log::warning('[Forum] Nobody could be told of some rows written together.', ['model' => static::class, 'rows' => count($rows), 'exception' => $exception::class]);
            }
        });
    }
}
