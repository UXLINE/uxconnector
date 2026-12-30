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

/** Project note/email text explicitly; never request a journal attachment or follow a response URL. */
final class IvantiJournalReader
{
    private const PAGE_SIZE = 25;
    private const MAX_PAGES = 400;

    public function __construct(private readonly HttpEngineInterface $engine)
    {
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function read(AuthConfig $auth, string $parent, string $parentType, bool $email): \Generator
    {
        if (!self::isRecId($parent) || !in_array($parentType, ['Incident', 'ServiceReq'], true)) {
            throw new \InvalidArgumentException('Invalid Ivanti journal parent.');
        }

        $collection = $email ? 'Journal__Emails' : 'Journal__Notess';
        $body = $email ? 'EmailBody' : 'NotesBody';
        $select = ['RecId', 'ParentLink_RecID', 'ParentLink_Category', 'Subject', 'CreatedBy',
            'CreatedDateTime', 'PublishToWeb', $body];
        $filter = "ParentLink_RecID eq '$parent' and ParentLink_Category eq '$parentType'";
        $skip = 0;
        $seen = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->engine->execute($auth, new HttpRequest(
                HttpMethod::GET,
                '/api/odata/businessobject/' . $collection,
                ['Accept' => 'application/json'],
                ['$select' => implode(',', $select), '$filter' => $filter, '$orderby' => 'RecId asc',
                    '$top' => (string) self::PAGE_SIZE, '$skip' => (string) $skip],
            ));
            if (!$response->isSuccessful()) {
                throw new \RuntimeException('Ivanti journal read failed.');
            }
            $rows = $response->json()['value'] ?? null;
            if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::PAGE_SIZE) {
                throw new \UnexpectedValueException('Invalid Ivanti journal page.');
            }
            if ($rows === []) {
                return;
            }

            foreach ($rows as $row) {
                if (!is_array($row) || !self::isRecId($row['RecId'] ?? null)
                    || !self::isRecId($row['ParentLink_RecID'] ?? null)
                    || strcasecmp($row['ParentLink_RecID'], $parent) !== 0
                    || ($row['ParentLink_Category'] ?? null) !== $parentType
                    || isset($seen[strtolower($row['RecId'])])
                    || !array_key_exists($body, $row)
                    || (isset($row[$body]) && !is_string($row[$body]))
                    || array_diff(array_filter(array_keys($row), static fn ($key) => !str_starts_with((string) $key, '@odata.')), $select) !== []) {
                    throw new \UnexpectedValueException('Ivanti journal projection, identity or parent mismatch.');
                }
                $seen[strtolower($row['RecId'])] = true;
                $row['body'] = $row[$body] ?? '';
                unset($row[$body]);
                yield $row;
            }
            $skip += count($rows);
        }
        throw new \RuntimeException('Ivanti journal page limit reached.');
    }

    public static function isRecId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{32}$/iD', $value) === 1;
    }
}
