<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Tests\Security;

use GlpiPlugin\Uxconnector\Application\Sync\Command\UpdateSyncJobCommand;
use GlpiPlugin\Uxconnector\Application\Sync\Pagination\PaginationStrategyResolver;
use GlpiPlugin\Uxconnector\Application\Sync\Service\ActivateSyncJobService;
use GlpiPlugin\Uxconnector\Application\Sync\Service\CreateSyncJobService;
use GlpiPlugin\Uxconnector\Application\Sync\Service\FieldValueTransformer;
use GlpiPlugin\Uxconnector\Application\Sync\Service\JsonPathValueReader;
use GlpiPlugin\Uxconnector\Application\Sync\Service\UpdateSyncJobService;
use GlpiPlugin\Uxconnector\Application\Template\Service\InstantiateJobTemplateService;
use GlpiPlugin\Uxconnector\Application\Template\Service\TemplateStringResolver;
use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Enum\AuthMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Repository\AuthConfigRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigName;
use GlpiPlugin\Uxconnector\Domain\Shared\Event\EventDispatcherInterface;
use GlpiPlugin\Uxconnector\Domain\Shared\Persistence\TransactionManagerInterface;
use GlpiPlugin\Uxconnector\Domain\Shared\ValueObject\Endpoint;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\InteractionTrigger;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\SyncDirection;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\TargetItemtype;
use GlpiPlugin\Uxconnector\Domain\Sync\Policy\TargetFieldPolicy;
use GlpiPlugin\Uxconnector\Domain\Sync\Repository\SyncJobRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\SyncJobId;
use GlpiPlugin\Uxconnector\Infrastructure\Ivanti\IvantiListPathResolver;
use GlpiPlugin\Uxconnector\Infrastructure\Template\JsonConnectorTemplateRepository;
use GlpiPlugin\Uxconnector\Infrastructure\Template\TemplateFieldTransformProvider;
use PHPUnit\Framework\TestCase;

final class IvantiCatalogTest extends TestCase
{
    private AuthConfig $auth;
    private InstantiateJobTemplateService $instantiate;
    private JsonConnectorTemplateRepository $catalog;
    private SyncJob $job;

    protected function setUp(): void
    {
        $this->auth = AuthConfig::create(
            new AuthConfigName('Ivanti'),
            new Endpoint('https://tenant.example.org/HEAT'),
            AuthMethod::IVANTI_REST_API_KEY,
            connectorId: 'ivanti',
        );
        $connections = $this->createStub(AuthConfigRepositoryInterface::class);
        $connections->method('findById')->willReturn($this->auth);
        $connections->method('exists')->willReturn(true);
        $jobs = $this->createStub(SyncJobRepositoryInterface::class);
        $jobs->method('save')->willReturnCallback(function (SyncJob $job): SyncJob {
            $job->assignId(new SyncJobId(7));
            $this->job = $job;
            return $job;
        });
        $this->catalog = new JsonConnectorTemplateRepository(dirname(__DIR__, 2) . '/resources/connectors');
        $this->instantiate = new InstantiateJobTemplateService(
            $this->catalog,
            new CreateSyncJobService(
                $jobs,
                $connections,
                new TargetFieldPolicy(),
                $this->createStub(TransactionManagerInterface::class),
                $this->createStub(EventDispatcherInterface::class)
            ),
            new ActivateSyncJobService($jobs),
            $connections,
            new TemplateStringResolver(),
        );
    }

    /** @param array<string,string> $overrides */
    private function instantiate(string $id, array $overrides = [], ?int $entity = 0): int
    {
        return $this->instantiate->execute('ivanti', $id, 1, $overrides + [
            'filter' => "RecId eq '11111111111111111111111111111111'",
            'name_field' => 'Name', 'parent_id' => '0', 'collection' => 'CI__Servers',
            'status_map' => 'Logged=1|Closed=6',
        ], $entity, false);
    }

    public function testEachPublishedJobCanBeInstantiatedAndReadWithBoundedParameters(): void
    {
        $connector = $this->catalog->findById('ivanti');
        self::assertNotNull($connector);
        self::assertCount(9, $connector->jobs);
        foreach ($connector->jobs as $template) {
            self::assertSame(7, $this->instantiate($template->id));
            $uri = (new IvantiListPathResolver())->resolve($this->auth, $this->job, $this->job->resourcePath()->value());
            parse_str(parse_url($uri, PHP_URL_QUERY), $params);
            self::assertSame('25', $params['$top']);
            self::assertSame('0', $params['$skip']);
            self::assertSame('RecId asc', $params['$orderby']);
            self::assertSame("RecId eq '11111111111111111111111111111111'", $params['$filter']);
            self::assertStringContainsString('RecId', $params['$select']);
            self::assertSame('draft', $this->job->status()->value);
            self::assertSame('value', $this->job->collectionPath()->value());
        }
    }

