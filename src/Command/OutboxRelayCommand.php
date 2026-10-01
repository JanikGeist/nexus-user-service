<?php

namespace App\Command;

use App\Messaging\AmqpPublisher;
use App\Messaging\OutboxRelay;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'nexus:outbox:relay', description: 'Publish pending outbox messages to RabbitMQ now')]
final class OutboxRelayCommand extends Command
{
    public function __construct(private OutboxRelay $relay, private AmqpPublisher $publisher)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->publisher->isConfigured()) {
            $output->writeln('<error>AMQP_URL is not set.</error>');

            return Command::FAILURE;
        }
        try {
            $output->writeln(sprintf('Published %d message(s).', $this->relay->relay()));
        } finally {
            $this->publisher->close();
        }

        return Command::SUCCESS;
    }
}
