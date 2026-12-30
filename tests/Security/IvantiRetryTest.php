<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Tests\Security;

use GlpiPlugin\Uxconnector\Application\Sync\Retry\RetrySourceRecordRefresherInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Enum\AuthMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpEngineInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpRequest;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpResponse;
use GlpiPlugin\Uxconnector\Domain\Engine\Repository\AuthConfigRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigName;
use GlpiPlugin\Uxconnector\Domain\Shared\ValueObject\Endpoint;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncFailure;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\SyncDirection;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\SyncErrorCategory;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\TargetItemtype;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\AuthConfigReference;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\EntityAssignmentStrategy;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ExternalIdField;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\FieldMapping;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\MatchField;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\PaginationConfig;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ResourcePath;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\SyncExecutionId;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\SyncJobId;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\SyncJobName;
use GlpiPlugin\Uxconnector\Infrastructure\Ivanti\IvantiRetrySourceRecordRefresher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IvantiRetryTest extends TestCase
{
    private const SOURCE_ID = '0000000000000000000000000000000a';
    private const SCOPE = "Status eq 'Logged' or Status eq 'Active'";

    public static function responses(): array
    {
        $current = ['RecId' => self::SOURCE_ID, 'Subject' => 'Current'];
        return [
            'current source data' => [[$current], $current],
            'record left scope' => [[], null],
            'different source id' => [[['RecId' => '0000000000000000000000000000000b']], null],
        ];
    }

    #[DataProvider('responses')]
    public function testRetryReadsOneRecordUnderTheCurrentFilter(array $rows, ?array $expected): void
    {
        $auth = AuthConfig::create(new AuthConfigName('QA'), new Endpoint('https://qa.example'), AuthMethod::IVANTI_REST_API_KEY, connectorId: 'ivanti');
        $auth->markTesting();
        $auth->activate();
        $connections = $this->createStub(AuthConfigRepositoryInterface::class);
        $connections->method('findById')->willReturn($auth);
        $engine = $this->createMock(HttpEngineInterface::class);
        $engine->expects(self::once())->method('execute')->willReturnCallback(
            function (AuthConfig $auth, HttpRequest $request) use ($rows): HttpResponse {
                self::assertSame('/api/odata/businessobject/incidents', $request->path);
                self::assertSame([
                    '$select' => 'RecId,Subject',
                    '$filter' => '(' . self::SCOPE . ") and RecId eq '" . self::SOURCE_ID . "'",
                    '$top' => '1',
                ], $request->queryParameters);
                return new HttpResponse(200, [], json_encode(['value' => $rows], JSON_THROW_ON_ERROR));
            },
        );
        $fallback = $this->createMock(RetrySourceRecordRefresherInterface::class);
        $fallback->expects(self::never())->method('refresh');
        $refresher = new IvantiRetrySourceRecordRefresher($connections, $engine, $fallback);
        $job = SyncJob::create(
            new SyncJobName('Ivanti incidents'),
            new AuthConfigReference(1),
            SyncDirection::INBOUND,
            new ResourcePath('/api/odata/businessobject/incidents?$select=RecId,Subject'),
            TargetItemtype::TICKET,
            new MatchField('externalid'),
            new ExternalIdField('RecId'),
            [new FieldMapping('RecId', 'externalid', true)],
            entityAssignmentStrategy: EntityAssignmentStrategy::fixed(4),
            paginationConfig: PaginationConfig::fromArray('count_offset', [
                'offset_request_parameter' => '$skip', 'page_size' => '25', 'ivanti_filter' => self::SCOPE,
            ]),
            templateId: 'ivanti.incidents.inbound',
            externalObjectType: 'ivanti_incident',
        );
        $failure = new SyncFailure(
            new SyncExecutionId(1),
            new SyncJobId(1),
            'ivanti_incident',
            self::SOURCE_ID,
            null,
            'Ticket',
            null,
            'import',
            'failed',
            SyncErrorCategory::POST_PROCESSING,
            null,
            'Import failed',
            null,
            '{"Subject":"Stale"}',
            1,
            1,
            null,
        );
        if ($expected === null) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('outside the job filter');
        }
        self::assertSame($expected, $refresher->refresh($job, $failure));
    }
}
