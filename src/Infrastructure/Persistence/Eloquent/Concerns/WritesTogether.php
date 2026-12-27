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

        foreach ($rows as $row) {
            if ($row->isDirty()) {
                $row->syncChanges();
            }
        }
        self::tellOnceCommitted($rows, static function (self $row): void {
            if ($row->wasChanged()) {
                $row->fireModelEvent('updated', false);
            }
            $row->fireModelEvent('saved', false);
        }, 'updated', 'saved');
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
        }, 'deleted');
    }

    /**
     * Long columns whoever listens to this row does not read: thousands of rows wait for the commit at once,
     * each with what it said and what it says.
     *
     * @return list<string>
     */
    protected function columnsNobodyIsTold(): array
    {
        return [];
    }

    /**
     * In one transaction, so what several rows say of the same thing is told once, as when they are saved
     * in one. The rows are written by then: one that fails is logged, and stops neither the rest nor who
     * wrote them.
     *
     * @param  list<static>  $rows
     * @param  Closure(static): void  $tell
     */
    private static function tellOnceCommitted(array $rows, Closure $tell, string ...$events): void
    {
        $listened = array_filter($events, static fn (string $event): bool => static::getEventDispatcher()?->hasListeners("eloquent.{$event}: ".static::class) ?? false);
        if ($rows === [] || $listened === []) {
            return;
        }

        foreach ($rows as $row) {
            $row->withoutColumns($row->columnsNobodyIsTold());
        }
        DB::afterCommit(static function () use ($rows, $tell): void {
            $untold = 0;
            $why = null;
            try {
                DB::transaction(static function () use ($rows, $tell, &$untold, &$why): void {
                    foreach ($rows as $row) {
                        try {
                            $tell($row);
                        } catch (Throwable $exception) {
                            $untold++;
                            $why ??= $exception::class;
                        }
                    }
                });
            } catch (Throwable $exception) {
                $untold = count($rows);
                $why = $exception::class;
            }
            if ($untold > 0) {
                Log::warning('[Forum] Nobody could be told of some rows written together.', ['model' => static::class, 'rows' => $untold, 'exception' => $why]);
            }
        });
    }

    /**
     * That they changed is still told.
     *
     * @param  list<string>  $columns
     */
    private function withoutColumns(array $columns): void
    {
        foreach ($columns as $column) {
            foreach (['attributes', 'original', 'changes', 'previous'] as $kept) {
                if (array_key_exists($column, $this->{$kept})) {
                    $this->{$kept}[$column] = null;
                }
            }
        }
    }
}
