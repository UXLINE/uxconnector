<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Tests\Security;

use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Enum\AuthMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpEngineInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpResponse;
use GlpiPlugin\Uxconnector\Domain\Engine\Repository\AuthConfigRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigId;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigName;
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
use GlpiPlugin\Uxconnector\Infrastructure\Ivanti\IvantiRelatedIds;
use GlpiPlugin\Uxconnector\Infrastructure\Ivanti\IvantiTeamMembershipProcessor;
use GlpiPlugin\Uxconnector\Infrastructure\Ivanti\IvantiTicketRelations;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IvantiRelationsTest extends TestCase
{
    private AuthConfig $auth;
    private const PARENT = '00000000000000000000000000000001';
    private const CHILD = '00000000000000000000000000000002';

    protected function setUp(): void
    {
        require __DIR__ . '/ivanti_relation_models.php';
        $this->auth = AuthConfig::create(new AuthConfigName('QA'), new Endpoint('https://qa.example'), AuthMethod::IVANTI_REST_API_KEY, connectorId: 'ivanti');
        $this->auth->assignId(new AuthConfigId(1));
        $this->auth->markTesting();
        $this->auth->activate();
    }

    private function job(string $template, string $kind, TargetItemtype $target, array $options): SyncJob
    {
        return SyncJob::create(
            new SyncJobName('Scope'),
            new AuthConfigReference(1),
            SyncDirection::INBOUND,
            new ResourcePath('/records'),
            $target,
            new MatchField('name'),
            new ExternalIdField('RecId'),
            [new FieldMapping('Subject', 'name')],
            EntityAssignmentStrategy::fixed(3),
            paginationConfig: PaginationConfig::fromArray('none', $options),
            templateId: $template,
            externalObjectType: $kind
        );
    }

    private function links(array $types): ObjectLinkRepositoryInterface
    {
        $links = $this->createStub(ObjectLinkRepositoryInterface::class);
        $links->method('findByExternalId')->willReturnCallback(static function ($ref, $kind, $id) use ($types) {
            if ($ref->value() !== 1 || !isset($types[$kind][$id->value()])) {
                return null;
            }
            [$type, $target] = $types[$kind][$id->value()];
            return ObjectLink::create(new SyncJobId(10), $ref, $id, $type, $target, $kind);
        });
        return $links;
    }

    private function pages(array ...$pages): HttpEngineInterface
    {
        $engine = $this->createMock(HttpEngineInterface::class);
        if ($pages === []) {
            $engine->expects(self::never())->method('execute');
        } else {
            $responses = array_map(static fn ($rows) => new HttpResponse(200, [], json_encode(['value' => $rows], JSON_THROW_ON_ERROR)), $pages);
            $engine->expects(self::exactly(count($pages)))->method('execute')->willReturnOnConsecutiveCalls(...$responses);
        }
        return $engine;
    }

    public function testActorsCategoriesAndReplaysConserveLocalAssignments(): void
    {
        $links = $this->links(['ivanti_incident' => [self::PARENT => [TargetItemtype::TICKET, 5]],
            'ivanti_team' => [self::CHILD => [TargetItemtype::GROUP, 7]], 'ivanti_employee' => [self::CHILD => [TargetItemtype::USER, 8]],
            'ivanti_category' => [self::CHILD => [TargetItemtype::ITIL_CATEGORY, 9]]]);
        $job = $this->job('ivanti.incidents.inbound', 'ivanti_incident', TargetItemtype::TICKET, []);
        $service = new IvantiTicketRelations($links, $this->pages());
        $ticket = new \Ticket();
        $ticket->fields = ['id' => 5, 'entities_id' => 3, 'itilcategories_id' => 0];
        \IvantiTestModel::$rows = [
            'Group' => [7 => ['id' => 7, 'entities_id' => 3, 'is_assign' => 1]],
            'User' => [8 => ['id' => 8, 'is_active' => 1]],
            'ITILCategory' => [9 => ['id' => 9, 'entities_id' => 3, 'is_incident' => 1]],
            'Ticket_User' => [1 => ['tickets_id' => 5, 'type' => 2, 'users_id' => 55]],
        ];
        $source = ['RecId' => self::PARENT, 'OwnerTeam_Valid' => self::CHILD, 'Owner_Valid' => self::CHILD, 'ProfileLink_RecID' => self::CHILD, 'Category_Valid' => self::CHILD];
        self::assertTrue($service->apply($job, $this->auth, $source, $ticket));
        self::assertTrue($service->apply($job, $this->auth, $source, $ticket));
        self::assertSame(9, $ticket->fields['itilcategories_id']);
        self::assertCount(2, \IvantiTestModel::$rows['Ticket_User']);
        self::assertSame(55, \IvantiTestModel::$rows['Ticket_User'][1]['users_id']);
        self::assertCount(1, \IvantiTestModel::$rows['Group_Ticket']);
        self::assertTrue(\IvantiTestModel::$rows['Group_Ticket'][1]['_from_object']);
    }

    public function testForeignEntityNeverCreatesTicketLink(): void
    {
        $links = $this->links(['ivanti_incident' => [self::PARENT => [TargetItemtype::TICKET, 5]],
            'ivanti_ci' => [self::CHILD => [TargetItemtype::COMPUTER, 7]]]);
        $job = $this->job('ivanti.incidents.inbound', 'ivanti_incident', TargetItemtype::TICKET, ['ivanti_import_ci_links' => true]);
        $service = new IvantiTicketRelations($links, $this->pages([['RecId' => self::CHILD]], []));
        $ticket = new \Ticket();
        $ticket->fields = ['id' => 5, 'entities_id' => 3];
        \IvantiTestModel::$rows = ['Computer' => [7 => ['id' => 7, 'entities_id' => 4]]];
        self::assertFalse($service->apply($job, $this->auth, ['RecId' => self::PARENT], $ticket));
        self::assertArrayNotHasKey('Item_Ticket', \IvantiTestModel::$rows);
    }

    public function testKnownCiIsLinkedOnceAndRequestUsesItsOwnCategory(): void
    {
        $links = $this->links([
            'ivanti_incident' => [self::PARENT => [TargetItemtype::TICKET, 5]],
            'ivanti_request' => [self::PARENT => [TargetItemtype::TICKET, 6]],
            'ivanti_request_category' => [self::CHILD => [TargetItemtype::ITIL_CATEGORY, 9]],
            'ivanti_ci' => [self::CHILD => [TargetItemtype::COMPUTER, 7]],
        ]);
        $ticket = new \Ticket();
        $ticket->fields = ['id' => 5, 'entities_id' => 3];
        \IvantiTestModel::$rows = [
            'Computer' => [7 => ['id' => 7, 'entities_id' => 3]],
            'ITILCategory' => [9 => ['id' => 9, 'entities_id' => 3, 'is_request' => 1]],
        ];
        $source = ['RecId' => self::PARENT];
        $page = [['RecId' => self::CHILD]];
        $incident = $this->job('ivanti.incidents.inbound', 'ivanti_incident', TargetItemtype::TICKET, ['ivanti_import_ci_links' => true]);
        $service = new IvantiTicketRelations($links, $this->pages($page, [], $page, []));
        self::assertTrue($service->apply($incident, $this->auth, $source, $ticket));
        self::assertTrue($service->apply($incident, $this->auth, $source, $ticket));
        self::assertCount(1, \IvantiTestModel::$rows['Item_Ticket']);
        $ticket->fields['id'] = 6;
        $request = $this->job('ivanti.requests.inbound', 'ivanti_request', TargetItemtype::TICKET, ['ivanti_request_category_field' => 'OfferCategoryId']);
        self::assertTrue((new IvantiTicketRelations($links, $this->pages()))->apply($request, $this->auth, $source + ['OfferCategoryId' => self::CHILD], $ticket));
        self::assertSame(9, $ticket->fields['itilcategories_id']);
    }

    public function testRepeatedCiPageIsRejectedBeforeWritingAnyLinks(): void
    {
        $page = [['RecId' => self::CHILD]];
        $this->expectException(\UnexpectedValueException::class);
        IvantiRelatedIds::read($this->pages($page, $page), $this->auth, 'incidents', self::PARENT, 'IncidentAssociatesCI');
    }

    public function testMembershipDefaultsOffAndReplaysOnlyWithinEntity(): void
    {
        $links = $this->links(['ivanti_team' => [self::PARENT => [TargetItemtype::GROUP, 5]],
            'ivanti_employee' => [self::CHILD => [TargetItemtype::USER, 8]]]);
        $connections = $this->createStub(AuthConfigRepositoryInterface::class);
        $connections->method('findById')->willReturn($this->auth);
        $job = $this->job('ivanti.teams.inbound', 'ivanti_team', TargetItemtype::GROUP, []);
        $source = ['RecId' => self::PARENT];
        $id = new ExternalId(self::PARENT);
        self::assertTrue((new IvantiTeamMembershipProcessor($links, $connections, $this->pages()))->process($job, $source, $id));

        $job = $this->job('ivanti.teams.inbound', 'ivanti_team', TargetItemtype::GROUP, ['ivanti_member_relation' => 'TeamHasEmployees']);
        $service = new IvantiTeamMembershipProcessor($links, $connections, $this->pages([['RecId' => self::CHILD]], [], [['RecId' => self::CHILD]], []));
        \IvantiTestModel::$rows = ['Group' => [5 => ['id' => 5, 'entities_id' => 3]], 'User' => [8 => ['id' => 8, 'is_active' => 1]]];
        self::assertTrue($service->process($job, $source, $id));
        self::assertTrue($service->process($job, $source, $id));
        self::assertCount(1, \IvantiTestModel::$rows['Group_User']);
        self::assertSame(0, \IvantiTestModel::$rows['Group_User'][1]['is_manager']);
        \IvantiTestModel::$rows['Group'][5]['entities_id'] = 1;
        self::assertFalse($service->process($job, $source, $id));
    }
}
