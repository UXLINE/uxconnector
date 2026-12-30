<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Application\Sync\PostProcessing;

use GlpiPlugin\Uxconnector\Domain\Sync\Entity\SyncJob;
use GlpiPlugin\Uxconnector\Domain\Sync\ValueObject\SyncExecutionId;

/** Flush diagnostics for one batch attempt, including a partially processed page. */
interface PostProcessingBatchReportInterface extends InboundRecordPostProcessorInterface
{
    public function reportBatch(SyncJob $job, ?SyncExecutionId $executionId, int $page, bool $retry): void;
}
