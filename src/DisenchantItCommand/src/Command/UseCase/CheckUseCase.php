<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Command\UseCase;

use InvalidArgumentException;
use ItPack\DisenchantIt\ValueObject\Scope\DisenchantScopeInterface;
use ItPack\DisenchantItCommand\Command\Report\Change;
use ItPack\DisenchantItCommand\Command\Report\DiagnosticCode;
use ItPack\DisenchantItCommand\Command\Report\ResultInterface;
use ItPack\DisenchantItCommand\Command\Report\Status;
use ItPack\DisenchantItCommand\Command\Report\VerificationStatus;
use ItPack\DisenchantItCommand\Command\Request\CommandName;
use ItPack\DisenchantItCommand\Command\Request\RequestInterface;
use ValueError;

final class CheckUseCase implements UseCaseInterface
{
    use SourceUseCaseSupport;

    private const CommandName COMMAND = CommandName::Check;

    public function __invoke(RequestInterface $request): ResultInterface
    {
        $this->validateRequest($request);
        $resolved = $this->resolveConfiguration($request);
        if ($resolved instanceof ResultInterface) {
            return $resolved;
        }
        [$configuration, $scope, $minimum, $verifySyntax] = $resolved;
        $sources = $this->readSources($request, $configuration);
        if ($sources instanceof ResultInterface) {
            return $sources;
        }

        $registry = $this->readRegistry($configuration, $sources);
        if ($registry instanceof ResultInterface) {
            return $registry;
        }
        return $this->plan($sources, $scope, $minimum, $verifySyntax, $registry, $configuration['values']);
    }

    private function validateRequest(RequestInterface $request): void
    {
        if ($request->command !== self::COMMAND) {
            throw new ValueError('Unsupported check command.');
        }
    }

    /**
     * @param array<string, array{content: string, fingerprint: string, device: int, inode: int, mode: int}> $sources
     * @param array{path: string, snapshot: ?array{content: string, fingerprint: string, device: int, inode: int, mode: int}}|null $registry
     * @param array<string, mixed> $values
     */
    private function plan(
        array $sources,
        DisenchantScopeInterface $scope,
        int $minimum,
        mixed $verifySyntax,
        ?array $registry,
        array $values,
    ): ResultInterface {
        $promotion = $values['promotion'] ?? [];
        $planned = $this->planSources($sources, $scope, $minimum, $registry, is_array($promotion) ? $promotion : []);
        if ($planned instanceof ResultInterface) {
            return $planned;
        }
        if ($this->exceedsChangeLimit($planned)) {
            return $this->failure(Status::Failed, DiagnosticCode::PlanLimit);
        }
        return $this->verifyAndBuildResult($planned, $verifySyntax);
    }

    /**
     * @param array{changes: list<Change>, files: int, proposed: array<string, string>} $planned
     */
    private function verifyAndBuildResult(array $planned, mixed $verifySyntax): ResultInterface
    {
        $verification = $this->verifyProposed($planned['proposed'], (bool) $verifySyntax);
        if ($verification instanceof ResultInterface) {
            return $verification;
        }
        if ($verification === VerificationStatus::Failed) {
            return $this->verifyFailure($planned);
        }

        try {
            return $this->resultFactory->build(
                self::COMMAND,
                Status::Success,
                true,
                counts: ['files' => $planned['files'], 'changes' => count($planned['changes'])],
                verification: $verification,
                changes: $planned['changes'],
            );
        } catch (InvalidArgumentException) {
            return $this->failure(Status::Failed, DiagnosticCode::PlanLimit);
        }
    }

    /**
     * @param array{changes: list<Change>, files: int, proposed: array<string, string>} $planned
     */
    private function verifyFailure(array $planned): ResultInterface
    {
        return $this->resultFactory->withDiagnosticCodes(
            self::COMMAND,
            Status::Failed,
            false,
            counts: ['files' => $planned['files'], 'changes' => count($planned['changes'])],
            diagnostics: [DiagnosticCode::VerifyFailed],
            verification: VerificationStatus::Failed,
            changes: $planned['changes'],
        );
    }
}
