<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\InitRequestInterface;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;

final class InitRequestValidator implements InitRequestValidatorInterface
{
    public function validate(RequestInterface $request): InitRequestInterface
    {
        if (!$request instanceof InitRequestInterface || $request->command !== CommandName::Init) {
            throw new InvalidArgumentException('Unsupported initialization command.');
        }
        $this->validateFields($request);
        $this->validateOutput($request);
        return $request;
    }

    private function validateFields(InitRequestInterface $request): void
    {
        if ($request->config !== null || $request->paths !== null || $request->excludes !== null) {
            throw new InvalidArgumentException('Unsupported initialization command.');
        }
    }

    private function validateOutput(InitRequestInterface $request): void
    {
        if ($request->dryRun !== null || ($request->format !== null && !OutputFormat::isValid($request->format))) {
            throw new InvalidArgumentException('Unsupported initialization command.');
        }
    }
}
