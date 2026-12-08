<?php

declare(strict_types=1);

namespace Hyprpay\Payments\Tests\Support;

use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * PSR-3 logger that throws on every call, as a logger with an unwritable file would.
 */
final class FailingLogger extends AbstractLogger
{
    /**
     * Throw instead of writing the record.
     *
     * @param  mixed  $level
     * @param  array<mixed>  $context
     *
     * @throws RuntimeException Always.
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        throw new RuntimeException('Log file is not writable');
    }
}
