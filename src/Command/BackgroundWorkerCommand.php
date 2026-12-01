<?php

namespace App\Command;

use App\Lotto\BackgroundWorker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:lotto:work', description: 'Process background Lotto runs and completion notifications within bounded budgets.')]
final class BackgroundWorkerCommand extends Command
{
    public function __construct(private readonly BackgroundWorker $worker, private readonly string $lockPath)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('seconds', null, InputOption::VALUE_REQUIRED, 'Maximum wall-clock duration, 1..50 seconds.', '45');
        $this->addOption('compute-seconds', null, InputOption::VALUE_REQUIRED, 'Maximum simulation time per invocation, 0.1..10 seconds.', '5');
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Process at most one batch and one notification.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $seconds = filter_var($input->getOption('seconds'), FILTER_VALIDATE_FLOAT);
        $budget = filter_var($input->getOption('compute-seconds'), FILTER_VALIDATE_FLOAT);
        if ($seconds === false || $seconds < 1 || $seconds > 50 || $budget === false || $budget < 0.1 || $budget > 10) {
            $output->writeln('<error>Invalid worker budgets.</error>');
            return Command::INVALID;
        }
        $directory = dirname($this->lockPath);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            return Command::FAILURE;
        }
        $lock = fopen($this->lockPath, 'c');
        if ($lock === false) {
            return Command::FAILURE;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $output->writeln('Another Lotto worker is active; skipping.');
            return Command::SUCCESS;
        }
        $deadline = microtime(true) + $seconds;
        $compute = 0.0;
        $batches = 0;
        $notifications = 0;
        try {
            do {
                $started = microtime(true);
                $run = $compute < $budget ? $this->worker->advanceOne() : null;
                $compute += microtime(true) - $started;
                $batches += $run !== null ? 1 : 0;
                // Reserve the HTTP timeout budget before sending anything.
                $sent = microtime(true) + 16 < $deadline ? $this->worker->deliverOne() : false;
                $notifications += $sent ? 1 : 0;
                if ($input->getOption('once') || ($run === null && !$sent) || $compute >= $budget) {
                    break;
                }
                usleep(150_000);
            } while (microtime(true) < $deadline);
            $output->writeln(sprintf('Lotto batches: %d; notification attempts: %d.', $batches, $notifications));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return Command::SUCCESS;
    }
}