    public function testShortServerPageAdvancesByItsActualRowCount(): void
    {
        $this->instantiate('ivanti.incidents.inbound');
        $pagination = (new PaginationStrategyResolver(new JsonPathValueReader()))->resolve($this->job->paginationConfig());
        $next = $pagination->nextPageReference('/api/odata/businessobject/incidents?%24skip=25', [], 4);
        self::assertNotNull($next);
        parse_str(parse_url($next, PHP_URL_QUERY), $params);
        self::assertSame('29', $params['$skip']);
        self::assertNull($pagination->nextPageReference($next, [], 0));
    }

    public function testTicketTitlesCarryTheirOwnBusinessNumberWhileRecIdIdentifiesTheRecord(): void
    {
        $transformer = new FieldValueTransformer(TemplateFieldTransformProvider::extensions());
        $reader = new JsonPathValueReader();
        foreach ([
            ['ivanti.incidents.inbound', 'IncidentNumber', 'INC', 12345],
            ['ivanti.requests.inbound', 'ServiceReqNumber', 'SR', '000123'],
        ] as [$template, $field, $kind, $number]) {
            $this->instantiate($template);
            $mappings = [];
            foreach ($this->job->fieldMappings() as $mapping) {
                $mappings[$mapping->targetField()] = $mapping;
            }
            $row = ['RecId' => str_repeat('a', 32), 'Subject' => '<b>Écran noir</b>', $field => $number];
            $title = $reader->read($row, $mappings['name']->sourceField());
            self::assertSame("[Ivanti $kind $number] Écran noir", $transformer->apply($title, $mappings['name']->transform()));
            self::assertSame($row['RecId'], $reader->read($row, $mappings['externalid']->sourceField()));
            self::assertStringContainsString(',' . $field . ',', $this->job->resourcePath()->value());
            $row[$field] = '<b>123</b>';
            try {
                $transformer->apply($row, $mappings['name']->transform());
                self::fail('Invalid Ivanti reference was accepted.');
            } catch (\UnexpectedValueException $error) {
                self::assertStringContainsString('ticket number', $error->getMessage());
            }
        }
    }

    public function testTicketLevelProjectionAndMappingsUseOnlyConfiguredTenantFields(): void
    {
        $transformer = new FieldValueTransformer();
        foreach (['ivanti.incidents.inbound', 'ivanti.requests.inbound'] as $template) {
            $this->instantiate($template);
            $basePath = $this->job->resourcePath()->value();
            $this->instantiate($template, [
                'impact_field' => 'SiteImpact', 'impact_map' => 'Site=3|Company=5',
                'priority_field' => 'PriorityCode', 'priority_map' => 'P1=6|P2=4',
            ]);
            $uri = (new IvantiListPathResolver())->resolve($this->auth, $this->job, $this->job->resourcePath()->value());
            parse_str(parse_url($uri, PHP_URL_QUERY), $params);
            self::assertSame(substr($basePath, strpos($basePath, '$select=') + strlen('$select=')) . ',SiteImpact,PriorityCode', $params['$select']);
            $mappings = [];
            foreach ($this->job->fieldMappings() as $mapping) {
                $mappings[$mapping->targetField()] = $mapping;
            }
            self::assertArrayNotHasKey('urgency', $mappings);
            self::assertSame('SiteImpact', $mappings['impact']->sourceField());
            self::assertTrue($mappings['impact']->isRequired());
            self::assertSame(5, $transformer->apply('Company', $mappings['impact']->transform()));
            self::assertSame(6, $transformer->apply('P1', $mappings['priority']->transform()));
        }
    }

