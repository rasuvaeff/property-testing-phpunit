<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\PhpUnit\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rasuvaeff\PropertyTesting\Event\PropertyNotExercised;
use Rasuvaeff\PropertyTesting\Event\PropertyStarted;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\PhpUnit\NotExercisedSummary;
use Rasuvaeff\PropertyTesting\PhpUnit\PropertyCheck;
use Rasuvaeff\PropertyTesting\PhpUnit\PropertyTesting;
use Rasuvaeff\PropertyTesting\PhpUnit\Tests\Support\Env;
use Rasuvaeff\PropertyTesting\Runner\Phase;

#[CoversClass(NotExercisedSummary::class)]
#[CoversClass(PropertyCheck::class)]
#[CoversTrait(PropertyTesting::class)]
final class NotExercisedSummaryTest extends TestCase
{
    use PropertyTesting;

    #[DataProvider('lineProvider')]
    public function testWordsTheLineForTheCount(int $count, ?string $expected): void
    {
        self::assertSame($expected, NotExercisedSummary::line($count));
    }

    /**
     * @return iterable<string, array{int, ?string}>
     */
    public static function lineProvider(): iterable
    {
        yield 'none' => [0, null];
        yield 'negative' => [-1, null];
        yield 'one' => [1, '1 property not exercised: PROPERTY_PHASES excludes random and it has no examples'];
        yield 'two' => [2, '2 properties not exercised: PROPERTY_PHASES excludes random and they have no examples'];
    }

    public function testCountsOnlyNotExercisedEventsAndPrintsOneLinePerFlush(): void
    {
        $lines = [];
        $summary = new NotExercisedSummary(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $summary->onEvent(new PropertyNotExercised('A::a', PropertyNotExercised::REASON_NO_EXAMPLES));
        $summary->onEvent(new PropertyNotExercised('A::b', 'some-future-reason'));
        $summary->onEvent(new PropertyStarted('A::c', 1, 1));
        $summary->onEvent(new PropertyNotExercised('A::d', PropertyNotExercised::REASON_NO_EXAMPLES));
        $summary->onEvent(new PropertyNotExercised('A::d', PropertyNotExercised::REASON_NO_EXAMPLES));
        $summary->flush();
        $summary->flush();
        $summary->onEvent(new PropertyNotExercised('A::e', PropertyNotExercised::REASON_NO_EXAMPLES));
        $summary->flush();

        self::assertSame([
            '2 properties not exercised: PROPERTY_PHASES excludes random and they have no examples',
            '1 property not exercised: PROPERTY_PHASES excludes random and it has no examples',
        ], $lines);
    }

    public function testOneTallyAndOneScheduledFlushPerStream(): void
    {
        $scheduled = [];
        $atExit = static function (\Closure $flush) use (&$scheduled): void {
            $scheduled[] = $flush;
        };
        $stream = $this->memoryStream();
        $other = $this->memoryStream();

        $first = NotExercisedSummary::of($stream, $atExit);
        $second = NotExercisedSummary::of($stream, $atExit);
        $foreign = NotExercisedSummary::of($other, $atExit);

        self::assertSame($first, $second);
        self::assertNotSame($first, $foreign);
        self::assertCount(2, $scheduled);

        $first->onEvent(new PropertyNotExercised('A::a', PropertyNotExercised::REASON_NO_EXAMPLES));
        $scheduled[0]();

        self::assertSame("\n1 property not exercised: PROPERTY_PHASES excludes random and it has no examples\n", $this->contents($stream));
        self::assertSame('', $this->contents($other));
    }

    public function testAClosedStreamGetsAFreshTallyAndItsFlushWritesNothing(): void
    {
        $scheduled = [];
        $atExit = static function (\Closure $flush) use (&$scheduled): void {
            $scheduled[] = $flush;
        };
        $stream = $this->memoryStream();
        $closed = NotExercisedSummary::of($stream, $atExit);
        $closed->onEvent(new PropertyNotExercised('A::a', PropertyNotExercised::REASON_NO_EXAMPLES));
        fclose($stream);

        $scheduled[0]();
        $fresh = NotExercisedSummary::of($this->memoryStream(), $atExit);

        self::assertNotSame($closed, $fresh);
    }

    public function testCheckCountsPropertiesThatPropertyPhasesLeavesUnexercised(): void
    {
        $restore = Env::set('PROPERTY_PHASES', 'examples,corpus');
        $stdout = $this->memoryStream();
        $stderr = $this->memoryStream();

        try {
            foreach (['a', 'b'] as $id) {
                $this->forAll(['n' => Gen::intBetween(0, 9)])
                    ->id('unexercised-' . $id)
                    ->output($stdout, $stderr)
                    ->check(static function (int $n): void {
                        self::fail('never reached');
                    });
            }

            $this->forAll(['n' => Gen::intBetween(0, 9)])
                ->id('unexercised-with-example')
                ->examples([[1]])
                ->output($stdout, $stderr)
                ->check(static function (int $n): void {
                    self::assertSame(1, $n);
                });
        } finally {
            $restore();
        }

        self::assertSame('', $this->contents($stderr));

        NotExercisedSummary::of($stderr, static function (\Closure $flush): void {})->flush();

        self::assertSame("\n2 properties not exercised: PROPERTY_PHASES excludes random and they have no examples\n", $this->contents($stderr));
    }

    public function testARealRunEndsWithOneSummaryLineOnStderr(): void
    {
        // The shutdown path end to end, in a child PHPUnit process whose stderr
        // is a pipe: nothing reaches this suite's own stderr.
        $root = \dirname(__DIR__);
        $process = proc_open(
            [\PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-configuration', '--bootstrap', $root . '/vendor/autoload.php', $root . '/tests/Fixture/UnexercisedPropertiesFixture.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            ['PROPERTY_PHASES' => 'examples,corpus'] + getenv(),
        );
        \assert(\is_resource($process));
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertSame("\n2 properties not exercised: PROPERTY_PHASES excludes random and they have no examples\n", $stderr);
    }

    public function testPhasesPinnedWithoutRandomOnAPropertyWithoutExamplesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('runs without Phase::Random but declares no examples');

        $this->forAll(['n' => Gen::intBetween(0, 9)])
            ->phases([Phase::Examples, Phase::Corpus])
            ->check(static function (int $n): void {
                self::assertGreaterThanOrEqual(0, $n);
            });
    }

    /**
     * @return resource
     */
    private function memoryStream()
    {
        $stream = fopen('php://memory', 'r+');
        \assert(\is_resource($stream));

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private function contents($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
