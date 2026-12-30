<?php

/**
 * @copyright HELPLINE
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Ivanti;

use GlpiPlugin\Uxconnector\Application\Sync\PostProcessing\PostProcessingBatchReportInterface;
use GlpiPlugin\Uxconnector\Application\Sync\PostProcessing\PostProcessingDiagnosticInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Repository\AuthConfigRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigId;
use GlpiPlugin\Uxconnector\Domain\Shared\Persistence\TransactionManagerInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\ObjectLink;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\TargetItemtype;
use GlpiPlugin\Uxconnector\Domain\Sync\Repository\ObjectLinkRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ExternalId;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\SyncExecutionId;

final class IvantiTicketPostProcessor implements PostProcessingBatchReportInterface, PostProcessingDiagnosticInterface
{
    private string $warning = '';
    private string $detail = '';

    public function __construct(
        private readonly ObjectLinkRepositoryInterface $links,
        private readonly AuthConfigRepositoryInterface $connections,
        private readonly IvantiJournalReader $journals,
        private readonly IvantiAttachmentImporter $attachments,
        private readonly IvantiTicketRelations $relations,
        private readonly TransactionManagerInterface $transaction,
    ) {
    }

    public function supports(SyncJob $syncJob): bool
    {
        return in_array($syncJob->templateId(), ['ivanti.incidents.inbound', 'ivanti.requests.inbound'], true);
    }

    public function process(SyncJob $syncJob, array $sourceRecord, ExternalId $externalId): bool
    {
        $this->warning = '';
        $this->detail = '';
        $parent = $externalId->value();
        $connection = $this->connections->findById(new AuthConfigId($syncJob->authConfigReference()->value()));
        $link = $this->links->findByExternalId($syncJob->authConfigReference(), $syncJob->externalObjectType(), $externalId);
        $ticket = new \Ticket();
        $entity = $syncJob->entityAssignmentStrategy()?->resolve($sourceRecord);
        if (!IvantiJournalReader::isRecId($parent) || ($sourceRecord['RecId'] ?? null) !== $parent || $entity === null
            || $connection === null || !$connection->isUsable() || $connection->connectorId() !== 'ivanti'
            || $link?->itemtype() !== TargetItemtype::TICKET || !$ticket->getFromDB($link->itemId())
            || !isset($ticket->fields['entities_id']) || (int) $ticket->fields['entities_id'] !== $entity
            || !empty($ticket->fields['is_deleted']) || !empty($ticket->fields['is_template'])
            // GLPI copies native followups to merged tickets, possibly in other entities.
            || \Ticket::getMergedTickets($ticket->getID()) !== []) {
            $this->warning = 'IVANTI_TARGET_UNAVAILABLE';
            return false;
        }
        if (!$this->relations->apply($syncJob, $connection, $sourceRecord, $ticket)) {
            $this->warn('IVANTI_RELATION_UNRESOLVED', $this->relations->lastError());
        }
        if (!$this->attachments->import($syncJob, $connection, $parent, $ticket)) {
            $this->warn($this->attachments->lastErrorCode(), $this->attachments->lastErrorMessage());
        }
        $type = $syncJob->templateId() === 'ivanti.incidents.inbound' ? 'Incident' : 'ServiceReq';
        foreach ([false, true] as $email) {
            try {
                foreach ($this->journals->read($connection, $parent, $type, $email) as $row) {
                    $followup = $this->saveFollowup($syncJob, $ticket, $row);
                    if (!$this->attachments->import($syncJob, $connection, $row['RecId'], $ticket, $followup)) {
                        $this->warn($this->attachments->lastErrorCode(), $this->attachments->lastErrorMessage());
                    }
                }
            } catch (\Exception) {
                $this->warn($email ? 'IVANTI_EMAIL_JOURNAL_INCOMPLETE' : 'IVANTI_NOTE_JOURNAL_INCOMPLETE');
            }
        }
        return $this->warning === '';
    }

    /** @param array<string,mixed> $row */
    private function saveFollowup(SyncJob $job, \Ticket $ticket, array $row): \ITILFollowup
    {
        $jobId = $job->id() ?? throw new \LogicException('Unpersisted Ivanti job.');
        $id = new ExternalId($row['RecId']);
        $private = ($row['PublishToWeb'] ?? null) !== true;
        $followup = new \ITILFollowup();
        $link = $this->links->findByExternalId($job->authConfigReference(), 'ivanti_journal', $id);
        if ($link !== null) {
            if ($link->itemtype() !== TargetItemtype::ITIL_FOLLOWUP || !$followup->getFromDB($link->itemId())
                || ($followup->fields['itemtype'] ?? null) !== \Ticket::class
                || (int) ($followup->fields['items_id'] ?? 0) !== $ticket->getID()) {
                throw new \UnexpectedValueException('Ivanti journal link mismatch.');
            }
            if ($private && empty($followup->fields['is_private'])) {
                if (!$followup->update(['id' => $link->itemId(), 'is_private' => 1, '_disablenotif' => 1])) {
                    throw new \RuntimeException('Unable to restrict journal visibility.');
                }
                $updated = new \ITILFollowup();
                if (!$updated->getFromDB($link->itemId()) || empty($updated->fields['is_private'])) {
                    throw new \RuntimeException('Unable to restrict journal visibility.');
                }
                return $updated;
            }
            return $followup;
        }

        $text = new IvantiTextTransform();
        $parts = [];
        foreach (['Subject', 'body'] as $field) {
            if (is_string($row[$field] ?? null) && trim($row[$field]) !== '') {
                $part = $text->apply($row[$field]);
                if ($part !== '') {
                    $parts[] = $part;
                }
            }
        }
        if ($parts === []) {
            $parts[] = 'Entrée Ivanti sans texte (pièce jointe éventuelle).';
        }
        // CreatedBy is a source login, not a GLPI user ID. Keep its provenance
        // without granting the followup-author permission to a guessed account.
        $author = $row['CreatedBy'] ?? null;
        if (is_string($author) && trim($author) !== '') {
            $parts[] = 'Auteur Ivanti : ' . htmlspecialchars($author, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        $date = $row['CreatedDateTime'] ?? null;
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(?:Z|[+-]\d{2}:\d{2})$/D', $date)) {
            throw new \UnexpectedValueException('Invalid Ivanti journal time.');
        }
        $time = new \DateTimeImmutable($date);
        if (\DateTimeImmutable::getLastErrors() !== false) {
            throw new \UnexpectedValueException('Invalid Ivanti journal time.');
        }
        $this->transaction->begin();
        try {
            $target = $followup->add([
                'itemtype' => \Ticket::class, 'items_id' => $ticket->getID(), 'users_id' => 0,
                'content' => implode('<br>', $parts), 'is_private' => (int) $private,
                'date' => $time->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'),
                '_disablenotif' => 1, '_do_not_compute_takeintoaccount' => true, '_no_reopen' => true,
            ]);
            if (!$target || !$followup->getFromDB($target)) {
                throw new \RuntimeException('Unable to create Ivanti followup.');
            }
            $this->links->save(ObjectLink::create($jobId, $job->authConfigReference(), $id, TargetItemtype::ITIL_FOLLOWUP, (int) $target, 'ivanti_journal'));
            $this->transaction->commit();
        } catch (\Throwable $e) {
            $this->transaction->rollback();
            throw $e;
        }
        return $followup;
    }

    private function warn(string $code, string $detail = ''): void
    {
        if ($this->warning === '') {
            $this->warning = $code;
            $this->detail = $detail;
        }
    }

    public function reportBatch(SyncJob $job, ?SyncExecutionId $executionId, int $page, bool $retry): void
    {
        $entry = [
            'job' => $job->id()?->value(),
            'execution' => $executionId?->value(),
            'page' => $page,
            'pass' => $retry ? 'retry' : 'poll',
        ] + $this->attachments->takeStatistics();
        // One numeric summary per attempt, without filenames, ticket text or filter values.
        $message = json_encode($entry, JSON_THROW_ON_ERROR);
        try {
            if (\Toolbox::logInFile('uxconnector-ivanti', $message . "\n", true, false)) {
                return;
            }
        } catch (\Exception) {
            // A log write must not mask a batch interruption or invalidate committed GLPI changes.
        }
        error_log('UXConnector Ivanti attachment counters ' . $message);
    }

    public function lastErrorCode(): string
    {
        return $this->warning;
    }

    public function lastErrorMessage(): string
    {
        return $this->detail !== '' ? $this->detail : 'Ivanti ticket enrichment is incomplete. Check the stage, source access and target links before replay.';
    }
}
