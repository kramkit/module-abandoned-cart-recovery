<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Console;

use KramKit\AbandonedCartRecovery\Model\ReportFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Inspect extends Command
{
    public function __construct(private readonly ReportFactory $reports)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:cart-recovery:inspect')
            ->setDescription('Show aggregate reminder decisions without changing carts, requests or mail.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Active store view ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = filter_var($input->getOption('store'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) {
            $output->writeln('<error>Supply an active store view with --store=ID.</error>');
            return Command::INVALID;
        }
        try {
            $report = $this->reports->create()->read($id);
            $output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        } catch (\Throwable) {
            $output->writeln('<error>Cannot read the report. Check the store view and module setup.</error>');
            return Command::FAILURE;
        }
    }
}
