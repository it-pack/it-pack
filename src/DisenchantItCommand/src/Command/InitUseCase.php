<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Contract\InitialConfigurationWriterInterface;
use RuntimeException;

final readonly class InitUseCase implements UseCaseInterface
{
    public function __construct(private InitialConfigurationWriterInterface $writer, private string $workingDirectory)
    {
    }

    public function __invoke(RequestInterface $request): Result
    {
        if (!$request instanceof InitRequestInterface || $request->command !== CommandName::Init
            || $request->config !== null || $request->paths !== null || $request->excludes !== null
            || $request->dryRun !== null || ($request->format !== null && !OutputFormat::isValid($request->format))) {
            throw new InvalidArgumentException('Unsupported initialization command.');
        }
        $directory = $request->directory ?? $this->workingDirectory;
        if ($directory !== '' && $this->workingDirectory !== '' && !str_starts_with($directory, '/')) {
            $directory = $this->workingDirectory . '/' . $directory;
        }
        try {
            if ($directory === '' || !str_starts_with($directory, '/')) {
                throw new InvalidArgumentException('Invalid working directory.');
            }
            $this->writer->write($directory);
            return new Result($request->command, Status::Success, true, outputFormat: $request->format ?? 'text');
        } catch (InvalidArgumentException) {
            return new Result(
                $request->command,
                Status::Invalid,
                false,
                diagnostics: [new Diagnostic(DiagnosticCode::PathInvalid)],
                outputFormat: $request->format ?? 'text',
            );
        } catch (RuntimeException) {
            return new Result(
                $request->command,
                Status::Failed,
                false,
                diagnostics: [new Diagnostic(DiagnosticCode::ConfigWrite)],
                outputFormat: $request->format ?? 'text',
            );
        }
    }
}
