<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\InitialConfigurationWriterInterface;
use Throwable;

final readonly class InitUseCase implements UseCaseInterface
{
    private const CommandName COMMAND = CommandName::Init;

    public function __construct(
        private InitialConfigurationWriterInterface $writer,
        private string $workingDirectory,
        private ResultFactoryInterface $resultFactory = new ResultFactory(),
    ) {
    }

    public function __invoke(RequestInterface $request): ResultInterface
    {
        if (
            !$request instanceof InitRequestInterface
            || $request->command !== self::COMMAND
            || $request->config !== null
            || $request->paths !== null
            || $request->excludes !== null
            || $request->dryRun !== null
            || ($request->format !== null && !OutputFormat::isValid($request->format))
        ) {
            throw new InvalidArgumentException('Unsupported initialization command.');
        }
        $outputFormat = $request->format ?? OutputFormat::DEFAULT;
        $directory = $request->directory ?? $this->workingDirectory;
        try {
            if ($directory === '') {
                throw new InvalidArgumentException('Invalid working directory.');
            }
            $root = $this->workingDirectory !== '' ? $this->workingDirectory : getcwd();
            if (!is_string($root) || !str_starts_with($root, '/')) {
                throw new InvalidArgumentException('Invalid working directory.');
            }
            $root = rtrim($root, '/');
            if (!str_starts_with($directory, '/')) {
                $directory = $root . '/' . $directory;
            }
            foreach (explode('/', $directory) as $component) {
                if ($component === '..') {
                    throw new InvalidArgumentException('Invalid working directory.');
                }
            }
            if ($directory !== ($root === '' ? '/' : $root) && !str_starts_with($directory, $root . '/')) {
                throw new InvalidArgumentException('Invalid working directory.');
            }
            $this->writer->write($directory);
            return $this->resultFactory->build(
                self::COMMAND,
                Status::Success,
                true,
                outputFormat: $outputFormat,
            );
        } catch (InvalidArgumentException) {
            return $this->resultFactory->withDiagnosticCodes(
                self::COMMAND,
                Status::Invalid,
                false,
                diagnostics: [DiagnosticCode::PathInvalid],
                outputFormat: $outputFormat,
            );
        } catch (Throwable) {
            return $this->resultFactory->withDiagnosticCodes(
                self::COMMAND,
                Status::Failed,
                false,
                diagnostics: [DiagnosticCode::ConfigWrite],
                outputFormat: $outputFormat,
            );
        }
    }
}
