<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\TicketDelta;

/** Closed list of native, ticket-owned rows. The alias r always denotes the row being examined. */
final class TicketRelations
{
    public static function scopes(): array
    {
        $ticket = "r.itemtype = 'Ticket'";
        $timeline = self::timeline('r');
        $docLinks = self::timeline('d');
        $document = "r.tickets_id > 0 OR EXISTS (SELECT 1 FROM glpi_documents_items d "
            . "WHERE d.documents_id = r.id AND ($docLinks))";
        return [
            'glpi_tickets' => '1=1',
            'glpi_tickets_users' => '1=1',
            'glpi_groups_tickets' => '1=1',
            'glpi_suppliers_tickets' => '1=1',
            'glpi_itilfollowups' => $ticket,
            'glpi_tickettasks' => '1=1',
            'glpi_itils_validationsteps' => $ticket,
            'glpi_ticketvalidations' => '1=1',
            'glpi_itilsolutions' => $ticket,
            'glpi_itilreminders' => $ticket,
            'glpi_pendingreasons_items' => $timeline,
            'glpi_slalevels_tickets' => '1=1',
            'glpi_olalevels_tickets' => '1=1',
            'glpi_ticketcosts' => '1=1',
            'glpi_ticketsatisfactions' => '1=1',
            'glpi_items_tickets' => '1=1',
            'glpi_tickets_tickets' => '1=1',
            'glpi_changes_tickets' => '1=1',
            'glpi_problems_tickets' => '1=1',
            'glpi_projecttasks_tickets' => '1=1',
            'glpi_tickets_contracts' => '1=1',
            'glpi_itils_projects' => $ticket,
            'glpi_documents' => $document,
            'glpi_documents_items' => $timeline,
            'glpi_logs' => $timeline,
        ];
    }

    private static function timeline(string $alias): string
    {
        $parts = ["$alias.itemtype IN ('Ticket', 'TicketTask', 'TicketValidation')"];
        foreach (['ITILFollowup' => 'glpi_itilfollowups', 'ITILSolution' => 'glpi_itilsolutions',
            'ITILReminder' => 'glpi_itilreminders', 'TicketValidationStep' => 'glpi_itils_validationsteps'] as $type => $table) {
            $parts[] = "($alias.itemtype = '$type' AND EXISTS (SELECT 1 FROM $table p "
                . "WHERE p.id = $alias.items_id AND p.itemtype = 'Ticket'))";
        }
        return implode(' OR ', $parts);
    }
}
