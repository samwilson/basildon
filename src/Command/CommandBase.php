<?php

declare(strict_types=1);

namespace Samwilson\Basildon\Command;

use Samwilson\Basildon\Site;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function is_dir;
use function realpath;

abstract class CommandBase extends Command
{
    public static ?SymfonyStyle $io = null;

    public static function writeln(string $line): void
    {
        if (self::$io instanceof SymfonyStyle) {
            self::$io->writeln($line);
        }
    }

    protected function configure(): void
    {
        parent::configure();

        $this->addArgument(
            'dir',
            InputArgument::REQUIRED,
            "The site's root directory, containing <comment>content/</comment>, <comment>assets/</comment>, etc.",
        );
    }

    protected function getSite(InputInterface $input): ?Site
    {
        $dir = realpath($input->getArgument('dir'));
        if ($dir === false || !is_dir($dir)) {
            if (self::$io instanceof SymfonyStyle) {
                self::$io->error('Directory not found: ' . $input->getArgument('dir'));
            }

            return null;
        }

        return new Site($dir);
    }
}
