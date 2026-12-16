<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\TicketDelta;

/** Compare native rows by value, including nulls, binary boundaries and dates; exclude only the primary key. */
final class TicketTable
{
    public readonly array $columns;
    public readonly string $select;
    public readonly string $digest;

    public function __construct(
        CloneDatabase $source,
        CloneDatabase $target,
        public readonly string $table,
        public readonly string $scope,
    ) {
        $src = $this->schema($source);
        $dst = $this->schema($target);
        if (!isset($src['id']) || $src !== $dst) {
            throw new \RuntimeException("Incompatible ticket delta schema for $table.");
        }
        $this->columns = array_keys($src);
        $names = array_map([CloneDatabase::class, 'identifier'], $this->columns);
        $this->select = implode(', ', $names);
        $atoms = [];
        foreach ($this->columns as $column) {
            if ($column === 'id') {
                continue;
            }
            $value = 'CAST(r.' . CloneDatabase::identifier($column) . ' AS BINARY)';
            $atoms[] = "IFNULL(CONCAT(OCTET_LENGTH($value), ':', $value), 'N')";
        }
        $this->digest = 'SHA2(CONCAT(' . implode(', ', $atoms) . '), 256)';
    }

    private function schema(CloneDatabase $db): array
    {
        $rows = $db->rows('SELECT c.COLUMN_NAME, c.COLUMN_TYPE, c.IS_NULLABLE FROM information_schema.COLUMNS c '
            . 'JOIN information_schema.TABLES t USING (TABLE_SCHEMA, TABLE_NAME) '
            . "WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = ? AND t.ENGINE = 'InnoDB' ORDER BY c.COLUMN_NAME",
            [$this->table]);
        $columns = [];
        foreach ($rows as $row) {
            $columns[$row['COLUMN_NAME']] = [$row['COLUMN_TYPE'], $row['IS_NULLABLE']];
        }
        return $columns;
    }

    public function inventory(CloneDatabase $db): \Generator
    {
        $last = 0;
        do {
            $rows = $db->rows("SELECT r.id, {$this->digest} AS digest FROM {$this->table} r "
                . "WHERE r.id > ? AND ({$this->scope}) ORDER BY r.id LIMIT 500", [$last]);
            foreach ($rows as $row) {
                $last = (int) $row['id'];
                yield $last => $row['digest'];
            }
        } while (count($rows) === 500);
    }

    public function row(CloneDatabase $db, int $id): array
    {
        return $db->rows("SELECT {$this->select} FROM {$this->table} WHERE id = ?", [$id])[0]
            ?? throw new \RuntimeException("Missing snapshot row {$this->table} #$id.");
    }

    public function localDigest(CloneDatabase $db, int $id): ?string
    {
        return $db->scalar("SELECT {$this->digest} FROM {$this->table} r WHERE id = ? FOR UPDATE", [$id]);
    }

    public function update(CloneDatabase $db, array $row, int $id): void
    {
        unset($row['id']);
        $set = array_map(static fn ($c) => CloneDatabase::identifier($c) . ' = ?', array_keys($row));
        $db->write("UPDATE {$this->table} SET " . implode(', ', $set) . ' WHERE id = ?', [...array_values($row), $id]);
    }

    public function insert(CloneDatabase $db, array $row): int
    {
        if ($this->table === 'glpi_logs') {
            unset($row['id']); // Configuration changes on the clone also allocate global history IDs.
        }
        $keys = array_map([CloneDatabase::class, 'identifier'], array_keys($row));
        $values = implode(', ', array_fill(0, count($row), '?'));
        $id = $db->write("INSERT INTO {$this->table} (" . implode(', ', $keys) . ") VALUES ($values)", array_values($row));
        return (int) ($row['id'] ?? $id);
    }
}
