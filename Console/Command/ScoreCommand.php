<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Console\Command;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Console\Cli;
use Mconnect\OrderFraudHold\Model\Config;
use Mconnect\OrderFraudHold\Model\Processor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento mconnect:fraud-hold:score                 process waiting orders now (same work as the cron job)
 * bin/magento mconnect:fraud-hold:score --order=100001  show the score of one order, change nothing
 */
class ScoreCommand extends Command
{
    private const OPTION_ORDER = 'order';

    /** @var Processor */
    private $processor;

    /** @var Config */
    private $config;

    /** @var State */
    private $appState;

    public function __construct(Processor $processor, Config $config, State $appState, ?string $name = null)
    {
        $this->processor = $processor;
        $this->config = $config;
        $this->appState = $appState;
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('mconnect:fraud-hold:score')
            ->setDescription('Score waiting orders now, or preview the fraud score of one order with --order.')
            ->addOption(
                self::OPTION_ORDER,
                null,
                InputOption::VALUE_REQUIRED,
                'Order increment ID to preview (read only)'
            );
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->appState->setAreaCode(Area::AREA_CRONTAB);
        } catch (\Throwable $e) {
            // Area already set.
        }

        $incrementId = trim((string)$input->getOption(self::OPTION_ORDER));
        if ($incrementId !== '') {
            return $this->preview($incrementId, $output);
        }

        if (!$this->config->isEnabled()) {
            $output->writeln('<comment>Order Fraud Hold is disabled (mconnect_order_fraud_hold/general/enabled = 0). Nothing to do.</comment>');
            return Cli::RETURN_SUCCESS;
        }
        $stats = $this->processor->processQueue(1000, 300);
        if (!empty($stats['locked'])) {
            $output->writeln('<comment>Another run is processing the queue. Try again in a minute.</comment>');
            return Cli::RETURN_SUCCESS;
        }
        $output->writeln(sprintf('Processed %d orders, %d errors.', $stats['processed'], $stats['errors']));
        foreach ($stats as $key => $count) {
            if (!in_array($key, ['processed', 'errors'], true)) {
                $output->writeln(sprintf('  %s: %d', $key, $count));
            }
        }
        return Cli::RETURN_SUCCESS;
    }

    private function preview(string $incrementId, OutputInterface $output): int
    {
        try {
            $result = $this->processor->preview($incrementId);
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Cli::RETURN_FAILURE;
        }
        $output->writeln(sprintf('Order %s: score %d', $incrementId, $result['score']));
        foreach ($result['reasons'] as $reason) {
            $output->writeln('  - ' . $reason);
        }
        if (!$result['reasons']) {
            $output->writeln('  No rule matched.');
        }
        $row = $result['row'];
        if ($row) {
            $output->writeln(sprintf(
                'Stored: score %s, action %s, scored at %s UTC',
                $row['score'] === null ? '-' : (string)$row['score'],
                (string)$row['action'] !== '' ? (string)$row['action'] : '-',
                $row['scored_at'] ? (string)$row['scored_at'] : '-'
            ));
        } else {
            $output->writeln('This order is not in the fraud score table (placed before the module was enabled, or skipped).');
        }
        $output->writeln(sprintf(
            'Thresholds: flag %d (%s), hold %d (%s). Preview only, nothing was changed.',
            $this->config->getFlagThreshold(),
            $this->config->isFlagEnabled() ? 'on' : 'off',
            $this->config->getHoldThreshold(),
            $this->config->isHoldEnabled() ? 'on' : 'off'
        ));
        return Cli::RETURN_SUCCESS;
    }
}
