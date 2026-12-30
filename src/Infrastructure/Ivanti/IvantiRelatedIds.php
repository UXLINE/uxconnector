<?php

/**
 * @copyright HELPLINE
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Ivanti;

use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpEngineInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpRequest;

/** Enumerate IDs from one scoped relationship before making changes to GLPI. */
final class IvantiRelatedIds
{
    /** @return list<string> */
    public static function read(
        HttpEngineInterface $engine,
        AuthConfig $auth,
        string $collection,
        string $parent,
        string $relationship,
    ): array {
        if (!IvantiJournalReader::isRecId($parent)
            || !in_array($collection, ['incidents', 'standarduserteams'], true)
            || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $relationship)
        ) {
            throw new \InvalidArgumentException('Invalid Ivanti relationship.');
        }
        $path = '/api/odata/businessobject/' . $collection . "('" . $parent . "')/" . $relationship;
        $ids = [];
        do {
            $response = $engine->execute($auth, new HttpRequest(
                HttpMethod::GET,
                $path,
                ['Accept' => 'application/json'],
                ['$select' => 'RecId', '$orderby' => 'RecId asc', '$top' => '100', '$skip' => (string) count($ids)],
            ));
            $rows = $response->statusCode === 200 ? ($response->json()['value'] ?? null) : null;
            if (!is_array($rows) || !array_is_list($rows) || count($rows) > 100) {
                throw new \UnexpectedValueException('Invalid Ivanti relationship response.');
            }
            foreach ($rows as $row) {
                $id = is_array($row) ? ($row['RecId'] ?? null) : null;
                if (!IvantiJournalReader::isRecId($id) || isset($ids[strtolower($id)]) || count($ids) >= 1000) {
                    throw new \UnexpectedValueException('Invalid or incomplete Ivanti relationship page.');
                }
                $ids[strtolower($id)] = $id;
            }
        } while ($rows !== []);

        return array_values($ids);
    }
}
