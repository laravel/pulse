<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Pulse\Support\PulseMigration;

return new class extends PulseMigration
{
    /**
     * Run the migrations.
     *
     * MySQL 9.6 no longer allows MD5() in generated columns, so Pulse now computes the key hash itself.
     */
    public function up(): void
    {
        if (! $this->shouldRun() || $this->driver() !== 'mysql') {
            return;
        }

        foreach (['pulse_values', 'pulse_entries', 'pulse_aggregates'] as $table) {
            $columns = collect(Schema::getColumns($table));

            if (($columns->firstWhere('name', 'key_hash')['generation'] ?? null) === null) {
                continue;
            }

            // Copying into a new table and swapping it in is much faster than updating every row in place...
            $columns = $columns->pluck('name')->reject(fn ($column) => $column === 'key_hash')->values()->all();
            $indexes = collect(Schema::getIndexes($table))->reject(fn ($index) => $index['primary']);

            Schema::dropIfExists("{$table}_new");

            DB::statement("create table {$this->wrap("{$table}_new")} like {$this->wrap($table)}");

            Schema::table("{$table}_new", function (Blueprint $table) use ($indexes) {
                $indexes->each(fn ($index) => $table->dropIndex($index['name']));

                $table->dropColumn('key_hash');
            });

            Schema::table("{$table}_new", function (Blueprint $table) {
                $table->char('key_hash', 32)->after('key');
            });

            DB::table("{$table}_new")->insertUsing(
                [...$columns, 'key_hash'],
                DB::table($table)->select([...$columns, DB::raw('md5(`key`)')])
            );

            // Adding the indexes in a single statement builds them all from one pass over the table...
            DB::statement("alter table {$this->wrap("{$table}_new")} ".$indexes->map(fn ($index) => sprintf(
                'add %s %s (%s)',
                $index['unique'] ? 'unique' : 'index',
                DB::getQueryGrammar()->wrap($index['name']),
                DB::getQueryGrammar()->columnize($index['columns']),
            ))->implode(', '));

            DB::statement("rename table {$this->wrap($table)} to {$this->wrap("{$table}_old")}, {$this->wrap("{$table}_new")} to {$this->wrap($table)}");

            Schema::drop("{$table}_old");
        }
    }

    /**
     * Wrap a table name for use in a raw statement.
     */
    protected function wrap(string $table): string
    {
        return DB::getQueryGrammar()->wrapTable($table);
    }
};
