<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\SyntaxVerifierInterface;
use ItPack\DisenchantItCommand\Contract\VerificationException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Lints proposed source bytes with an isolated `php -l` subprocess.
 *
 * The candidate content is written to a private temporary area outside the target
 * tree and linted there; `php -l` parses the file but never executes, requires or
 * autoloads it. The subprocess uses an explicit argument vector, a wall-clock
 * timeout enforced by Symfony Process, inherited cwd and environment, closed
 * standard input and output discarded without buffering (both streams are
 * redirected away from PHP by the process component). The private area is always
 * removed. Verification can therefore still perform filesystem IO outside the
 * target tree, but never inside it.
 *
 * The configured timeout is applied explicitly; Symfony's own 60-second default is
 * never relied upon. When the deadline passes Symfony stops the child with SIGTERM
 * followed immediately by SIGKILL (no grace window), so a SIGTERM-resistant child
 * is still bounded, although termination of the whole process tree is not
 * guaranteed.
 */
final readonly class PhpSyntaxVerifier implements SyntaxVerifierInterface
{
    private const int DEFAULT_TIMEOUT_SECONDS = 30;

    private const int DEFAULT_MAX_OUTPUT_BYTES = 65536;

    public function __construct(
        private string $phpBinary = PHP_BINARY,
        private int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private int $maxOutputBytes = self::DEFAULT_MAX_OUTPUT_BYTES,
    ) {
        if ($phpBinary === '' || $this->timeoutSeconds < 1 || $this->maxOutputBytes < 1) {
            throw new VerificationException('Invalid syntax verifier configuration.');
        }
    }

    public function isSyntaxValid(string $content): bool
    {
        $area = $this->createPrivateArea();
        try {
            $candidate = $area . '/candidate.php';
            if (@file_put_contents($candidate, $content) !== strlen($content)) {
                throw new VerificationException('Unable to stage candidate content.');
            }

            return $this->lint($candidate) === 0;
        } finally {
            $this->removePrivateArea($area);
        }
    }

    private function createPrivateArea(): string
    {
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $area = sys_get_temp_dir() . '/disenchant-lint-' . bin2hex(random_bytes(12));
            if (@mkdir($area, 0o700)) {
                return $area;
            }
        }

        throw new VerificationException('Unable to create a private verification area.');
    }

    private function removePrivateArea(string $area): void
    {
        try {
            $candidate = $area . '/candidate.php';
            if (is_file($candidate)) {
                @unlink($candidate);
            }
            @rmdir($area);
        } catch (Throwable) {
            // Cleanup must not replace the verification verdict.
        }
    }

    /**
     * Run the linter and return its exit code (0 when the content is valid).
     *
     * Output is discarded without buffering: both streams are redirected away
     * from PHP by the process component, so the configured `maxOutputBytes`
     * remains a validated construction argument but no longer enforces a
     * failure threshold. A non-zero lint result is an ordinary invalid-syntax
     * verdict, not an infrastructure failure.
     */
    private function lint(string $candidate): int
    {
        $process = new Process([$this->phpBinary, '-l', $candidate]);
        $process->setTimeout((float) $this->timeoutSeconds);
        $process->disableOutput();

        try {
            $process->run();
        } catch (ProcessStartFailedException) {
            throw new VerificationException('Unable to start the syntax linter.');
        } catch (ProcessTimedOutException) {
            throw new VerificationException('The syntax linter timed out.');
        } catch (ProcessSignaledException) {
            throw new VerificationException('The syntax linter was terminated by a signal.');
        } catch (Throwable $throwable) {
            throw new VerificationException('Unable to run the syntax linter.');
        }

        $exitCode = $process->getExitCode();
        if ($exitCode === null || $exitCode === 127) {
            throw new VerificationException('Unable to start the syntax linter.');
        }

        return $exitCode;
    }
}
