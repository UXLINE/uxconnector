<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\TicketDelta;

/** Source is authoritative only for native ticket data on its prepared clone. */
final class TicketDelta
{
    private const STATE = 'glpi_plugin_uxconnector_ticketdeltastates';

    public function __construct(
        private readonly CloneDatabase $source,
        private readonly CloneDatabase $target,
        private readonly DocumentFiles $files,
    ) {
    }

    public function run(string $mode): array
    {
        if (!in_array($mode, ['initialize', 'sync', 'verify'], true)) {
            throw new \InvalidArgumentException('Choose initialize, sync or verify.');
        }
        $source = $this->source->identity();
        $target = $this->target->identity();
        if ($source === $target) {
            throw new \RuntimeException('Source and target must be separate databases.');
        }
        $pair = hash('sha256', json_encode([$source, $target], JSON_THROW_ON_ERROR));
        $lock = 'uxc:delta:' . substr(hash('sha256', $target['db']), 0, 40);
        if ((int) $this->target->scalar('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            throw new \RuntimeException('Another ticket delta is running.');
        }
        $zone = $this->target->scalar('SELECT @@session.time_zone');
        $sourceZone = $this->source->scalar('SELECT @@session.time_zone');
        try {
            $this->source->write("SET time_zone = '+00:00'");
            $this->target->write("SET time_zone = '+00:00'");
            $this->source->write('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->source->write('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $this->target->write('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->target->write('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $saved = $this->target->scalar('SELECT row_hash FROM ' . self::STATE . " WHERE table_name = '@pair' AND source_id = 0");
            if ($mode === 'initialize' ? $saved !== null : $saved !== $pair) {
                throw new \RuntimeException('Invalid clone baseline for this source/target pair or already initialized.');
            }
            $tables = [];
            foreach (TicketRelations::scopes() as $name => $scope) {
                $tables[] = new TicketTable($this->source, $this->target, $name, $scope);
            }
            $counts = ['baseline' => 0, 'inserted' => 0, 'updated' => 0, 'removed' => 0, 'checked' => 0];
            $references = new TicketReferences($this->target);
            foreach ($tables as $table) {
                $this->processTable($table, $mode, $counts, $references);
                if ($mode === 'verify') {
                    $this->verifyTarget($table);
                }
            }
            if ($mode === 'initialize') {
                $this->remember('@pair', 0, 0, $pair);
            }
            $this->source->write('COMMIT');
            $this->target->write('COMMIT');
            return $counts;
        } catch (\Throwable $error) {
            try {
                $this->source->write('ROLLBACK');
            } finally {
                $this->target->write('ROLLBACK');
            }
            throw $error;
        } finally {
            try {
                $this->source->write('SET time_zone = ?', [$sourceZone]);
                $this->target->write('SET time_zone = ?', [$zone]);
            } finally {
                $this->target->scalar('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
    }

    private function processTable(TicketTable $table, string $mode, array &$counts, TicketReferences $references): void
    {
        if ($mode === 'initialize') {
            // The operator initializes on the pristine restored snapshot, before any target-side ticket writes.
            if ($table->table === 'glpi_documents') {
                foreach ($table->inventory($this->target) as $id => $hash) {
                    $this->files->transfer($table->row($this->target, $id), false);
                }
            }
            $this->target->write('INSERT INTO ' . self::STATE . ' (table_name, source_id, target_id, row_hash) '
                . "SELECT ?, r.id, r.id, {$table->digest} FROM {$table->table} r WHERE {$table->scope}", [$table->table]);
            $counts['baseline'] += (int) $this->target->scalar('SELECT ROW_COUNT()');
            return;
        }
        $state = $this->baseline($table->table);
        foreach ($table->inventory($this->source) as $id => $hash) {
            while ($state->valid() && $state->key() < $id) {
                $this->remove($table, $state->current(), $mode, $counts);
                $state->next();
            }
            $previous = $state->key() === $id ? $state->current() : null;
            if ($previous !== null) {
                $state->next();
            }
            if ($mode === 'sync' && ($previous['row_hash'] ?? null) === $hash) {
                continue;
            }
            if ($mode === 'verify') {
                if ($previous === null || $previous['row_hash'] !== $hash) {
                    throw new \RuntimeException("Unreconciled {$table->table} #$id.");
                }
                if ($table->table === 'glpi_documents') {
                    $this->files->transfer($table->row($this->source, $id), true);
                }
                $counts['checked']++;
                continue;
            }
            $localId = (int) ($previous['target_id'] ?? $id);
            $local = $table->localDigest($this->target, $localId);
            // An existing shared document may acquire its first ticket link after cloning.
            $adoptDocument = $previous === null && $table->table === 'glpi_documents' && $local === $hash;
            if (($previous !== null && $local !== $previous['row_hash'])
                || ($previous === null && $table->table !== 'glpi_logs' && $local !== null && !$adoptDocument)) {
                throw new \RuntimeException("Target conflict in {$table->table} #$id.");
            }
            $row = $table->row($this->source, $id);
            $references->check($table->table, $row);
            if ($table->table === 'glpi_documents') {
                $this->files->transfer($row, false);
            }
            if ($adoptDocument) {
                $this->remember($table->table, $id, $id, $hash);
                continue;
            }
            if ($previous === null) {
                $localId = $table->insert($this->target, $row);
                $counts['inserted']++;
            } else {
                $table->update($this->target, $row, $localId);
                $counts['updated']++;
            }
            if ($table->localDigest($this->target, $localId) !== $hash) {
                throw new \RuntimeException("Value mismatch after writing {$table->table} #$id.");
            }
            $this->remember($table->table, $id, $localId, $hash);
        }
        while ($state->valid()) {
            $this->remove($table, $state->current(), $mode, $counts);
            $state->next();
        }
    }

    private function verifyTarget(TicketTable $table): void
    {
        $state = self::STATE;
        $extra = $this->target->scalar("SELECT r.id FROM {$table->table} r WHERE ({$table->scope}) "
            . "AND NOT EXISTS (SELECT 1 FROM $state s WHERE s.table_name = CAST(? AS CHAR CHARACTER SET ascii) AND s.target_id = r.id) LIMIT 1",
            [$table->table]);
        if ($extra !== null) {
            throw new \RuntimeException("Target-only row in {$table->table} #$extra.");
        }
        $mismatch = $this->target->scalar("SELECT s.source_id FROM $state s "
            . "LEFT JOIN {$table->table} r ON r.id = s.target_id WHERE s.table_name = CAST(? AS CHAR CHARACTER SET ascii) "
            . "AND (r.id IS NULL OR BINARY s.row_hash <> BINARY {$table->digest}) LIMIT 1", [$table->table]);
        if ($mismatch !== null) {
            throw new \RuntimeException("Unreconciled target row {$table->table} #$mismatch.");
        }
    }

    private function baseline(string $name): \Generator
    {
        $last = 0;
        do {
            $rows = $this->target->rows('SELECT source_id, target_id, row_hash FROM ' . self::STATE
                . ' WHERE table_name = ? AND source_id > ? ORDER BY source_id LIMIT 500', [$name, $last]);
            foreach ($rows as $row) {
                $last = (int) $row['source_id'];
                yield $last => $row;
            }
        } while (count($rows) === 500);
    }

    private function remember(string $name, int $id, int $localId, string $hash): void
    {
        $this->target->write('INSERT INTO ' . self::STATE . ' (table_name, source_id, target_id, row_hash) '
            . 'VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE row_hash = ?', [$name, $id, $localId, $hash, $hash]);
    }

    private function remove(TicketTable $table, array $prior, string $mode, array &$counts): void
    {
        $id = (int) $prior['source_id'];
        if ($table->table === 'glpi_documents'
            && $this->source->scalar('SELECT id FROM glpi_documents WHERE id = ?', [$id]) !== null) {
            // Remember a detached document so a subsequent reattachment can reconcile the same object.
            return;
        }
        if ($mode === 'verify' || $table->table === 'glpi_tickets') {
            throw new \RuntimeException("Source row removed: {$table->table} #$id. Reconciliation required.");
        }
        if ($table->localDigest($this->target, (int) $prior['target_id']) !== $prior['row_hash']) {
            throw new \RuntimeException("Target conflict on removal in {$table->table} #$id.");
        }
        if ($table->table !== 'glpi_documents') {
            $this->target->write("DELETE FROM {$table->table} WHERE id = ?", [$prior['target_id']]);
        }
        // A detached document may still be linked to non-ticket objects. Retain its content.
        $this->target->write('DELETE FROM ' . self::STATE . ' WHERE table_name = ? AND source_id = ?', [$table->table, $id]);
        $counts['removed']++;
    }
}