    public function testRejectsIncompleteUnsafeAndOutOfRangeClassificationOptions(): void
    {
        foreach ([
            ['urgency_field' => 'SupportUrgency'],
            ['impact_map' => 'Site=4'],
            ['impact_field' => 'AttachmentData', 'impact_map' => 'A=4'],
            ['priority_field' => 'Name,Other', 'priority_map' => 'A=5'],
            ['impact_field' => 'BusinessImpact', 'impact_map' => 'Full=6'],
            ['urgency_field' => 'SupportUrgency', 'urgency_map' => 'Now=0'],
            ['priority_field' => 'Sev', 'priority_map' => 'P1=6|P1=5'],
            ['priority_field' => 'Sev', 'priority_map' => '*=4'],
        ] as $options) {
            try {
                $this->instantiate('ivanti.incidents.inbound', $options);
                self::fail('Unsafe ticket level mapping was accepted.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('Ivanti', $exception->getMessage());
            }
        }
    }

    public function testExplicitRequestCategoryIsIncludedInProjection(): void
    {
        $this->instantiate('ivanti.requests.inbound', ['category_field' => 'Category_Valid']);
        $uri = (new IvantiListPathResolver())->resolve($this->auth, $this->job, $this->job->resourcePath()->value());
        parse_str(parse_url($uri, PHP_URL_QUERY), $params);
        self::assertContains('Category_Valid', explode(',', $params['$select']));
        self::assertFalse($this->job->paginationConfig()->option('ivanti_download_attachments'));
    }

    public function testExternalUrlCannotBeUsedAsDynamicCollectionName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->instantiate('ivanti.printers.inbound', ['collection' => 'https://other.invalid/example']);
    }

    public function testStatusMappingRejectsBroadFallbackAndInvalidStatus(): void
    {
        foreach (['Logged=1|*=1', 'Logged=9', 'Logged=1|Logged=5', 'none'] as $map) {
            try {
                $this->instantiate('ivanti.incidents.inbound', ['status_map' => $map]);
                self::fail('Invalid lifecycle map was accepted.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('status', $exception->getMessage());
            }
        }
        $this->instantiate('ivanti.incidents.inbound', ['ivanti_update_linked_status' => 'true']);
        self::assertTrue($this->job->paginationConfig()->option('ivanti_update_linked_status'));
        self::assertFalse($this->job->paginationConfig()->option('ivanti_import_ci_links'));
    }

    public function testEditorCannotReassignJobToAnotherIdentityOrAnUnscopedOperation(): void
    {
        $this->instantiate('ivanti.incidents.inbound');
        $job = $this->job;
        $jobs = $this->createStub(SyncJobRepositoryInterface::class);
        $jobs->method('findById')->willReturn($job);
        $connections = $this->createStub(AuthConfigRepositoryInterface::class);
        $connections->method('findById')->willReturn($this->auth);
        $update = new UpdateSyncJobService(
            $jobs,
            $connections,
            new TargetFieldPolicy(),
            $this->createStub(TransactionManagerInterface::class),
        );
        foreach ([
            ['externalObjectType' => 'ivanti_request'],
            ['entityAssignmentStrategy' => null],
            ['triggerType' => InteractionTrigger::WEBHOOK],
            ['direction' => SyncDirection::OUTBOUND],
            ['templateTarget' => TargetItemtype::USER],
        ] as $mutation) {
            $cmd = new UpdateSyncJobCommand(
                $job->id(),
                $job->name(),
                $job->authConfigReference(),
                $mutation['direction'] ?? $job->direction(),
                $job->resourcePath(),
                $mutation['templateTarget'] ?? $job->targetItemtype(),
                $job->matchField(),
                $job->externalIdField(),
                $job->fieldMappings(),
                array_key_exists('entityAssignmentStrategy', $mutation) ? null : $job->entityAssignmentStrategy(),
                $job->collectionPath(),
                $job->paginationConfig(),
                $mutation['triggerType'] ?? $job->triggerType(),
                $mutation['externalObjectType'] ?? $job->externalObjectType(),
                $job->outboundConfig(),
            );
            try {
                $update->execute($cmd);
                self::fail('Invalid job mutation was accepted.');
            } catch (\InvalidArgumentException|\DomainException) {
                self::assertSame('ivanti_incident', $job->externalObjectType());
                self::assertSame(SyncDirection::INBOUND, $job->direction());
            }
        }
    }

    public function testTicketReadRejectsAnEditedBinaryProjectionOrCollection(): void
    {
        $this->instantiate('ivanti.incidents.inbound');
        $resolver = new IvantiListPathResolver();
        foreach ([
            '/api/odata/businessobject/attachments?$select=RecId',
            '/api/odata/businessobject/incidents?$select=RecId,AttachmentData',
            '/api/odata/businessobject/servicereqs?$select=RecId',
        ] as $path) {
            try {
                $resolver->resolve($this->auth, $this->job, $path);
                self::fail('Unsafe ticket projection was accepted.');
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('Ivanti', $exception->getMessage());
            }
        }
    }

    public function testIvantiJobsRequireExplicitTargetEntityIncludingRoot(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->instantiate('ivanti.teams.inbound', [], null);
    }
}
