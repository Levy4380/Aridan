<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use stdClass;

use function Laravel\Prompts\confirm;

/**
 * One-off copy of every row from the old Postgres database to the new MySQL
 * one, keeping the same ids (and so every relation). It only inserts: it
 * refuses to run unless the MySQL tables are empty, and it never writes to
 * Postgres. After copying, it compares both databases row by row.
 */
#[Signature('data:copy-from-postgres {--verify-only : Only compare both databases, copy nothing} {--force : Skip the confirmation}')]
#[Description('Copy all data from the old Postgres database (legacy_pgsql) to the MySQL one')]
class CopyDataFromPostgres extends Command
{
    /**
     * Data tables, parents before children. Framework tables that only hold
     * temporary state (sessions, cache, jobs) are not copied: users just log
     * in again.
     */
    public const TABLES = [
        'users',
        'passkeys',
        'apartments',
        'guests',
        'extras',
        'holidays',
        'reservations',
        'extra_reservation',
        'payments',
    ];

    private const CHUNK = 500;

    public function handle(): int
    {
        $source = DB::connection('legacy_pgsql');
        $target = DB::connection();

        if ($target->getDriverName() !== 'mysql' || $source->getDriverName() !== 'pgsql') {
            $this->components->error(__('data_copy.wrong_drivers', ['source' => $source->getDriverName(), 'target' => $target->getDriverName()]));

            return self::FAILURE;
        }

        $this->components->twoColumnDetail(__('data_copy.from'), $this->describe($source));
        $this->components->twoColumnDetail(__('data_copy.to'), $this->describe($target));

        if ($missing = $this->missingMigrations($source, $target)) {
            $this->components->error(__('data_copy.schema_mismatch', ['migrations' => implode(', ', $missing)]));

            return self::FAILURE;
        }

        if ($this->option('verify-only')) {
            return $this->verify($source, $target);
        }

        $notEmpty = collect(self::TABLES)->filter(fn (string $table) => $target->table($table)->exists());

        if ($notEmpty->isNotEmpty()) {
            $this->components->error(__('data_copy.target_not_empty', ['tables' => $notEmpty->implode(', ')]));

            return self::FAILURE;
        }

        foreach (self::TABLES as $table) {
            $this->components->twoColumnDetail($table, __('data_copy.rows', ['count' => $source->table($table)->count()]));
        }

        if (! $this->option('force') && ! confirm(__('data_copy.confirm'), default: false)) {
            return self::FAILURE;
        }

        $target->statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            $target->transaction(function () use ($source, $target) {
                foreach (self::TABLES as $table) {
                    $this->components->task($table, fn () => $this->copyTable($source, $target, $table));
                }
            });
        } finally {
            $target->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        return $this->verify($source, $target);
    }

    private function copyTable(Connection $source, Connection $target, string $table): void
    {
        // Only the columns both sides have (they should be the same).
        $columns = array_values(array_intersect(
            $source->getSchemaBuilder()->getColumnListing($table),
            $target->getSchemaBuilder()->getColumnListing($table),
        ));

        $this->orderedRows($source, $table, $columns)->chunk(self::CHUNK)->each(function ($rows) use ($target, $table) {
            $target->table($table)->insert(
                $rows->map(fn ($row) => array_map(fn ($value) => is_bool($value) ? (int) $value : $value, (array) $row))->all()
            );
        });
    }

    /**
     * Compares every row of every table, normalizing types (a Postgres
     * boolean `true` and a MySQL `1` are the same value).
     */
    private function verify(Connection $source, Connection $target): int
    {
        $ok = true;

        foreach (self::TABLES as $table) {
            $columns = $source->getSchemaBuilder()->getColumnListing($table);
            $from = $this->orderedRows($source, $table, $columns)->map($this->normalize(...))->all();
            $to = $this->orderedRows($target, $table, $columns)->map($this->normalize(...))->all();

            $same = $from === $to;
            $ok = $ok && $same;

            $this->components->twoColumnDetail(
                $table,
                ($same ? '<fg=green>' : '<fg=red>').__('data_copy.compare', ['from' => count($from), 'to' => count($to)]).'</>'
            );
        }

        $ok
            ? $this->components->info(__('data_copy.verified'))
            : $this->components->error(__('data_copy.differences'));

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<string>  $columns
     * @return LazyCollection<int, stdClass>
     */
    private function orderedRows(Connection $connection, string $table, array $columns): LazyCollection
    {
        $query = $connection->table($table)->select($columns);

        // Every table has an id, except the pivot, which has a composite key.
        $keys = in_array('id', $columns, true) ? ['id'] : ['extra_id', 'reservation_id'];

        foreach ($keys as $key) {
            $query->orderBy($key);
        }

        return $query->lazy(self::CHUNK);
    }

    /**
     * @return array<string, string|null>
     */
    private function normalize(object $row): array
    {
        return array_map(fn ($value) => match (true) {
            $value === null => null,
            is_bool($value) => (string) (int) $value,
            default => (string) $value,
        }, (array) $row);
    }

    /**
     * Migrations Postgres ran that MySQL didn't, or the other way round. Both
     * must be on the same schema before copying.
     *
     * @return list<string>
     */
    private function missingMigrations(Connection $source, Connection $target): array
    {
        /** @var Collection<int, string> $from */
        $from = $source->table('migrations')->pluck('migration');
        /** @var Collection<int, string> $to */
        $to = $target->table('migrations')->pluck('migration');

        return array_values($from->diff($to)->merge($to->diff($from))->all());
    }

    private function describe(Connection $connection): string
    {
        return $connection->getDriverName().' · '.($connection->getConfig('host') ?? '?').' · '.$connection->getDatabaseName();
    }
}
