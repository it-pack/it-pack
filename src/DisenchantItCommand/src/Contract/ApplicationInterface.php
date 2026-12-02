<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Contract;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

interface ApplicationInterface
{
    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int;

    public function doRun(InputInterface $input, OutputInterface $output): int;

    public function getName(): string;
}
