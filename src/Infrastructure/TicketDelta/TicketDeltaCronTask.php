<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\TicketDelta;

final class TicketDeltaCronTask
{
    public static function cronInfo(string $name): array
    {
        return ['description' => __('Synchronize native tickets and attachments from the source GLPI to its clone.', 'uxconnector')];
    }

    public static function cronTicketDelta(\CronTask $task): int
    {
        try {
            $counts = ConfiguredTicketDelta::run('sync');
            $task->log(json_encode($counts, JSON_THROW_ON_ERROR));
            $task->setVolume(array_sum($counts));
            return array_sum($counts) > 0 ? 1 : 0;
        } catch (\Throwable $error) {
            $message = ConfiguredTicketDelta::failure($error);
            $task->log($message);
            throw new \RuntimeException($message);
        }
    }
}
