<?php

/**
 * @copyright HELPLINE
 * @license   GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Ivanti;

use Document;
use Document_Item;
use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpEngineInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpRequest;
use GlpiPlugin\Uxconnector\Domain\Shared\Persistence\TransactionManagerInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\ObjectLink;
use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;
use GlpiPlugin\Uxconnector\Domain\Sync\Enum\TargetItemtype;
use GlpiPlugin\Uxconnector\Domain\Sync\Repository\ObjectLinkRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\Repository\SyncJobRepositoryInterface;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\ExternalId;
use ITILFollowup;
use Symfony\Component\Mime\MimeTypes;
use Ticket;

/** Imports files received through fixed routes on the authenticated tenant. */
final class IvantiAttachmentImporter
{
    private const PAGE_SIZE = 100;
    private const MAX_FILES_PER_PARENT = 1000;
    private const ENGINE_MAX_BYTES = 10 * 1024 * 1024;
    private const PRIVATE_FOLLOWUP = 'ivanti_attachment_followup';
    private const DOCUMENT = 'ivanti_attachment_document';
    private const ZERO_STATISTICS = [
        'added' => 0, 'already_linked' => 0, 'rejected' => 0, 'errors' => 0,
        'received_bytes' => 0, 'imported_bytes' => 0,
    ];
    private array $statistics = self::ZERO_STATISTICS;
    private string $error = '';

    public function __construct(
        private readonly HttpEngineInterface $http,
        private readonly ObjectLinkRepositoryInterface $links,
        private readonly TransactionManagerInterface $transaction,
        private readonly SyncJobRepositoryInterface $jobs,
    ) {
    }

    /**
     * Drain counters once for each polling page or individual retry.
     * @return array<string,int>
     */
    public function takeStatistics(): array
    {
        $statistics = $this->statistics;
        $this->statistics = self::ZERO_STATISTICS;
        return $statistics;
    }

    public function lastErrorCode(): string
    {
        return $this->error === '' ? '' : 'IVANTI_ATTACHMENT_INCOMPLETE';
    }

    public function lastErrorMessage(): string
    {
        return $this->error;
    }

