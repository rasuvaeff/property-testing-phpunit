<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\PhpUnit;

use Rasuvaeff\PropertyTesting\Event\PropertyEvent;
use Rasuvaeff\PropertyTesting\Event\PropertyNotExercised;
use Rasuvaeff\PropertyTesting\PropertyListener;

/**
 * Counts the properties core reports as {@see PropertyNotExercised} — a
 * `PROPERTY_PHASES` without the random phase met a property with no examples,
 * so it passed having checked nothing — and prints one line for all of them
 * when the test run ends, instead of one per property.
 *
 * PHPUnit offers no end-of-run hook without an extension in the consumer's
 * `phpunit.xml`, so the tally is kept per output stream and flushed by a
 * shutdown function registered the first time that stream is used: one line
 * per PHP process (a process-isolated test prints its own).
 *
 * @internal
 */
final class NotExercisedSummary implements PropertyListener
{
    /** @var array<int, self> */
    private static array $byStream = [];

    /** @var array<string, string> The ids counted so far, keyed by themselves: a repeated property counts once. */
    private array $propertyIds = [];

    /**
     * @param \Closure(non-empty-string): void $sink Receives the summary line.
     */
    public function __construct(
        private readonly \Closure $sink,
    ) {}

    /**
     * The tally of `$stream`; created the first time the stream is seen, with
     * its flush handed to `$atExit`.
     *
     * @param resource $stream Where the line goes.
     * @param \Closure(\Closure(): void): void $atExit Schedules the flush for the end of the run.
     */
    public static function of($stream, \Closure $atExit): self
    {
        // Resource ids are never reused within a process, and production code
        // only ever writes to STDERR (output() exists for this package's tests).
        $id = get_resource_id($stream);

        if (isset(self::$byStream[$id])) {
            return self::$byStream[$id];
        }

        $summary = new self(static function (string $line) use ($stream): void {
            if (get_resource_type($stream) === 'stream') {
                fwrite($stream, "\n" . $line . "\n");
            }
        });
        $atExit($summary->flush(...));
        self::$byStream[$id] = $summary;

        return $summary;
    }

    /**
     * The line for `$count` unexercised properties; null when there are none.
     *
     * @return non-empty-string|null
     */
    public static function line(int $count): ?string
    {
        return match (true) {
            $count < 1 => null,
            $count === 1 => '1 property not exercised: PROPERTY_PHASES excludes random and it has no examples',
            default => sprintf('%d properties not exercised: PROPERTY_PHASES excludes random and they have no examples', $count),
        };
    }

    #[\Override]
    public function onEvent(PropertyEvent $event): void
    {
        if ($event instanceof PropertyNotExercised && $event->reason === PropertyNotExercised::REASON_NO_EXAMPLES) {
            $this->propertyIds[$event->propertyId] = $event->propertyId;
        }
    }

    /**
     * Hands the line for the properties counted so far to the sink and starts over.
     */
    public function flush(): void
    {
        $line = self::line(\count($this->propertyIds));
        $this->propertyIds = [];

        if ($line !== null) {
            ($this->sink)($line);
        }
    }
}
