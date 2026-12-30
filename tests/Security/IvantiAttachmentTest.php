<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Tests\Security;

use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Enum\AuthMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpEngineInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpRequest;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpResponse;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigId;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigName;
use GlpiPlugin\Uxconnector\Domain\Shared\Persistence\TransactionManagerInterface;
use GlpiPlugin\Uxconnector\Domain\Shared\ValueObject\Endpoint;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\ObjectLink;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\SyncDirection;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\TargetItemtype;
use GlpiPlugin\Uxconnector\Domain\Sync\Repository\ObjectLinkRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\AuthConfigReference;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\EntityAssignmentStrategy;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ExternalId;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ExternalIdField;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\FieldMapping;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\MatchField;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\PaginationConfig;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ResourcePath;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\SyncJobId;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\SyncJobName;
use GlpiPlugin\Uxconnector\Infrastructure\Ivanti\IvantiAttachmentImporter;
use GlpiPlugin\Uxconnector\Presentation\Sync\Controller\JobScheduleRequestParser;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IvantiAttachmentTest extends TestCase
{
    private const PARENT = '0000000000000000000000000000000a';
    private const FIRST = '0000000000000000000000000000000b';
    private const SECOND = '0000000000000000000000000000000c';

    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/ivanti-attachment-glpi.php';
    }

    private function job(mixed $flag = null): SyncJob
    {
        $job = SyncJob::create(
            new SyncJobName('Ivanti incidents'),
            new AuthConfigReference(1),
            SyncDirection::INBOUND,
            new ResourcePath('/api/odata/businessobject/incidents'),
            TargetItemtype::TICKET,
            new MatchField('externalid'),
            new ExternalIdField('RecId'),
            [new FieldMapping('RecId', 'externalid', true)],
            entityAssignmentStrategy: EntityAssignmentStrategy::fixed(4),
            paginationConfig: PaginationConfig::fromArray('none', $flag === null ? [] : ['ivanti_download_attachments' => $flag]),
            templateId: 'ivanti.incidents.inbound',
            externalObjectType: 'ivanti_incident',
        );
        $job->assignId(new SyncJobId(1));
        return $job;
    }

    private function auth(): AuthConfig
    {
        $auth = AuthConfig::create(
            new AuthConfigName('Ivanti'),
            new Endpoint('https://recette.example'),
            AuthMethod::IVANTI_REST_API_KEY,
            connectorId: 'ivanti'
        );
        $auth->assignId(new AuthConfigId(1));
        $auth->markTesting();
        $auth->activate();
        return $auth;
    }

    public function testOptInMustBeExplicitAndTyped(): void
    {
        $config = PaginationConfig::none();
        $parser = new JobScheduleRequestParser();
        $form = ['schedule_options_present' => '1', 'ivanti_attachment_option_present' => '1'];
        self::assertTrue($parser->apply($config, $form + ['ivanti_download_attachments' => '1'])->option('ivanti_download_attachments'));
        self::assertFalse($parser->apply($config, $form)->option('ivanti_download_attachments'));

        $http = $this->createMock(HttpEngineInterface::class);
        $http->expects(self::never())->method('execute');
        $links = $this->createMock(ObjectLinkRepositoryInterface::class);
        $links->expects(self::never())->method('findByExternalId');
        $importer = new IvantiAttachmentImporter($http, $links, $this->createStub(TransactionManagerInterface::class));
        foreach ([null, false, 'true', '1', 1] as $disabled) {
            self::assertTrue($importer->import($this->job($disabled), $this->auth(), self::PARENT, new \Ticket()));
        }
    }

    public function testCrossEntityOrUnlinkedParentMakesNoRequest(): void
    {
        $http = $this->createMock(HttpEngineInterface::class);
        $http->expects(self::never())->method('execute');
        $importer = new IvantiAttachmentImporter(
            $http,
            $this->createStub(ObjectLinkRepositoryInterface::class),
            $this->createStub(TransactionManagerInterface::class)
        );
        $ticket = new \Ticket();
        $ticket->fields = ['id' => 2, 'entities_id' => 9];
        self::assertFalse($importer->import($this->job(true), $this->auth(), self::PARENT, $ticket));
        $ticket->fields['entities_id'] = 4;
        self::assertFalse($importer->import($this->job(true), $this->auth(), self::PARENT, $ticket));
    }

    public function testInvalidFileOnPrivateJournalCannotCreateDocumentOrCreateAnotherFollowup(): void
    {
        $job = $this->job(true);
        $auth = $this->auth();
        $ticket = new \Ticket();
        $ticket->fields = ['id' => 3, 'entities_id' => 4];
        $followup = new \ITILFollowup();
        $followup->fields = ['id' => 6, 'items_id' => 3, 'itemtype' => 'Ticket', 'is_private' => 1];

        $links = $this->createStub(ObjectLinkRepositoryInterface::class);
        $links->method('findByExternalId')->willReturnCallback(static function ($ref, $type, $id) use ($job) {
            if ($type === 'ivanti_journal' && $id->value() === self::PARENT) {
                return ObjectLink::create($job->id(), $ref, $id, TargetItemtype::ITIL_FOLLOWUP, 6, $type);
            }
            return null;
        });
        $bytes = 0;
        $http = $this->createStub(HttpEngineInterface::class);
        $http->method('execute')->willReturnCallback(static function ($auth, HttpRequest $request) use (&$bytes) {
            if ($request->path === '/api/rest/Attachment') {
                $bytes++;
                return new HttpResponse(200, [], $bytes === 1 ? str_repeat('x', 1024 * 1024 + 1) : '<html>error</html>');
            }
            $rows = $request->queryParameters['$skip'] === '0' ? [
                ['RecId' => self::FIRST, 'ParentLink_RecID' => self::PARENT, 'ATTACHNAME' => 'document.txt'],
                ['RecId' => self::SECOND, 'ParentLink_RecID' => self::PARENT, 'ATTACHNAME' => 'description.txt'],
            ] : [];
            return new HttpResponse(200, [], json_encode(['value' => $rows], JSON_THROW_ON_ERROR));
        });
        $importer = new IvantiAttachmentImporter($http, $links, $this->createStub(TransactionManagerInterface::class));
        self::assertFalse($importer->import($job, $auth, self::PARENT, $ticket, $followup));
        self::assertSame(2, $bytes);
        self::assertSame([], \Document::$rows);
        self::assertSame([], \ITILFollowup::$rows);
        self::assertStringNotContainsString('document.txt', $importer->lastErrorMessage());
        self::assertStringNotContainsString('description.txt', $importer->lastErrorMessage());
    }

    public function testInterruptedImportReplaysOnlyTheMissingFileAndKeepsRootFilesPrivate(): void
    {
        $job = $this->job(true);
        $auth = $this->auth();
        $ticket = new \Ticket();
        $ticket->fields = ['id' => 2, 'entities_id' => 4];
        $links = $this->createStub(ObjectLinkRepositoryInterface::class);
        $memory = ['ivanti_incident:' . self::PARENT => ObjectLink::create(
            $job->id(),
            $job->authConfigReference(),
            new ExternalId(self::PARENT),
            TargetItemtype::TICKET,
            2,
            'ivanti_incident'
        )];
        $links->method('findByExternalId')->willReturnCallback(static function ($ref, $type, $id) use (&$memory) {
            return $memory[$type . ':' . $id->value()] ?? null;
        });
        $links->method('save')->willReturnCallback(static function ($link) use (&$memory) {
            return $memory[$link->externalObjectType() . ':' . $link->externalId()->value()] = $link;
        });
        $downloads = [];
        $available = false;
        $http = $this->createStub(HttpEngineInterface::class);
        $http->method('execute')->willReturnCallback(static function ($auth, HttpRequest $request) use (&$available, &$downloads) {
            if ($request->path === '/api/odata/businessobject/attachments') {
                self::assertSame("ParentLink_RecID eq '" . self::PARENT . "'", $request->queryParameters['$filter']);
                $rows = [];
                if ($request->queryParameters['$skip'] === '0') {
                    foreach ([self::FIRST, self::SECOND] as $id) {
                        $rows[] = ['RecId' => $id, 'ParentLink_RecID' => self::PARENT, 'ATTACHNAME' => 'résultat.txt'];
                    }
                }
                return new HttpResponse(200, [], json_encode(['value' => $rows], JSON_THROW_ON_ERROR));
            }
            self::assertSame('/api/rest/Attachment', $request->path);
            $id = $request->queryParameters['ID'];
            $downloads[] = $id;
            return new HttpResponse($id === self::SECOND && !$available ? 503 : 200, [], 'Ivanti document ' . $id);
        });
        $importer = new IvantiAttachmentImporter($http, $links, $this->createStub(TransactionManagerInterface::class));
        self::assertFalse($importer->import($job, $auth, self::PARENT, $ticket), $importer->lastErrorMessage());
        self::assertCount(1, \Document::$rows);
        self::assertCount(1, \ITILFollowup::$rows);
        $available = true;
        self::assertTrue($importer->import($job, $auth, self::PARENT, $ticket), $importer->lastErrorMessage());
        self::assertTrue($importer->import($job, $auth, self::PARENT, $ticket));
        self::assertSame([self::FIRST, self::SECOND, self::SECOND], $downloads);
        self::assertCount(2, \Document::$rows);
        self::assertCount(1, \ITILFollowup::$rows);
        self::assertSame(1, \ITILFollowup::$rows[1]['is_private']);
        self::assertSame(2, \ITILFollowup::$rows[1]['items_id']);
        self::assertSame(['ITILFollowup', 'ITILFollowup'], array_column(\Document_Item::$rows, 'itemtype'));
        self::assertSame([1, 1], array_column(\Document_Item::$rows, 'items_id'));
        self::assertSame([1, 2], array_column(\Document_Item::$rows, 'documents_id'));
        self::assertSame(['résultat.txt', 'résultat.txt'], array_column(\Document::$rows, 'name'));
        self::assertSame([], glob(GLPI_TMP_DIR . '/uxc-iv-*'));
    }
}