    /** The caller supplies the reconciled GLPI ticket and, for journal files, its corresponding followup. */
    public function import(SyncJob $job, AuthConfig $auth, string $parentRecId, Ticket $ticket, ?ITILFollowup $followup = null): bool
    {
        $this->error = '';
        if ($job->paginationConfig()->option('ivanti_download_attachments') !== true) {
            return true;
        }
        if (
            !in_array($job->templateId(), ['ivanti.incidents.inbound', 'ivanti.requests.inbound'], true)
            || $job->targetItemtype() !== TargetItemtype::TICKET
            || $job->id() === null
            || $job->authConfigReference()->value() !== $auth->id()?->value()
            || $auth->connectorId() !== 'ivanti' || !$auth->isUsable()
            || !$job->entityAssignmentStrategy()?->isFixed()
            || strtolower((string) parse_url($auth->endpoint()->value(), PHP_URL_SCHEME)) !== 'https'
            || !self::validRecId($parentRecId)
            || (int) $ticket->getID() <= 0
            || !isset($ticket->fields['entities_id'])
            || (int) $ticket->fields['entities_id'] !== $job->entityAssignmentStrategy()->fixedEntityId()
            || !empty($ticket->fields['is_deleted']) || !empty($ticket->fields['is_template'])
            || ($followup !== null && !self::belongsToTicket($followup, $ticket))
        ) {
            ++$this->statistics['errors'];
            $this->error = 'Invalid Ivanti connection, source identifier or target parent.';
            return false;
        }
        $seen = [];
        try {
            // Validate the source parent identity even when the caller supplied a loaded native object.
            $link = $this->links->findByExternalId(
                $job->authConfigReference(),
                $followup === null ? $job->externalObjectType() : 'ivanti_journal',
                new ExternalId($parentRecId),
            );
            $target = $followup ?? $ticket;
            if ($link?->itemtype() !== ($followup === null ? TargetItemtype::TICKET : TargetItemtype::ITIL_FOLLOWUP)
                || $link->itemId() !== (int) $target->getID()) {
                ++$this->statistics['errors'];
                $this->error = 'Ivanti attachment parent is outside the reconciled target.';
                return false;
            }

            do {
                if (!$this->transferEnabled($job)) {
                    break;
                }
                $response = $this->http->execute($auth, new HttpRequest(
                    HttpMethod::GET,
                    '/api/odata/businessobject/attachments',
                    ['Accept' => 'application/json'],
                    [
                        '$select' => 'RecId,ParentLink_RecID,ATTACHNAME',
                        '$filter' => "ParentLink_RecID eq '" . $parentRecId . "'",
                        '$orderby' => 'RecId asc',
                        '$top' => (string) self::PAGE_SIZE,
                        '$skip' => (string) count($seen),
                    ],
                ));
                $rows = $response->statusCode === 200 ? ($response->json()['value'] ?? null) : null;
                if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::PAGE_SIZE) {
                    throw new \UnexpectedValueException();
                }
                foreach ($rows as $row) {
                    $id = is_array($row) ? ($row['RecId'] ?? null) : null;
                    if (
                        !is_array($row) || !self::validRecId($id)
                        || !is_string($row['ParentLink_RecID'] ?? null)
                        || strcasecmp($row['ParentLink_RecID'], $parentRecId) !== 0
                        || isset($seen[strtolower($id)])
                        || count($seen) >= self::MAX_FILES_PER_PARENT
                    ) {
                        throw new \UnexpectedValueException();
                    }
                    $seen[strtolower($id)] = true;
                    try {
                        $this->importFile($job, $auth, $parentRecId, $id, $row['ATTACHNAME'] ?? null, $ticket, $followup);
                    } catch (\Throwable $e) {
                        ++$this->statistics[$e instanceof IvantiAttachmentRejected ? 'rejected' : 'errors'];
                        // Only the source identifier is diagnostic data. Never report filenames, URLs or response bodies.
                        if ($this->error === '') {
                            $this->error = 'Check file type, size, source response or GLPI link for Ivanti attachment ' . $id . '.';
                        }
                    }
                }
                // Follow only our own offset. Ivanti may return fewer rows than requested.
            } while ($rows !== []);
        } catch (\Throwable) {
            ++$this->statistics['errors'];
            $this->error = 'Could not enumerate Ivanti attachments for parent ' . $parentRecId . '.';
        }
        return $this->error === '';
    }

    /** A running worker or queued retry may hold an older copy of the job. */
    private function transferEnabled(SyncJob $job): bool
    {
        $id = $job->id();
        $current = $id === null ? null : $this->jobs->findById($id);
        return $current !== null && $current->paginationConfig()->option('ivanti_download_attachments') === true
            && $current->id()?->value() === $id->value()
            && $current->templateId() === $job->templateId() && $current->direction() === $job->direction()
            && $current->externalObjectType() === $job->externalObjectType() && $current->targetItemtype() === $job->targetItemtype()
            && $current->authConfigReference()->value() === $job->authConfigReference()->value()
            && $current->entityAssignmentStrategy()?->fixedEntityId() === $job->entityAssignmentStrategy()?->fixedEntityId()
            && $current->resourcePath()->value() === $job->resourcePath()->value()
            && $current->paginationConfig()->option('ivanti_filter') === $job->paginationConfig()->option('ivanti_filter');
    }

    private static function validRecId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{32}$/iD', $id) === 1;
    }

    private static function belongsToTicket(ITILFollowup $followup, Ticket $ticket): bool
    {
        return (int) $followup->getID() > 0
            && ($followup->fields['itemtype'] ?? null) === Ticket::class
            && (int) ($followup->fields['items_id'] ?? 0) === (int) $ticket->getID();
    }

    private function importFile(
        SyncJob $job,
        AuthConfig $auth,
        string $parent,
        string $id,
        mixed $name,
        Ticket $ticket,
        ?ITILFollowup $followup
    ): void {
        $entity = (int) $ticket->fields['entities_id'];
        $key = new ExternalId(strtolower($parent . ':' . $id));
        $link = $this->links->findByExternalId($job->authConfigReference(), self::DOCUMENT, $key);
        if ($link !== null) {
            $document = new Document();
            $target = $followup ?? $this->privateFollowup($job, $parent, $ticket, false);
            if (
                $link->itemtype() !== TargetItemtype::DOCUMENT || !$document->getFromDB($link->itemId())
                || (int) $document->fields['entities_id'] !== $entity || !empty($document->fields['is_deleted'])
                || !empty($document->fields['is_recursive']) || !empty($document->fields['is_blacklisted'])
                || !(new Document_Item())->getFromDBByCrit([
                    'documents_id' => $link->itemId(), 'itemtype' => ITILFollowup::class, 'items_id' => $target->getID(),
                ])
            ) {
                throw new \UnexpectedValueException();
            }
            ++$this->statistics['already_linked'];
            return;
        }
        if (
            !is_string($name) || !preg_match('/^[\pL\pN_()\[\] .-]{1,180}$/uD', $name)
            || str_starts_with($name, '.') || trim($name, ' .') !== $name
            || !preg_match('/\.([a-z0-9]{1,12})$/iD', $name, $match)
            || !Document::isValidDoc($name)
        ) {
            throw new IvantiAttachmentRejected();
        }
        if (!$this->transferEnabled($job)) {
            return;
        }
        $response = $this->http->execute($auth, new HttpRequest(
            HttpMethod::GET,
            '/api/rest/Attachment',
            ['Accept' => '*/*'],
            ['ID' => $id],
        ));
        $limit = min(self::ENGINE_MAX_BYTES, (int) ($GLOBALS['CFG_GLPI']['document_max_size'] ?? 0) * 1024 * 1024);
        if ($response->statusCode !== 200 || $response->body === '') {
            throw new \UnexpectedValueException();
        }
        $bytes = strlen($response->body);
        $this->statistics['received_bytes'] += $bytes;
        if ($bytes > $limit) {
            throw new IvantiAttachmentRejected();
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($response->body);
        $extension = strtolower($match[1]);
        if (
            !is_string($mime) || in_array($mime, ['text/html', 'application/xhtml+xml', 'image/svg+xml'], true)
            || preg_match('/^\s*<(?:!doctype\s+html|html)\b/i', substr($response->body, 0, 512)) === 1
        ) {
            throw new IvantiAttachmentRejected();
        }
        $prefix = 'uxc-iv-' . bin2hex(random_bytes(12)) . '-';
        $temporary = $prefix . $name;
        $path = GLPI_TMP_DIR . DIRECTORY_SEPARATOR . $temporary;
        // Exclusive creation prevents following a pre-existing temporary entry.
        $file = fopen($path, 'xb');
        if ($file === false) {
            throw new \RuntimeException();
        }
        try {
            try {
                if (fwrite($file, $response->body) !== strlen($response->body)) {
                    throw new \RuntimeException();
                }
            } finally {
                fclose($file);
            }
            if (!$this->acceptsContent($path, $extension, $mime)) {
                throw new IvantiAttachmentRejected();
            }
            $blocked = new Document();
            if ($blocked->getFromDBByCrit(['entities_id' => $entity, 'sha1sum' => sha1_file($path), 'is_blacklisted' => 1])) {
                throw new IvantiAttachmentRejected();
            }
            $this->transaction->begin();
            try {
                $target = $followup ?? $this->privateFollowup($job, $parent, $ticket, true);
                $document = new Document();
                // Each source-parent pair owns its Document and ACL. GLPI stores identical file bytes once on disk.
                $documentId = $document->add([
                    'name' => $name, 'entities_id' => $entity, 'is_recursive' => 0,
                    '_filename' => [$temporary], '_prefix_filename' => [$prefix], '_only_if_upload_succeed' => 1,
                ]);
                if (!$documentId || !(new Document_Item())->add([
                    'documents_id' => $documentId, 'itemtype' => ITILFollowup::class, 'items_id' => $target->getID(),
                    '_disablenotif' => 1,
                ])) {
                    throw new \RuntimeException();
                }
                $this->links->save(ObjectLink::create(
                    $job->id(),
                    $job->authConfigReference(),
                    $key,
                    TargetItemtype::DOCUMENT,
                    (int) $documentId,
                    self::DOCUMENT
                ));
                $this->transaction->commit();
                ++$this->statistics['added'];
                $this->statistics['imported_bytes'] += $bytes;
            } catch (\Throwable $e) {
                $this->transaction->rollback();
                throw $e;
            }
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function acceptsContent(string $path, string $extension, string $mime): bool
    {
        if (in_array($mime, MimeTypes::getDefault()->getMimeTypes($extension), true)) {
            return true;
        }
        // Some libmagic versions classify Office documents as ZIP archives. Inspect only directory entries.
        $office = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'];
        if ($mime !== 'application/zip' || !isset($office[$extension]) || !class_exists(\ZipArchive::class)) {
            return false;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            return $zip->locateName('[Content_Types].xml') !== false && $zip->locateName($office[$extension]) !== false;
        } finally {
            $zip->close();
        }
    }

    /** Root attachment records have no documented visibility flag. Keep them on one technician-only followup. */
    private function privateFollowup(SyncJob $job, string $parent, Ticket $ticket, bool $create): ITILFollowup
    {
        $key = new ExternalId(strtolower($job->externalObjectType() . ':' . $parent));
        $link = $this->links->findByExternalId($job->authConfigReference(), self::PRIVATE_FOLLOWUP, $key);
        $followup = new ITILFollowup();
        if ($link === null && $create) {
            $id = $followup->add([
                'itemtype' => Ticket::class, 'items_id' => $ticket->getID(), 'users_id' => 0,
                'is_private' => 1, 'content' => __('Imported Ivanti ticket attachments', 'uxconnector'),
                '_disablenotif' => 1, '_do_not_compute_takeintoaccount' => 1, '_no_reopen' => 1,
            ]);
            if (!$id) {
                throw new \RuntimeException();
            }
            $link = $this->links->save(ObjectLink::create(
                $job->id(),
                $job->authConfigReference(),
                $key,
                TargetItemtype::ITIL_FOLLOWUP,
                (int) $id,
                self::PRIVATE_FOLLOWUP
            ));
        }
        if (
            $link === null || $link->itemtype() !== TargetItemtype::ITIL_FOLLOWUP
            || !$followup->getFromDB($link->itemId()) || !self::belongsToTicket($followup, $ticket)
            || (int) ($followup->fields['is_private'] ?? 0) !== 1
        ) {
            throw new \UnexpectedValueException();
        }
        return $followup;
    }
}
