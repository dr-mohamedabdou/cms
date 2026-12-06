<?php

declare(strict_types=1);

namespace Cms\Console\Command;

use Cms\Foundation\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'cache:clear', description: 'Delete compiled container, route and data caches')]
final class CacheClearCommand extends Command
{
    private const array KEEP = ['.gitkeep', '.htaccess', 'index.html'];

    public function __construct(private readonly Paths $paths)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dir = $this->paths->cache();
        $removed = is_dir($dir) ? $this->clear($dir, true) : 0;
        (new SymfonyStyle($input, $output))->success(sprintf('Cache cleared (%d file(s) removed).', $removed));

        return self::SUCCESS;
    }

    private function clear(string $dir, bool $isRoot): int
    {
        $count = 0;
        $items = new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS);
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($isRoot && in_array($item->getFilename(), self::KEEP, true)) {
                continue;
            }
            if ($item->isDir() && !$item->isLink()) {
                $count += $this->clear($item->getPathname(), false);
                @rmdir($item->getPathname());
            } elseif (@unlink($item->getPathname())) {
                ++$count;
            }
        }

        return $count;
    }
}
