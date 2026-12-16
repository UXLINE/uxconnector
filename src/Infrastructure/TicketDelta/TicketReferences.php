<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\TicketDelta;

/** Referentials are owned by the two GLPI instances, not by the ticket transfer. */
final class TicketReferences
{
    private array $checked = [];

    public function __construct(private readonly CloneDatabase $target)
    {
    }

    public function check(string $owner, array $row): void
    {
        foreach ($row as $name => $id) {
            if (!(is_int($id) || (is_string($id) && ctype_digit($id))) || (int) $id <= 0) {
                continue;
            }
            $base = explode('_id', $name, 2);
            if (count($base) !== 2 || !in_array($base[0], [
                'users', 'groups', 'suppliers', 'entities', 'itilcategories', 'locations', 'requesttypes',
                'slas', 'olas', 'slalevels', 'olalevels', 'solutiontypes', 'taskcategories', 'tasktemplates',
                'tickettemplates', 'itilvalidationtemplates', 'validationsteps', 'pendingreasons',
                'documentcategories', 'contracts', 'projects', 'projecttasks', 'changes', 'problems',
                'budgets',
            ], true)) {
                continue;
            }
            $this->checkId('glpi_' . $base[0], (int) $id);
        }
        if ($owner === 'glpi_items_tickets' && (int) $row['items_id'] > 0) {
            $type = (string) $row['itemtype'];
            if (!is_a($type, \CommonDBTM::class, true)) {
                throw new \RuntimeException('Cannot resolve the asset type for ticket association #' . (int) $row['id'] . '.');
            }
            $this->checkId(\getTableForItemType($type), (int) $row['items_id']);
        }
        foreach (['itemtype_target' => 'items_id_target', 'itemtype' => 'items_id'] as $type => $key) {
            $id = (int) ($row[$key] ?? 0);
            if ($id > 0 && !empty($row[$type])) {
                $table = match ($row[$type]) {
                    'User' => 'glpi_users', 'Group' => 'glpi_groups', 'Supplier' => 'glpi_suppliers',
                    default => null,
                };
                if ($table !== null) {
                    $this->checkId($table, $id);
                }
            }
        }
    }

    private function checkId(string $table, int $id): void
    {
        if (isset($this->checked[$table][$id])) {
            return;
        }
        if ($this->target->scalar('SELECT id FROM ' . CloneDatabase::identifier($table) . ' WHERE id = ?', [$id]) === null) {
            throw new \RuntimeException("Missing target reference $table #$id.");
        }
        $this->checked[$table][$id] = true;
    }
}
