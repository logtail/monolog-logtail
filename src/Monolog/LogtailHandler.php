<?php declare(strict_types=1);

/*
 * This file is part of the logtail/monolog-logtail package.
 *
 * (c) Better Stack
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Logtail\Monolog;

use Monolog\Handler\BufferHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Sends buffered logs to Logtail.
 */
class LogtailHandler extends BufferHandler
{
    const DEFAULT_BUBBLE = true;
    const DEFAULT_BUFFER_LIMIT = 1000;
    const DEFAULT_FLUSH_ON_OVERFLOW = true;
    const DEFAULT_FLUSH_INTERVAL_MILLISECONDS = 5000;

    private ?int $flushIntervalMs;
    private int|float|null $highResolutionTimeOfNextFlush;

    /**
     * @param string           $sourceToken         Logtail source token
     * @param int|string|Level $level               The minimum logging level at which this handler will be triggered
     * @param bool             $bubble              Whether the messages that are handled can bubble up the stack or not
     * @param string           $endpoint            Logtail ingesting endpoint
     * @param int              $bufferLimit         How many entries should be buffered at most, see $flushOnOverflow for what happens beyond that
     * @param bool             $flushOnOverflow     If true (default), the buffer is flushed when the max size has been reached, if false the oldest entry is discarded
     * @param int              $connectionTimeoutMs The maximum time in milliseconds that you allow the connection phase to the server to take
     * @param int              $timeoutMs           The maximum time in milliseconds that you allow a transfer operation to take
     * @param int|null         $flushIntervalMs     The time in milliseconds after which next log record will trigger flushing all logs. Null to disable
     * @param bool             $throwExceptions     Whether to throw exceptions when sending logs fails
     */
    public function __construct(
        string $sourceToken,
        int|string|Level $level = Level::Debug,
        bool $bubble = self::DEFAULT_BUBBLE,
        string $endpoint = LogtailClient::URL,
        int $bufferLimit = self::DEFAULT_BUFFER_LIMIT,
        bool $flushOnOverflow = self::DEFAULT_FLUSH_ON_OVERFLOW,
        int $connectionTimeoutMs = LogtailClient::DEFAULT_CONNECTION_TIMEOUT_MILLISECONDS,
        int $timeoutMs = LogtailClient::DEFAULT_TIMEOUT_MILLISECONDS,
        ?int $flushIntervalMs = self::DEFAULT_FLUSH_INTERVAL_MILLISECONDS,
        bool $throwExceptions = SynchronousLogtailHandler::DEFAULT_THROW_EXCEPTION
    ) {
        parent::__construct(new SynchronousLogtailHandler($sourceToken, $level, $bubble, $endpoint, $connectionTimeoutMs, $timeoutMs, $throwExceptions, withDefaultProcessors: false), $bufferLimit, $level, $bubble, $flushOnOverflow);
        // The buffer runs its processors as each record is logged. The synchronous handler would run them only at the
        // flush, when the call stack the IntrospectionProcessor reads no longer leads to the code that logged.
        foreach (SynchronousLogtailHandler::defaultProcessors($level) as $processor) {
            $this->pushProcessor($processor);
        }
        $this->flushIntervalMs = $flushIntervalMs;
        $this->setHighResolutionTimeOfLastFlush();
    }

    /**
     * @inheritDoc
     */
    public function handle(LogRecord $record): bool
    {
        $return = parent::handle($record);

        if ($this->highResolutionTimeOfNextFlush !== null && $this->highResolutionTimeOfNextFlush <= hrtime(true)) {
            $this->flush();
            $this->setHighResolutionTimeOfLastFlush();
        }

        return $return;
    }

    /**
     * @inheritDoc
     */
    public function flush(): void
    {
        try {
            parent::flush();
        } finally {
            // A failed batch is dropped, not sent again by the next flush or the shutdown close():
            // LogtailClient::send() has already retried it, and Better Stack answers a rejected one the same way.
            $this->clear();
            $this->setHighResolutionTimeOfLastFlush();
        }
    }

    private function setHighResolutionTimeOfLastFlush(): void
    {
        $currentHighResolutionTime = hrtime(true);
        if ($this->flushIntervalMs === null || $currentHighResolutionTime === false) {
            $this->highResolutionTimeOfNextFlush = null;

            return;
        }

        // hrtime(true) returns nanoseconds, converting flushIntervalMs from milliseconds to nanoseconds
        $this->highResolutionTimeOfNextFlush = $currentHighResolutionTime + $this->flushIntervalMs * 1e+6;
    }
}
