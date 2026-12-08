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
#[AsCommand(name: 'pulse:prepare-mysql-9.6')]
class PrepareMySql96Command extends Command
{
    use ConfirmableTrait;

    /**
     * The command's signature.
     *
     * @var string
     */
    public $signature = 'pulse:prepare-mysql-9.6 {--force : Force the operation to run when in production}';

    /**
     * The command's description.
     *
     * @var string
     */
    public $description = 'Prepare the Pulse tables for upgrading to MySQL 9.6';

    /**
     * Handle the command.
     */
    public function handle(Pulse $pulse, DatabaseManager $db): int
    {
        return $pulse->ignore(fn () => $this->prepare($db));
    }

    /**
     * Prepare the Pulse tables for MySQL 9.6.
     */
    protected function prepare(DatabaseManager $db): int
    {
        $connection = $db->connection(Config::get('pulse.storage.database.connection'));

        if ($connection->getDriverName() !== 'mysql') {
            $this->components->info('Pulse is not using MySQL, so there is nothing to prepare.');

            return Command::SUCCESS;
        }

        $tables = collect(['pulse_values', 'pulse_entries', 'pulse_aggregates'])
            ->filter(fn ($table) => $this->hasGeneratedKeyHash($connection, $table));

        if ($tables->isEmpty()) {
            $this->components->info('Pulse tables are ready for MySQL 9.6.');

            return Command::SUCCESS;
        }

        if (! $this->confirmToProceed()) {
            return Command::FAILURE;
        }

        $tables->each(fn ($table) => $this->components->task(
            "Replacing the generated [key_hash] column on [{$table}]",
            fn () => $this->removeGeneratedKeyHash($connection, $table),
        ));

        $this->components->info('Pulse tables are ready for MySQL 9.6.');

        return Command::SUCCESS;
    }

    /**
     * Determine if the table's "key_hash" column is generated with MD5(), which MySQL 9.6 no longer supports.
     */
    protected function hasGeneratedKeyHash(Connection $connection, string $table): bool
    {
        if (! $connection->getSchemaBuilder()->hasTable($table)) {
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
