<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Infrastructure\Support\Concerns;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Adds level-based, self-identifying logging to a class through an injected PSR-3 logger.
 *
 * Every message is prefixed with the class's short name (`[ClassName] message`), and every
 * context array is tagged with the fully-qualified class under `action` and recursively
 * masked so sensitive keys (card number, cvv, tokens, secrets, …) never reach the log.
 * {@see logTimedAction()} additionally records how long a callback took under `duration_ms`.
 *
 * Framework-agnostic by design: the consuming class supplies the destination via
 * {@see logger()}, so the trait needs no facade, container, or request context.
 *
 * Logging never changes what the logged code does: a logger that throws (an unwritable log
 * file, a broken handler) is ignored, so the caller always gets the operation's own result or
 * its own exception.
 */
trait LogsAction
{
    /**
     * The PSR-3 logger this trait writes to.
     */
    abstract protected function logger(): LoggerInterface;

    /**
     * @param  array<string, mixed>  $context
     */
    protected function logDebug(string $message, array $context = []): void
    {
        $this->executeLogging('debug', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function logInfo(string $message, array $context = []): void
    {
        $this->executeLogging('info', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function logWarning(string $message, array $context = []): void
    {
        $this->executeLogging('warning', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function logError(string $message, array $context = []): void
    {
        $this->executeLogging('error', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function logCritical(string $message, array $context = []): void
    {
        $this->executeLogging('critical', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function logAlert(string $message, array $context = []): void
    {
        $this->executeLogging('alert', $message, $context);
    }

    /**
     * Run a callback, then log the message with how long it took (`duration_ms`).
     *
     * The timing is logged whether the callback returns or throws — on a throw the log is
     * still written and the exception propagates unchanged. The line is written in a `finally`
     * block, where an exception from the logger would replace the callback's value or its
     * exception, so a logger that throws is ignored ({@see executeLogging()}).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  array<string, mixed>  $context
     * @return T
     */
    protected function logTimedAction(string $message, callable $callback, array $context = []): mixed
    {
        $start = microtime(true);

        try {
            return $callback();
        } finally {
            $duration = round((microtime(true) - $start) * 1000, 2);
            $this->logInfo($message, array_merge($context, ['duration_ms' => $duration]));
        }
    }

    /**
     * Write one line to the logger, ignoring a logger that throws.
     *
     * A log line is a side effect of the operation it describes, never part of it. When the
     * logger fails, the line is lost and nothing else changes: the caller still gets the
     * operation's result, or the operation's own exception.
     *
     * @param  array<string, mixed>  $context
     */
    private function executeLogging(string $level, string $message, array $context): void
    {
        try {
            $this->logger()->log($level, $this->buildLogMessage($message), $this->buildLogContext($context));
        } catch (Throwable) {
        }
    }

    /**
     * The label the message is prefixed with — the class short name by default.
     *
     * Override to identify the log by something else (e.g. a decorator that has no
     * meaningful "action" of its own can return the subject it wraps).
     */
    protected function logName(): string
    {
        return class_basename(static::class);
    }

    /**
     * The base context merged into every log line — the fully-qualified class by default.
     *
     * Override to change or drop it — a generic wrapper whose class is already in the
     * message prefix can return `[]` (or its own injected context) to avoid the noise.
     *
     * @return array<string, mixed>
     */
    protected function baseLogContext(): array
    {
        return ['action' => static::class];
    }

    private function buildLogMessage(string $message): string
    {
        return sprintf('[%s] %s', $this->logName(), $message);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<array-key, mixed>
     */
    private function buildLogContext(array $context): array
    {
        return $this->maskSensitiveData(array_merge($this->baseLogContext(), $context));
    }

    /**
     * Recursively replace the value of any sensitive key with a masked placeholder.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function maskSensitiveData(array $data): array
    {
        $sensitiveKeys = [
            'password', 'password_confirmation', 'cvv', 'card_number', 'pan',
            'token', 'secret', 'key', 'api_key', 'shared_secret', 'authorization',
        ];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->maskSensitiveData($value);

                continue;
            }

            if (in_array(strtolower((string) $key), $sensitiveKeys, true)) {
                $data[$key] = '********';
            }
        }

        return $data;
    }
}
