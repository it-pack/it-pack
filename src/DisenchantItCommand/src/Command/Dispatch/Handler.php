<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\Dispatch;

use Closure;
use InvalidArgumentException;
use ItPack\CommandIt\Contract\Command\CommandHandlerInterface;
use ItPack\CommandIt\Contract\Command\CommandInterface;
use ItPack\CommandIt\Contract\Command\CommandResultInterface;
use ItPack\CommandIt\Domain\CommandResult;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Command\UseCase\UseCaseInterface;
use UnexpectedValueException;

final readonly class Handler implements CommandHandlerInterface
{
    /** @param (Closure(RequestInterface): ResultInterface)|UseCaseInterface $useCase */
    public function __construct(private CommandName $name, private Closure|UseCaseInterface $useCase)
    {
    }

    public function handles(): string
    {
        return $this->name->value;
    }

    public function handle(CommandInterface $command): CommandResultInterface
    {
        $request = $this->request($command);
        $result = ($this->useCase)($request);
        if ($result->command !== $this->name) {
            throw new UnexpectedValueException('Use case returned a result for another command.');
        }

        return $result->status === Status::Success
            ? CommandResult::succeed($result)
            : CommandResult::fail($result);
    }

    private function request(CommandInterface $command): RequestInterface
    {
        $request = $command->payload();
        if (
            !$request instanceof RequestInterface
            || $request->command !== $this->name
            || $command->name()->toString() !== $this->name->value
        ) {
            throw new InvalidArgumentException('Command and request must match the handler.');
        }
        return $request;
    }
}
