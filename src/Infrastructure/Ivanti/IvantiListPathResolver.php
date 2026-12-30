<?php

/**
 * @copyright HELPLINE
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Ivanti;

use GlpiPlugin\Uxconnector\Application\Sync\Service\IvantiJobConfiguration;
use GlpiPlugin\Uxconnector\Application\Sync\Source\InboundResourcePathResolverInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\PaginationType;

/** The source filter is stored apart from the 255-character resource-path column. */
final class IvantiListPathResolver implements InboundResourcePathResolverInterface
{
    public function supports(SyncJob $syncJob): bool
    {
        return str_starts_with($syncJob->templateId() ?? '', 'ivanti.');
    }

    public function resolve(AuthConfig $authConfig, SyncJob $syncJob, string $path): string
    {
        if ($authConfig->connectorId() !== 'ivanti' || !$syncJob->entityAssignmentStrategy()?->isFixed()) {
            throw new \RuntimeException('Select a fixed GLPI entity for the Ivanti import.');
        }
        $config = $syncJob->paginationConfig();
        $filter = $config->option('ivanti_filter');
        if (!is_string($filter) || trim($filter) === '' || strlen($filter) > 1024 || preg_match('/[[:cntrl:]]/', $filter)) {
            throw new \RuntimeException('An Ivanti OData scope filter of up to 1024 characters is required.');
        }

        $pageSize = filter_var($config->option('page_size'), FILTER_VALIDATE_INT);
        if ($config->type() !== PaginationType::COUNT_OFFSET || $config->option('offset_request_parameter') !== '$skip'
            || $pageSize === false || $pageSize < 1 || $pageSize > 100) {
            throw new \RuntimeException('Use Ivanti count-offset pagination with $skip and 1–100 records per page.');
        }

        // A template edit must never turn a ticket import into a request to the attachment collection.
        $pattern = '~^/api/odata/businessobject/([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?)\?\$select=([A-Za-z_][A-Za-z0-9_]*(?:,[A-Za-z_][A-Za-z0-9_]*)*)$~D';
        if (!preg_match($pattern, $path, $parts)) {
            throw new \RuntimeException('Select one Ivanti business-object collection with explicit OData field names.');
        }
        $collection = strtolower($parts[1]);
        $fields = explode(',', $parts[2]);
        $expected = match ($syncJob->templateId()) {
            'ivanti.incidents.inbound' => 'incidents',
            'ivanti.requests.inbound' => 'servicereqs',
            'ivanti.employees.inbound' => 'employees',
            'ivanti.teams.inbound' => 'standarduserteams',
            'ivanti.categories.inbound' => 'categorys',
            default => null,
        };
        if (($expected !== null && $expected !== $collection)
            || stripos($collection, 'attachment') !== false
            || !in_array('RecId', $fields, true)) {
            throw new \RuntimeException('The source collection or record identity does not match the Ivanti job.');
        }
        if ($syncJob->templateId() === 'ivanti.requests.inbound') {
            $categoryField = $config->option('ivanti_request_category_field');
            if (is_string($categoryField) && $categoryField !== 'RecId') {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $categoryField)) {
                    throw new \RuntimeException('Invalid Ivanti service-request category field.');
                }
                if (!in_array($categoryField, $fields, true)) {
                    $fields[] = $categoryField;
                }
            }
        }
        if (in_array($syncJob->templateId(), ['ivanti.incidents.inbound', 'ivanti.requests.inbound'], true)) {
            foreach ($syncJob->fieldMappings() as $mapping) {
                if (!isset(IvantiJobConfiguration::TICKET_LEVELS[$mapping->targetField()])) {
                    continue;
                }
                $source = $mapping->sourceField();
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $source)) {
                    throw new \RuntimeException('Invalid Ivanti ticket classification field.');
                }
                if (!in_array($source, $fields, true)) {
                    $fields[] = $source;
                }
            }
        }
        foreach ($fields as $field) {
            if (preg_match('/attachment|filedata|filecontent|password|token|secret|apikey/i', $field)) {
                throw new \RuntimeException('Binary and credential fields are excluded from Ivanti job projections.');
            }
        }

        return '/api/odata/businessobject/' . $parts[1] . '?$select=' . implode(',', $fields) . '&' . http_build_query([
            '$filter' => $filter,
            '$orderby' => 'RecId asc',
            '$top' => $pageSize,
            '$skip' => 0,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
