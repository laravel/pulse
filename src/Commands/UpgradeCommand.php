<?php

namespace Laravel\Pulse\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Laravel\Pulse\Pulse;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * @internal
 */
#[AsCommand(name: 'pulse:upgrade')]
class UpgradeCommand extends Command
{
    use ConfirmableTrait;

    /**
     * The command's signature.
     *
     * @var string
     */
    public $signature = 'pulse:upgrade {--force : Force the operation to run when in production}';

    /**
     * The command's description.
     *
     * @var string
     */
    public $description = 'Upgrade the Pulse tables for the installed version of Pulse';

    /**
     * Handle the command.
     */
    public function handle(Pulse $pulse, DatabaseManager $db): int
    {
        return $pulse->ignore(fn () => $this->upgrade($db));
    }

    /**
     * Upgrade the Pulse tables.
     */
    protected function upgrade(DatabaseManager $db): int
    {
        $connection = $db->connection(Config::get('pulse.storage.database.connection'));

        $tables = collect(['pulse_values', 'pulse_entries', 'pulse_aggregates'])
            ->filter(fn ($table) => $this->hasGeneratedKeyHash($connection, $table));

        if ($tables->isEmpty()) {
            $this->components->info('Pulse tables are already up to date.');

            return Command::SUCCESS;
        }

        if (! $this->confirmToProceed()) {
            return Command::FAILURE;
        }

        $tables->each(fn ($table) => $this->components->task(
            "Replacing the generated [key_hash] column on [{$table}]",
            fn () => $this->removeGeneratedKeyHash($connection, $table),
        ));

        return Command::SUCCESS;
    }

    /**
     * Determine if the table's "key_hash" column is generated with MD5(), which MySQL 9.6 no longer supports.
     */
    protected function hasGeneratedKeyHash(Connection $connection, string $table): bool
    {
        if ($connection->getDriverName() !== 'mysql' || ! $connection->getSchemaBuilder()->hasTable($table)) {
            return false;
        }

        $column = collect($connection->getSchemaBuilder()->getColumns($table))->firstWhere('name', 'key_hash');

        return ($column['generation'] ?? null) !== null;
    }

    /**
     * Replace the generated "key_hash" column with one Pulse fills in itself.
     *
     * Copying into a new table and swapping it in is much faster than updating every row in place.
     */
    protected function removeGeneratedKeyHash(Connection $connection, string $table): void
    {
        $schema = $connection->getSchemaBuilder();
        $grammar = $connection->getQueryGrammar();
        $new = "{$table}_new";
        $old = "{$table}_old";

        $columns = collect($schema->getColumns($table))->pluck('name')->reject(fn ($column) => $column === 'key_hash')->values()->all();
        $indexes = collect($schema->getIndexes($table))->reject(fn ($index) => $index['primary']);

        $schema->dropIfExists($new);

        $connection->statement("create table {$grammar->wrapTable($new)} like {$grammar->wrapTable($table)}");

        $schema->table($new, function (Blueprint $table) use ($indexes) {
            $indexes->each(fn ($index) => $table->dropIndex($index['name']));

            $table->dropColumn('key_hash');
        });

        $schema->table($new, function (Blueprint $table) {
            $table->char('key_hash', 32)->after('key');
        });

        $connection->table($new)->insertUsing(
            [...$columns, 'key_hash'],
            $connection->table($table)->select([...$columns, $connection->raw('md5(`key`)')])
        );

        // Adding the indexes in a single statement builds them all from one pass over the table...
        $connection->statement("alter table {$grammar->wrapTable($new)} ".$indexes->map(fn ($index) => sprintf(
            'add %s %s (%s)',
            $index['unique'] ? 'unique' : 'index',
            $grammar->wrap($index['name']),
            $grammar->columnize($index['columns']),
        ))->implode(', '));

        $connection->statement("rename table {$grammar->wrapTable($table)} to {$grammar->wrapTable($old)}, {$grammar->wrapTable($new)} to {$grammar->wrapTable($table)}");

        $schema->drop($old);
    }
}
