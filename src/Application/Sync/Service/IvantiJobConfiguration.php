<?php

/**
 * @copyright HELPLINE
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Application\Sync\Service;

use GlpiPlugin\Uxconnector\Application\Sync\Command\CreateSyncJobCommand;
use GlpiPlugin\Uxconnector\Application\Sync\Command\UpdateSyncJobCommand;
use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Enum\AuthMethod;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\InteractionTrigger;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\SyncDirection;

/** Preserve catalogue identity and source scope when a job is saved from the generic editor. */
final class IvantiJobConfiguration
{
    public const TICKET_LEVELS = ['impact' => 5, 'urgency' => 5, 'priority' => 6];

    /** @param CreateSyncJobCommand|UpdateSyncJobCommand $command */
    public static function check(string $template, CreateSyncJobCommand|UpdateSyncJobCommand $command, ?AuthConfig $auth): void
    {
        if ($auth?->connectorId() !== 'ivanti'
            || !in_array($auth->authMethod(), [AuthMethod::IVANTI_REST_API_KEY, AuthMethod::BEARER_TOKEN], true)
            || $command->direction !== SyncDirection::INBOUND || $command->triggerType !== InteractionTrigger::POLLING
            || !$command->entityAssignmentStrategy?->isFixed() || $command->collectionPath?->value() !== 'value'
            || $command->externalIdField->value() !== 'RecId') {
            throw new \InvalidArgumentException('Ivanti jobs require an Ivanti connection, fixed entity, and inbound OData polling.');
        }
        [$type, $match] = match ($template) {
            'ivanti.incidents.inbound' => ['ivanti_incident', 'externalid'],
            'ivanti.requests.inbound' => ['ivanti_request', 'externalid'],
            'ivanti.employees.inbound' => ['ivanti_employee', 'name'],
            'ivanti.teams.inbound' => ['ivanti_team', 'name'],
            'ivanti.categories.inbound' => ['ivanti_category', 'name'],
            'ivanti.request-categories.inbound' => ['ivanti_request_category', 'name'],
            'ivanti.computers.inbound', 'ivanti.printers.inbound', 'ivanti.network-equipment.inbound' => ['ivanti_ci', 'serial'],
            default => throw new \InvalidArgumentException('Unknown Ivanti template.'),
        };
        if ($command->externalObjectType !== $type || $command->matchField->value() !== $match) {
            throw new \InvalidArgumentException('Invalid identity fields for this Ivanti job.');
        }
        if ($match !== 'externalid') {
            return;
        }
        $validated = [];
        foreach ($command->fieldMappings as $mapping) {
            $target = $mapping->targetField();
            $maximum = $target === 'status' ? 6 : (self::TICKET_LEVELS[$target] ?? null);
            if ($maximum === null) {
                continue;
            }
            $source = $mapping->sourceField();
            $expression = $mapping->transform() ?? '';
            if (isset($validated[$target]) || !$mapping->isRequired() || !str_starts_with($expression, 'map:')
                || ($target === 'status' && $source !== 'Status')
                || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $source)
                || preg_match('/attachment|filedata|filecontent|password|token|secret|apikey/i', $source)) {
                throw new \InvalidArgumentException("Invalid Ivanti $target field or mapping.");
            }

            $seen = [];
            foreach (explode('|', substr($expression, 4)) as $rule) {
                if (!preg_match('/^([^|=*[:cntrl:]]+)=([1-6])$/D', $rule, $parts)
                    || (int) $parts[2] > $maximum || trim($parts[1]) === '' || isset($seen[trim($parts[1])])) {
                    throw new \InvalidArgumentException("Map each Ivanti $target value once to a GLPI value from 1 to $maximum.");
                }
                $seen[trim($parts[1])] = true;
            }
            $validated[$target] = true;
        }
        if (!isset($validated['status'])) {
            throw new \InvalidArgumentException('A required Ivanti Status mapping is missing.');
        }
    }
}
