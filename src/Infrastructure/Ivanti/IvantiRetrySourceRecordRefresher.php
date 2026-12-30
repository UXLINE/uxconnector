<?php

/**
 * @copyright HELPLINE
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Ivanti;

use GlpiPlugin\Uxconnector\Application\Sync\Retry\RetrySourceRecordRefresherInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpEngineInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpRequest;
use GlpiPlugin\Uxconnector\Domain\Engine\Repository\AuthConfigRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigId;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncFailure;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;

/** Replay under the current job scope and permissions, without retaining a second copy of ITSM data. */
final class IvantiRetrySourceRecordRefresher implements RetrySourceRecordRefresherInterface
{
    public function __construct(
        private readonly AuthConfigRepositoryInterface $connections,
        private readonly HttpEngineInterface $engine,
        private readonly RetrySourceRecordRefresherInterface $otherSources,
    ) {
    }

    public function refresh(SyncJob $syncJob, SyncFailure $failure): ?array
    {
        $resolver = new IvantiListPathResolver();
        if (!$resolver->supports($syncJob)) {
            return $this->otherSources->refresh($syncJob, $failure);
        }
        $id = $failure->sourceId;
        $auth = $this->connections->findById(new AuthConfigId($syncJob->authConfigReference()->value()));
        if (!IvantiJournalReader::isRecId($id) || $auth === null || !$auth->isUsable() || $auth->connectorId() !== 'ivanti'
            || $failure->sourceType !== $syncJob->externalObjectType()) {
            throw new \RuntimeException('Ivanti retry identity or connection is unavailable.');
        }
        $resolved = $resolver->resolve($auth, $syncJob, $syncJob->resourcePath()->value());
        [$collection, $query] = explode('?', $resolved, 2);
        parse_str($query, $params);
        $scope = $params['$filter'];
        // Simple conjunctions also work on tenants using the original OData implementation.
        if (preg_match('/\bor\b/i', $scope)) {
            $scope = '(' . $scope . ')';
        }
        $response = $this->engine->execute($auth, new HttpRequest(
            HttpMethod::GET,
            $collection,
            ['Accept' => 'application/json'],
            ['$select' => $params['$select'], '$filter' => $scope . " and RecId eq '$id'", '$top' => '1'],
        ));
        if (!$response->isSuccessful()) {
            throw new \RuntimeException('Ivanti retry read failed.');
        }
        $rows = $response->json()['value'] ?? null;
        if (!is_array($rows) || count($rows) !== 1 || !IvantiJournalReader::isRecId($rows[0]['RecId'] ?? null)
            || strcasecmp($rows[0]['RecId'], $id) !== 0) {
            throw new \RuntimeException('Ivanti retry record outside the job filter or unavailable.');
        }
        return $rows[0];
    }
}
