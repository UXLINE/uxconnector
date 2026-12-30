<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Tests\Security;

use GlpiPlugin\Uxconnector\Domain\Sync\Entity\ObjectLink;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\TargetItemtype;
use GlpiPlugin\Uxconnector\Domain\Sync\Repository\ObjectLinkRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\AuthConfigReference;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ExternalId;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\MatchField;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ReconciliationContext;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\SyncJobId;
use GlpiPlugin\Uxconnector\Infrastructure\Sync\Writer\GlpiItemWriter;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class IvantiTicketIdentityTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testInitialReconciliationScopesNativeIdByConnectionAndObjectType(): void
    {
        class_alias(IvantiIdentityTestDatabase::class, 'DBmysql');
        class_alias(IvantiIdentityTestTicket::class, 'Ticket');
        class_alias(IvantiIdentityTestEntity::class, 'Entity');
        $recId = str_repeat('A', 32);
        IvantiIdentityTestTicket::$rows = [['id' => 1, 'externalid' => $recId, 'entities_id' => 3]];
        $links = $this->createMock(ObjectLinkRepositoryInterface::class);
        $links->method('findByExternalId')->willReturn(null); // Exercise first reconciliation on every pass.
        $links->expects(self::exactly(4))->method('save')->willReturnCallback(static function (ObjectLink $link) use ($recId) {
            self::assertSame($recId, $link->externalId()->value());
            self::assertNotSame(1, $link->itemId());
            return $link;
        });
        $writer = new GlpiItemWriter(new IvantiIdentityTestDatabase(), $links);
        $sources = [[1, 'ivanti_incident'], [2, 'ivanti_incident'], [1, 'ivanti_request'], [1, 'ivanti_incident']];
        foreach ($sources as [$connection, $type]) {
            $context = new ReconciliationContext(
                new SyncJobId(1),
                new AuthConfigReference($connection),
                TargetItemtype::TICKET,
                new MatchField('externalid'),
                new ExternalId($recId),
                $type,
                3,
            );
            self::assertTrue($writer->write($context, ['externalid' => $recId, 'name' => 'Ticket']));
        }
        self::assertSame([
            $recId,
            'ivanti:1:ivanti_incident:' . strtolower($recId),
            'ivanti:2:ivanti_incident:' . strtolower($recId),
            'ivanti:1:ivanti_request:' . strtolower($recId),
        ], array_column(IvantiIdentityTestTicket::$rows, 'externalid'));
    }
}

final class IvantiIdentityTestDatabase
{
    public function request(array $query): array
    {
        return array_filter(
            IvantiIdentityTestTicket::$rows,
            static fn (array $row): bool => array_diff_assoc($query['WHERE'], $row) === [],
        );
    }
}

final class IvantiIdentityTestEntity
{
    public function getFromDB(int $id): bool
    {
        return $id === 3;
    }
}

final class IvantiIdentityTestTicket extends \CommonDBTM
{
    public static array $rows = [];
    public array $fields = [];

    public function getTable(): string
    {
        return 'glpi_tickets';
    }

    public function getFromDB(int $id): bool
    {
        $this->fields = self::$rows[$id - 1] ?? [];
        return $this->fields !== [];
    }

    public function add(array $data): int
    {
        $id = count(self::$rows) + 1;
        self::$rows[] = $data + ['id' => $id];
        return $id;
    }
}
