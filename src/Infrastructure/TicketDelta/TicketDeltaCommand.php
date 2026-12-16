<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\TicketDelta;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class TicketDeltaCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('plugins:uxconnector:ticket-delta')
            ->setDescription('Reconcile native ticket history and files on a GLPI clone.')
            ->addArgument('mode', InputArgument::REQUIRED, 'initialize | sync | verify');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $counts = ConfiguredTicketDelta::run((string) $input->getArgument('mode'));
            $output->writeln(json_encode($counts, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (\Throwable $error) {
            $output->writeln(ConfiguredTicketDelta::failure($error), OutputInterface::OUTPUT_RAW);
            return self::FAILURE;
        }
    }
}
