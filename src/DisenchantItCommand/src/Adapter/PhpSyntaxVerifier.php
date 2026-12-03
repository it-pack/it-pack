<?php

declare(strict_types=1);

namespace ItPack\DisenchantItCommand\Adapter;

use ItPack\DisenchantItCommand\Contract\SyntaxVerifierInterface;
use ItPack\DisenchantItCommand\Contract\VerificationException;
use Throwable;

/**
 * Lints proposed source bytes with an isolated `php -l` subprocess.
 *
 * The candidate content is written to a private temporary area outside the target
 * tree and linted there; `php -l` parses the file but never executes, requires or
 * autoloads it. The subprocess uses an explicit argument vector, a wall-clock
 * timeout and bounded output. The private area is always removed. Verification can
 * therefore still perform filesystem IO outside the target tree, but never inside it.
 */
final readonly class PhpSyntaxVerifier implements SyntaxVerifierInterface
{
    private const int DEFAULT_TIMEOUT_SECONDS = 30;

    private const int DEFAULT_MAX_OUTPUT_BYTES = 65536;

    private const int TERMINATE_GRACE_MICROSECONDS = 1000000;

    private const int FORCE_SIGNAL = 9;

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
     */
    private function lint(string $candidate): int
    {
        $pipes = [];
        $process = @proc_open(
            [$this->phpBinary, '-l', $candidate],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new VerificationException('Unable to start the syntax linter.');
        }
        fclose($pipes[0]);
        $streams = [$pipes[1], $pipes[2]];
        foreach ($streams as $stream) {
            stream_set_blocking($stream, false);
        }
        $deadline = microtime(true) + $this->timeoutSeconds;
        $captured = 0;
        while ($streams !== []) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $this->terminate($process, $streams);
                throw new VerificationException('The syntax linter timed out.');
            }

            $read = array_values($streams);
            $write = null;
            $except = null;
            $seconds = (int) floor($remaining);
            $microseconds = (int) (($remaining - $seconds) * 1000000);
            $selected = @stream_select($read, $write, $except, $seconds, $microseconds);
            if ($selected === false) {
                $this->terminate($process, $streams);
                throw new VerificationException('Unable to read the syntax linter output.');
            }
            if ($selected === 0) {
                continue;
            }

            foreach ($read as $stream) {
                $index = array_search($stream, $streams, true);
                if ($index === false) {
                    continue;
                }
                $chunk = fread($stream, 8192);
                if ($captured < $this->maxOutputBytes && is_string($chunk)) {
                    $captured += strlen($chunk);
                }
                if (feof($stream)) {
                    @fclose($stream);
                    unset($streams[$index]);
                }
            }
        }

        // EOF on stdout/stderr does not mean the process has exited: a wrapper may
        // close its pipes and keep running. Keep enforcing the deadline until exit.
        $this->awaitExit($process, $deadline);

        return proc_close($process);
    }

    /**
     * Poll the linter until it exits or the deadline passes, so a stalled wrapper
     * cannot block verification past the configured timeout.
     *
     * @param resource $process
     */
    private function awaitExit($process, float $deadline): void
    {
        while (true) {
            $status = @proc_get_status($process);
            if (!$status['running']) {
                return;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $this->terminate($process, []);
                throw new VerificationException('The syntax linter timed out.');
            }
            usleep(min(1000, (int) max(1, $remaining * 1000000)));
        }
    }

    /**
     * Close any open pipes and terminate the linter after a timeout or read error.
     * A bounded grace period follows SIGTERM before escalating to a forced kill, so
     * a process that ignores SIGTERM cannot block proc_close indefinitely.
     *
     * @param resource $process
     * @param array<int, resource> $streams
     */
    private function terminate($process, array $streams): void
    {
        foreach ($streams as $stream) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
        @proc_terminate($process);
        $grace = microtime(true) + self::TERMINATE_GRACE_MICROSECONDS / 1000000;
        while (true) {
            $status = @proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $grace) {
                @proc_terminate($process, self::FORCE_SIGNAL);
                break;
            }
            usleep(1000);
        }
        @proc_close($process);
    }
}
