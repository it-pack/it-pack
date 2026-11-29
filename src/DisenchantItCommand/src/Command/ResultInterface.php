<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

interface ResultInterface
{
    public CommandName $command { get; }
    public Status $status { get; }
}
