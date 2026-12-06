<?php

declare(strict_types=1);

namespace Cms\Content\Command;

use Cms\Content\Item\ContentIndexer;
use Cms\Content\Item\ContentItemRepository;
use Cms\Database\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rebuilds the field index and relations, for example after a field became
 * indexed. Works in batches so it fits shared-hosting time limits.
 */
#[AsCommand(name: 'content:reindex', description: 'Rebuild the content field index and relations')]
final class ReindexCommand extends Command
{
    private const int BATCH = 200;

    public function __construct(
        private readonly ContentItemRepository $items,
        private readonly ContentIndexer $indexer,
        private readonly Connection $db,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = 0;
        $after = 0;
        while (($ids = $this->items->idsAfter($after, self::BATCH)) !== []) {
            $this->db->transaction(function () use ($ids): void {
                foreach ($ids as $id) {
                    $item = $this->items->findById($id);
                    if ($item !== null) {
                        $this->indexer->index($item);
                    }
                }
            });
            $count += count($ids);
            $after = $ids[array_key_last($ids)];
        }
        $output->writeln(sprintf('<info>Reindexed %d items.</info>', $count));

        return Command::SUCCESS;
    }
}
