<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\ResultFactoryInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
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
        $request = new InitRequestValidator()->validate($request);
        $outputFormat = $request->format ?? OutputFormat::DEFAULT;
        $directory = $request->directory ?? $this->workingDirectory;
        try {
            $this->writer->write(new InitDirectory()->resolve($directory, $this->workingDirectory));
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
