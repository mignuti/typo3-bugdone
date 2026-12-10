<?php

declare(strict_types=1);

namespace Mignuti\Bugdone\Command;

use Mignuti\Bugdone\Error\Reporter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * vendor/bin/typo3 bugdone:test – sendet einen Testfehler an bugd.one (Umgebung „development“,
 * keine Benachrichtigungen) und prüft damit Server-Key, Host und Tarif.
 */
final class TestCommand extends Command
{
    protected function configure(): void
    {
        $this->setDescription('Sends a test error to bugd.one to check the PHP error tracking (server key, host, plan).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $result = Reporter::sendTest();
        if ($result['ok']) {
            $io->success($result['message']);

            return 0;
        }
        $io->error($result['message']);

        return 1;
    }
}
