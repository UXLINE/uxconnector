<?php

/**
 * @copyright HELPLINE
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Ivanti;

use CommonDBTM;
use CommonITILActor;
use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpEngineInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\TargetItemtype;
use GlpiPlugin\Uxconnector\Domain\Sync\Repository\ObjectLinkRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ExternalId;
use Group;
use Group_Ticket;
use Item_Ticket;
use Profile_User;
use Ticket;
use Ticket_User;
use User;

/** Resolves imported Ivanti references within the ticket's entity before each native GLPI write. */
final class IvantiTicketRelations
{
    private const ASSETS = [
        TargetItemtype::COMPUTER, TargetItemtype::NETWORK_EQUIPMENT, TargetItemtype::PRINTER,
        TargetItemtype::PHONE, TargetItemtype::MONITOR, TargetItemtype::PERIPHERAL,
    ];

    private string $error = '';

    public function __construct(
        private readonly ObjectLinkRepositoryInterface $objectLinks,
        private readonly HttpEngineInterface $httpEngine,
    ) {
    }

    public function lastError(): string
    {
        return $this->error;
    }

    /** @param array<string,mixed> $source */
    public function apply(SyncJob $job, AuthConfig $auth, array $source, Ticket $ticket): bool
    {
        $this->error = '';
        $incident = $job->templateId() === 'ivanti.incidents.inbound';
        $entity = $job->entityAssignmentStrategy()?->resolve($source);
        $ticketId = (int) $ticket->getID();
        if (
            (!$incident && $job->templateId() !== 'ivanti.requests.inbound')
            || $job->externalObjectType() !== ($incident ? 'ivanti_incident' : 'ivanti_request')
            || $auth->connectorId() !== 'ivanti' || !$auth->isUsable()
            || !$job->entityAssignmentStrategy()?->isFixed() || !empty($ticket->fields['is_template'])
            || $job->authConfigReference()->value() !== $auth->id()?->value()
            || !IvantiJournalReader::isRecId($source['RecId'] ?? null)
            || $ticketId <= 0 || !isset($ticket->fields['entities_id']) || $entity === null
            || $entity !== (int) $ticket->fields['entities_id'] || (int) ($ticket->fields['is_deleted'] ?? 0) !== 0
        ) {
            return $this->fail('Invalid connection, source ticket or interaction entity.');
        }

        try {
            $parent = $this->objectLinks->findByExternalId(
                $job->authConfigReference(),
                $job->externalObjectType(),
                new ExternalId($source['RecId']),
            );
            if ($parent === null || $parent->itemtype() !== TargetItemtype::TICKET || $parent->itemId() !== $ticketId) {
                return $this->fail('Ticket identity does not match the source link.');
            }

            $this->addActor($job, $source['ProfileLink_RecID'] ?? null, $ticketId, $entity, CommonITILActor::REQUESTER);
            $this->addActor($job, $source['Owner_Valid'] ?? null, $ticketId, $entity, CommonITILActor::ASSIGN);
            $this->addActor($job, $source['OwnerTeam_Valid'] ?? null, $ticketId, $entity, CommonITILActor::ASSIGN, true);
            $categoryField = $incident ? 'Category_Valid' : $job->paginationConfig()->option('ivanti_request_category_field');
            if (
                (int) ($ticket->fields['itilcategories_id'] ?? 0) === 0
                && is_string($categoryField) && $categoryField !== 'RecId'
                && ($source[$categoryField] ?? '') !== ''
            ) {
                $category = $this->resolve(
                    $job,
                    $incident ? 'ivanti_category' : 'ivanti_request_category',
                    $source[$categoryField],
                    $entity,
                    [TargetItemtype::ITIL_CATEGORY],
                );
                if (
                    $category === null || (int) ($category->fields[$incident ? 'is_incident' : 'is_request'] ?? 0) !== 1
                    || !$ticket->update(['id' => $ticketId, 'itilcategories_id' => $category->getID(), '_disablenotif' => true])
                ) {
                    $this->fail('ITIL category unavailable for this ticket and entity.');
                }
            }

            if ($incident && $job->paginationConfig()->option('ivanti_import_ci_links') === true) {
                $this->addIncidentAssets($job, $auth, $source['RecId'], $ticketId, $entity);
            }
        } catch (\Exception) {
            return $this->fail('Unable to read or persist a ticket relation. Retry the source record.');
        }

        return $this->error === '';
    }

