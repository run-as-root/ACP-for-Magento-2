<?php
/**
 * @author    run_as_root GmbH <info@run-as-root.sh>
 * @copyright 2025 run_as_root GmbH
 * @license   https://opensource.org/license/mit  MIT License
 * @link      https://run-as-root.sh/
 */

declare(strict_types=1);

namespace RunAsRoot\AgenticCommerceProtocol\Console\Command;

use Magento\Framework\Console\Cli;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use RunAsRoot\AgenticCommerceProtocol\Model\Feed\Generator\StaticFeedGenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI command to generate the product feed file of a store view
 */
class GenerateFeedCommand extends Command
{
    public function __construct(
        private readonly StaticFeedGenerator $feedGenerator,
        private readonly StoreManagerInterface $storeManager,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * Configure command
     */
    protected function configure(): void
    {
        $this->setName('acp:feed:generate')
            ->setDescription('Generate the ACP product feed (JSON Lines) of a store view')
            ->addOption(
                'store',
                's',
                InputOption::VALUE_REQUIRED,
                'Store view ID or code (default: the default store view)'
            )
            ->addOption(
                'output',
                'o',
                InputOption::VALUE_REQUIRED,
                'File name inside var/acp (default: feed-<store code>.jsonl)'
            );
    }

    /**
     * Execute command
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $storeId = $this->resolveStoreId($input->getOption('store'));
            $result = $this->feedGenerator->generate($storeId, $input->getOption('output'));
        } catch (\Throwable $e) {
            $output->writeln('<error>Error generating feed: ' . $e->getMessage() . '</error>');
            return Cli::RETURN_FAILURE;
        }

        $output->writeln('<info>Feed generated.</info>');
        $output->writeln("  <comment>Rows:</comment>       {$result['product_count']}");
        $output->writeln("  <comment>File size:</comment>  {$result['file_size']}");
        $output->writeln("  <comment>Path:</comment>       {$result['path']}");
        foreach ($result['skipped'] as $reason => $count) {
            $output->writeln("  <comment>Skipped:</comment>    {$count} ({$reason})");
        }

        return Cli::RETURN_SUCCESS;
    }

    /**
     * @throws NoSuchEntityException
     */
    private function resolveStoreId(?string $store): int
    {
        if ($store === null || $store === '') {
            $defaultStore = $this->storeManager->getDefaultStoreView();
            if ($defaultStore === null) {
                throw new NoSuchEntityException(__('There is no default store view.'));
            }
            return (int)$defaultStore->getId();
        }

        return (int)$this->storeManager->getStore($store)->getId();
    }
}
