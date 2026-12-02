<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantItCommand\Command\Report\ConfigurationExplanation;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultFactory;
use ItPack\DisenchantItCommand\Command\Report\ResultFactoryInterface;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\OutputFormat;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ItPack\DisenchantItCommand\Contract\ConfigurationResolverInterface;
use RuntimeException;
use Throwable;
use ValueError;

final readonly class ConfigurationUseCase implements UseCaseInterface
{
    /** @param array<string, string> $environment */
    public function __construct(
        private ConfigurationResolverInterface $resolver,
        private string $directory,
        private array $environment = [],
        private ResultFactoryInterface $resultFactory = new ResultFactory(),
    ) {
    }

    public function __invoke(RequestInterface $request): ResultInterface
    {
        $this->validateCommand($request);
        if ($this->hasUnsupportedFields($request)) {
            return $this->failure($request, Status::Invalid, DiagnosticCode::ConfigInvalid);
        }

        try {
            $resolved = $this->resolver->resolve($this->directory, $request->config, $this->environment);
            [$resolved, $format] = new ConfigurationOutput()->apply($resolved, $request->format);
            return $this->success($request, $resolved, $format);
        } catch (InvalidArgumentException | ValueError) {
            return $this->failure($request, Status::Invalid, DiagnosticCode::ConfigInvalid);
        } catch (RuntimeException) {
            return $this->failure($request, Status::Failed, DiagnosticCode::ConfigRead);
        } catch (Throwable) {
            return $this->failure($request, Status::Failed, DiagnosticCode::Internal);
        }
    }

    private function validateCommand(RequestInterface $request): void
    {
        if (!in_array($request->command, [CommandName::ConfigValidate, CommandName::ConfigExplain], true)) {
            throw new InvalidArgumentException('Unsupported configuration command.');
        }
    }

    private function hasUnsupportedFields(RequestInterface $request): bool
    {
        return $request->paths !== null || $request->excludes !== null || $request->dryRun !== null;
    }

    /** @param array{values: array<string, mixed>, origins: array<string, string>} $resolved */
    private function success(RequestInterface $request, array $resolved, string $format): ResultInterface
    {
        $explanation = $request->command === CommandName::ConfigExplain
            ? new ConfigurationExplanation($resolved['values'], $resolved['origins'])
            : null;

        return $this->resultFactory->build(
            $request->command,
            Status::Success,
            true,
            configuration: $explanation,
            outputFormat: $format,
        );
    }

    private function failure(RequestInterface $request, Status $status, DiagnosticCode $diagnostic): ResultInterface
    {
        return $this->resultFactory->withDiagnosticCodes(
            $request->command,
            $status,
            false,
            diagnostics: [$diagnostic],
            outputFormat: OutputFormat::isValid($request->format) ? $request->format : OutputFormat::DEFAULT,
        );
    }
}
