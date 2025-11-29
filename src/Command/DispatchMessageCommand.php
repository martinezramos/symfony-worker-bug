<?php

namespace App\Command;

use App\Message\SimpleMessage;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;

class DispatchMessageCommand extends Command
{
    protected static $defaultName = 'app:dispatch-message';

    private $messageBus;

    public function __construct(MessageBusInterface $messageBus)
    {
        $this->messageBus = $messageBus;
        parent::__construct();
    }

    protected function configure()
    {
        $this
            ->setDescription('Dispatch a simple message to the queue')
            ->addArgument('content', InputArgument::OPTIONAL, 'Message content', 'Hello from Symfony Messenger!');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $content = $input->getArgument('content');
        $message = new SimpleMessage($content);

        $this->messageBus->dispatch($message);

        $output->writeln(sprintf('<info>Message dispatched: %s</info>', $content));

        return 0;
    }
}
