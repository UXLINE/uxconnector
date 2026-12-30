<?php

/**
 * @copyright HELPLINE
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Ivanti;

use GlpiPlugin\Uxconnector\Application\Sync\PostProcessing\InboundRecordPostProcessorInterface;
use GlpiPlugin\Uxconnector\Application\Sync\PostProcessing\PostProcessingDiagnosticInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpEngineInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Repository\AuthConfigRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigId;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\TargetItemtype;
use GlpiPlugin\Uxconnector\Domain\Sync\Repository\ObjectLinkRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ExternalId;
use Group;
use Group_User;
use Profile_User;
use User;

/** Add ordinary members from the tenant's verified Team -> Employee navigation property. */
final class IvantiTeamMembershipProcessor implements InboundRecordPostProcessorInterface, PostProcessingDiagnosticInterface
{
    public function __construct(
        private readonly ObjectLinkRepositoryInterface $links,
        private readonly AuthConfigRepositoryInterface $connections,
        private readonly HttpEngineInterface $engine,
    ) {
    }

    public function supports(SyncJob $syncJob): bool
    {
        return $syncJob->templateId() === 'ivanti.teams.inbound';
    }

    public function process(SyncJob $syncJob, array $sourceRecord, ExternalId $externalId): bool
    {
        $relation = $syncJob->paginationConfig()->option('ivanti_member_relation');
        if ($relation === null || $relation === 'off') {
            return true;
        }

        $id = $externalId->value();
        $entity = $syncJob->entityAssignmentStrategy()?->fixedEntityId();
        if (!$this->supports($syncJob) || $entity === null || !is_string($relation)
            || $syncJob->externalObjectType() !== 'ivanti_team' || $syncJob->targetItemtype() !== TargetItemtype::GROUP
            || !IvantiJournalReader::isRecId($id) || ($sourceRecord['RecId'] ?? null) !== $id) {
            return false;
        }
        $auth = $this->connections->findById(new AuthConfigId($syncJob->authConfigReference()->value()));
        if ($auth === null || !$auth->isUsable() || $auth->connectorId() !== 'ivanti') {
            return false;
        }
        $parent = $this->links->findByExternalId($syncJob->authConfigReference(), 'ivanti_team', $externalId);
        $group = new Group();
        if ($parent?->itemtype() !== TargetItemtype::GROUP || !$group->getFromDB($parent->itemId())
            || !isset($group->fields['entities_id']) || (int) $group->fields['entities_id'] !== $entity
            || !empty($group->fields['is_deleted']) || $group->isRecursive()) {
            return false;
        }
        $ok = true;
        try {
            foreach (IvantiRelatedIds::read($this->engine, $auth, 'standarduserteams', $id, $relation) as $memberId) {
                $link = $this->links->findByExternalId($syncJob->authConfigReference(), 'ivanti_employee', new ExternalId($memberId));
                $user = new User();
                if ($link?->itemtype() !== TargetItemtype::USER || !$user->getFromDB($link->itemId())
                    || empty($user->fields['is_active']) || !empty($user->fields['is_deleted'])
                    || !in_array($entity, array_map('intval', Profile_User::getUserEntities($link->itemId(), true)), true)) {
                    $ok = false;
                    continue;
                }
                $membership = new Group_User();
                $key = ['groups_id' => $group->getID(), 'users_id' => $link->itemId()];
                if ($membership->find($key, [], 1) === [] && !$membership->add($key + [
                    'is_manager' => 0, 'is_userdelegate' => 0, 'is_dynamic' => 0, '_disablenotif' => true,
                ])) {
                    $ok = false;
                }
            }
        } catch (\Exception) {
            return false;
        }
        return $ok;
    }

    public function lastErrorCode(): string
    {
        return 'IVANTI_TEAM_MEMBERS_INCOMPLETE';
    }

    public function lastErrorMessage(): string
    {
        return 'Check the Team to Employee relationship, scoped group and linked employees in the target entity.';
    }
}
