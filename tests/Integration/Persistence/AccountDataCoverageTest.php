<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration\Persistence;

use Illuminate\Support\Facades\Schema;
use Modules\Forum\Tests\Support\ErasedTables;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Every column of the module has a decision about the person it may tell of (core#461, forum#184).
 * Add a table or a column and this fails until ErasedTables says which personal data source
 * covers it, or why it holds nothing about anybody. Dates, numbers, flags, own ids and references
 * to other things of the forum need no reason.
 */
final class AccountDataCoverageTest extends ModuleTestCase
{
    private const string FORUM_THING = '/^(id|parent_id|category_id|discussion_id|post_id|character_id|last_post_id|first_post_id|(from|to)_discussion_id|(source|target)_post_id)$/';

    private const string PLAIN_TYPE = '/^(tinyint|smallint|int|integer|bigint|boolean|bool|date|datetime|timestamp)/i';

    protected ?string $moduleName = 'forum';

    protected bool $autoEnableModule = true;

    public function test_every_column_is_decided_once(): void
    {
        $decided = [
            ...array_map(static fn (array $pair): string => "{$pair[0]}.{$pair[1]}", ErasedTables::columns()),
            ...array_keys(ErasedTables::kept()),
            ...array_keys(ErasedTables::written()),
            ...array_keys(ErasedTables::aboutNobody()),
        ];
        $this->assertSame($decided, array_values(array_unique($decided)));

        $asked = [];
        foreach (Schema::getTables() as $table) {
            if (! str_starts_with($table['name'], 'forum_')) {
                continue;
            }
            foreach (Schema::getColumns($table['name']) as $column) {
                if (preg_match(self::FORUM_THING, $column['name']) !== 1 && preg_match(self::PLAIN_TYPE, $column['type']) !== 1) {
                    $asked[] = "{$table['name']}.{$column['name']}";
                }
            }
        }

        sort($asked);
        sort($decided);
        $this->assertSame($asked, $decided, 'A forum column has no decision about the people it may tell of: add it to ErasedTables');
    }
}