    private function addActor(SyncJob $job, mixed $ref, int $ticketId, int $entity, int $role, bool $isGroup = false): void
    {
        if ($ref === null || $ref === '') {
            return;
        }
        $model = $isGroup ? new Group_Ticket() : new Ticket_User();
        $criteria = ['tickets_id' => $ticketId, 'type' => $role];
        if ($model->find($criteria, [], 1) !== []) {
            return;
        }
        $actor = $this->resolve(
            $job,
            $isGroup ? 'ivanti_team' : 'ivanti_employee',
            $ref,
            $entity,
            [$isGroup ? TargetItemtype::GROUP : TargetItemtype::USER],
        );
        if ($actor === null || ($actor instanceof Group && (int) ($actor->fields['is_assign'] ?? 0) !== 1)) {
            $this->fail('Ticket actor has no usable source link in the target entity.');
            return;
        }
        $criteria[$isGroup ? 'groups_id' : 'users_id'] = $actor->getID();
        if (!$isGroup) {
            $criteria['use_notification'] = 0;
        }
        if ($model->add($criteria + [
            '_disablenotif' => true, '_from_object' => true, '_do_not_compute_takeintoaccount' => true,
        ]) === false) {
            $this->fail('GLPI refused a ticket actor.');
        }
    }

    /** @param list<TargetItemtype> $types */
    private function resolve(SyncJob $job, string $type, mixed $id, int $entity, array $types): ?CommonDBTM
    {
        if (!IvantiJournalReader::isRecId($id)) {
            return null;
        }
        $link = $this->objectLinks->findByExternalId($job->authConfigReference(), $type, new ExternalId($id));
        if ($link === null || !in_array($link->itemtype(), $types, true)) {
            return null;
        }
        $class = $link->itemtype()->glpiClassName();
        $item = new $class();
        if (!$item->getFromDB($link->itemId()) || !empty($item->fields['is_deleted']) || !empty($item->fields['is_template'])) {
            return null;
        }
        if ($item instanceof User) {
            return (int) ($item->fields['is_active'] ?? 0) === 1
                && in_array($entity, array_map('intval', Profile_User::getUserEntities($link->itemId(), true)), true)
                ? $item : null;
        }
        if (!isset($item->fields['entities_id'])) {
            return null;
        }
        $ownerEntity = (int) $item->fields['entities_id'];
        if ($ownerEntity === $entity) {
            return $item;
        }
        return $item->isRecursive()
            && in_array($ownerEntity, array_map('intval', getAncestorsOf('glpi_entities', $entity)), true)
            ? $item : null;
    }

    private function addIncidentAssets(SyncJob $job, AuthConfig $auth, string $parent, int $ticketId, int $entity): void
    {
        foreach (IvantiRelatedIds::read($this->httpEngine, $auth, 'incidents', $parent, 'IncidentAssociatesCI') as $id) {
            $asset = $this->resolve($job, 'ivanti_ci', $id, $entity, self::ASSETS);
            if ($asset === null) {
                $this->fail('A related CI has no usable source link in the target entity.');
                continue;
            }
            $items = new Item_Ticket();
            $key = ['tickets_id' => $ticketId, 'itemtype' => $asset->getType(), 'items_id' => $asset->getID()];
            if ($items->find($key, [], 1) === [] && $items->add($key + ['_disablenotif' => true]) === false) {
                $this->fail('GLPI refused a ticket–CI link.');
            }
        }
    }

    private function fail(string $message): bool
    {
        if ($this->error === '') {
            $this->error = $message;
        }
        return false;
    }
}
