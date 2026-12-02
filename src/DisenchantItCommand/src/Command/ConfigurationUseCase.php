<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command;

use InvalidArgumentException;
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
        if (!in_array($request->command, [CommandName::ConfigValidate, CommandName::ConfigExplain], true)) {
            throw new InvalidArgumentException('Unsupported configuration command.');
        }

        try {
            $resolved = $this->resolver->resolve($this->directory, $request->config, $this->environment);
            $output = $resolved['values']['output'] ?? null;
            if (!is_array($output)) {
                throw new InvalidArgumentException('Invalid output configuration.');
            }
            $format = $request->format ?? ($output['format'] ?? null);
            if (!OutputFormat::isValid($format)) {
                throw new InvalidArgumentException('Invalid output format.');
            }
            if ($request->format !== null) {
                $output['format'] = $format;
                $resolved['values']['output'] = $output;
                $resolved['origins']['output.format'] = 'cli';
            }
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
        } catch (InvalidArgumentException | ValueError) {
            $outputFormat = $request->format !== null
                && OutputFormat::isValid($request->format)
                ? $request->format
                : 'text';
            return $this->resultFactory->withDiagnosticCodes(
                $request->command,
                Status::Invalid,
                false,
                diagnostics: [DiagnosticCode::ConfigInvalid],
                outputFormat: $outputFormat,
            );
        } catch (RuntimeException) {
            $outputFormat = $request->format !== null
                && OutputFormat::isValid($request->format)
                ? $request->format
                : 'text';
            return $this->resultFactory->withDiagnosticCodes(
                $request->command,
                Status::Failed,
                false,
                diagnostics: [DiagnosticCode::ConfigRead],
                outputFormat: $outputFormat,
            );
        } catch (Throwable) {
            $outputFormat = OutputFormat::isValid($request->format) ? $request->format : 'text';
            return $this->resultFactory->withDiagnosticCodes(
                $request->command,
                Status::Failed,
                false,
                diagnostics: [DiagnosticCode::Internal],
                outputFormat: $outputFormat,
            );
        }
    }
}
