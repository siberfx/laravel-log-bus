<?php

declare(strict_types=1);

namespace Siberfx\LogBus\Monolog;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Siberfx\LogBus\Data\LogEntry;
use Siberfx\LogBus\LogBusManager;

/**
 * Monolog handler that puts records on the log bus instead of writing a file.
 *
 * Records are buffered and handed over in batches; see config/log-bus.php ("buffer").
 */
class LogBusHandler extends AbstractProcessingHandler
{
    /** How often flush() re-runs when writing a batch produced new records itself. */
    private const int MAX_FLUSH_PASSES = 3;

    /** @var list<LogEntry> */
    protected array $buffer = [];

    protected bool $flushing = false;

    public function __construct(
        protected LogBusManager $bus,
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
        protected int $bufferSize = 50,
        protected ?Level $flushLevel = Level::Error,
    ) {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        $this->buffer[] = LogEntry::fromRecord($record);

        if ($this->flushing) {
            // A store logged something while we were writing; it goes out with the next pass.
            return;
        }

        if (count($this->buffer) >= $this->bufferSize
            || ($this->flushLevel !== null && $record->level->value >= $this->flushLevel->value)) {
            $this->flush();
        }
    }

    /**
     * Hand every buffered record to the bus.
     */
    public function flush(): void
    {
        if ($this->flushing || $this->buffer === []) {
            return;
        }

        $this->flushing = true;

        try {
            for ($pass = 0; $pass < self::MAX_FLUSH_PASSES && $this->buffer !== []; $pass++) {
                $entries = $this->buffer;
                $this->buffer = [];

                $this->bus->dispatch($entries);
            }
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * The number of records waiting to be written.
     */
    public function pending(): int
    {
        return count($this->buffer);
    }

    public function close(): void
    {
        $this->flush();
    }

    public function reset(): void
    {
        $this->flush();

        parent::reset();
    }
}
