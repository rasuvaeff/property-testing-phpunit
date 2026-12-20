<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\PhpUnit\Tests;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\IncompleteTestError;
use PHPUnit\Framework\SkippedWithMessageException;
use PHPUnit\Framework\TestCase;
use Rasuvaeff\PropertyTesting\Arbitrary\IntArbitrary;
use Rasuvaeff\PropertyTesting\Assume;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\CoverageViolationException;
use Rasuvaeff\PropertyTesting\DeadlineExceededException;
use Rasuvaeff\PropertyTesting\Event\PropertyStarted;
use Rasuvaeff\PropertyTesting\Event\RunStarted;
use Rasuvaeff\PropertyTesting\ExampleViolationException;
use Rasuvaeff\PropertyTesting\GaveUpException;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Generate;
use Rasuvaeff\PropertyTesting\PhpUnit\PhpUnitTrialExecutor;
use Rasuvaeff\PropertyTesting\PhpUnit\PropertyCheck;
use Rasuvaeff\PropertyTesting\PhpUnit\PropertyTesting;
use Rasuvaeff\PropertyTesting\PhpUnit\Tests\Support\Env;
use Rasuvaeff\PropertyTesting\PhpUnit\Tests\Support\FakeClock;
use Rasuvaeff\PropertyTesting\PhpUnit\Tests\Support\MockFactory;
use Rasuvaeff\PropertyTesting\PhpUnit\Tests\Support\RecordingListener;
use Rasuvaeff\PropertyTesting\PhpUnit\Tests\Support\Saver;
use Rasuvaeff\PropertyTesting\PhpUnit\VerboseListener;
use Rasuvaeff\PropertyTesting\PropertyViolationException;
use Rasuvaeff\PropertyTesting\Runner\FilesystemCorpus;
use Rasuvaeff\PropertyTesting\Runner\Phase;
use Rasuvaeff\PropertyTesting\Runner\ShrinkMode;
use Rasuvaeff\PropertyTesting\Target;
use Rasuvaeff\PropertyTesting\TimeBudgetExceededException;

#[CoversClass(PropertyCheck::class)]
#[CoversClass(PhpUnitTrialExecutor::class)]
#[CoversClass(VerboseListener::class)]
#[CoversTrait(PropertyTesting::class)]
final class PropertyCheckTest extends TestCase
{
    use PropertyTesting;

    /** @var \Closure(): void */
    private \Closure $restoreEnv;

    protected function setUp(): void
    {
        $this->restoreEnv = Env::isolateProperty();
    }

    protected function tearDown(): void
    {
        ($this->restoreEnv)();
    }

    public function testPassingPropertyCountsAnAssertion(): void
    {
        $before = $this->numberOfAssertionsPerformed();

        $this->forAll(['left' => Gen::stringAscii(), 'right' => Gen::stringAscii()])
            ->runs(50)
            ->check(static function (string $left, string $right): void {
                self::assertSame(strlen($left) + strlen($right), strlen($left . $right));
            });

        self::assertGreaterThan($before, $this->numberOfAssertionsPerformed());
    }

    public function testAPropertyWhoseEveryRunIsSkippedIsASkippedTest(): void
    {
        // markTestSkipped() inside the body used to be caught as a failure
        // and shrunk toward the smallest input that still "fails".
        $this->expectException(SkippedWithMessageException::class);
        $this->expectExceptionMessage('no redis here');

        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(5)
            ->check(static function (int $value): void {
                self::markTestSkipped('no redis here');
            });
    }

    public function testAPropertyWhoseEveryRunIsIncompleteIsAnIncompleteTest(): void
    {
        $this->expectException(IncompleteTestError::class);

        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(5)
            ->check(static function (int $value): void {
                self::markTestIncomplete('not yet');
            });
    }

    public function testAPartlySkippedPropertyDiscardsTheSkippedRuns(): void
    {
        // Skipped runs are discards: with runs 2 and maxDiscards 2 the budget
        // is exhausted by the skips before two checks are made.
        $calls = 0;

        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(2)
                ->maxDiscards(2)
                ->check(static function (int $value) use (&$calls): void {
                    if (++$calls !== 2) {
                        self::markTestSkipped('most runs');
                    }
                });

            self::fail('expected the discard budget to be exhausted');
        } catch (AssertionFailedError $e) {
            self::assertInstanceOf(GaveUpException::class, $e->getPrevious());
        }
    }

    #[DataProvider('dataSets')]
    public function testTheCorpusIdCarriesTheDataSetName(int $upper): void
    {
        // Each data set builds its own property; without the set's name in
        // the id, one set's replay would prune the other set's regression.
        $check = $this->forAll(['value' => Gen::intBetween(0, $upper)]);

        self::assertSame(self::class . '::testTheCorpusIdCarriesTheDataSetName with data set "' . $this->dataName() . '"', $check->currentId());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function dataSets(): iterable
    {
        yield 'small' => [1];
        yield 'large' => [1_000];
    }

    public function testFalsifiedPropertyBecomesAnAssertionFailureWithTheEngineMessage(): void
    {
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->runs(100)
                ->seed(42)
                ->check(static function (int $value): void {
                    self::assertLessThan(100, $value);
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            self::assertInstanceOf(PropertyViolationException::class, $failure->getPrevious());
            self::assertStringContainsString('seed=42', $failure->getMessage());
            self::assertStringContainsString('Shrunk:   value=100', $failure->getMessage());
        }
    }

    /**
     * The trap README warns about (#87): a mock with `expects()` created
     * before `check()` is shared by every run, so the second run breaks the
     * expectation and the property reports it as a counterexample. Pinned so
     * the documented message stays true.
     */
    public function testAMockCreatedOutsideCheckReportsItsExpectationAsACounterexample(): void
    {
        $saver = (new MockFactory('mockFactory'))->mockOf(Saver::class);
        $saver->expects(self::once())->method('save');

        try {
            $this->forAll(['x' => Gen::intBetween(1, 100)])
                ->runs(50)
                ->seed(1)
                ->check(static function (int $x) use ($saver): void {
                    $saver->save($x);
                    self::assertGreaterThan(0, $x);
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            $violation = $failure->getPrevious();
            self::assertInstanceOf(PropertyViolationException::class, $violation);
            self::assertInstanceOf(ExpectationFailedException::class, $violation->getCounterExample()->failure);
            self::assertStringContainsString('falsified after 1 successful run', $failure->getMessage());
            self::assertStringContainsString('was not expected to be called more than once', $failure->getMessage());
        }
    }

    public function testAssumeDiscardsInsideThePropertyNeverSkipTheTest(): void
    {
        $listener = new RecordingListener();

        $this->forAll(['value' => Gen::intBetween(0, 1_000)])
            ->runs(30)
            ->seed(7)
            ->listeners($listener)
            ->check(static function (int $value): void {
                Assume::that($value % 2 === 0);

                self::assertSame(0, $value % 2);
            });

        // Discarded attempts were retried until 30 checks completed: the
        // property passed and the test was never marked skipped.
        self::assertGreaterThanOrEqual(30, $listener->count(RunStarted::class));
    }

    public function testThrowsPassesWhenEveryTrialThrowsTheExpectedClass(): void
    {
        // The property-level replacement for expectException(), which never
        // sees a throw from inside a property body.
        $before = $this->numberOfAssertionsPerformed();

        $this->forAll(['value' => Gen::intBetween(0, 1_000)])
            ->runs(25)
            ->seed(9)
            ->throws(\DomainException::class)
            ->check(static function (int $value): void {
                throw new \DomainException('too big: ' . $value);
            });

        self::assertGreaterThan($before, $this->numberOfAssertionsPerformed());
    }

    public function testThrowsAcceptsASubclassOfTheExpectedClass(): void
    {
        $this->forAll(['value' => Gen::intBetween(0, 100)])
            ->runs(10)
            ->seed(3)
            ->throws(\LogicException::class)
            ->check(static function (int $value): void {
                throw new \DomainException((string) $value);
            });
    }

    /**
     * PHPUnit's assertion failure is an `\Exception`; a `throws()` naming a
     * class it is an instance of would pass a falsified body (#54).
     */
    #[DataProvider('assertionBaseClassProvider')]
    public function testThrowsRefusesAClassAFailedAssertionIsAnInstanceOf(string $class): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Invalid expected exception class "%s": a failed assertion is an instance of it', $class));

        $this->forAll(['value' => Gen::intBetween(0, 10)])->throws($class);
    }

    /** @return iterable<string, array{string}> */
    public static function assertionBaseClassProvider(): iterable
    {
        yield 'Exception' => [\Exception::class];
        yield 'RuntimeException, the base of every PHPUnit exception' => [\RuntimeException::class];
        yield 'Throwable' => [\Throwable::class];
        yield 'AssertionFailedError' => [AssertionFailedError::class];
    }

    public function testAFailedAssertionIsNeverTheExpectedThrow(): void
    {
        // The executor's half of #54, through a subclass the check cannot
        // refuse up front: ExpectationFailedException extends
        // AssertionFailedError, and a body whose assertion fails must fail
        // even when that very class is the one expected.
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(5)
                ->seed(3)
                ->throws(ExpectationFailedException::class)
                ->check(static function (int $value): void {
                    self::assertSame($value, $value + 1);
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            self::assertInstanceOf(PropertyViolationException::class, $failure->getPrevious());
        }
    }

    public function testThrowsFailsWhenTheBodyReturnsNormally(): void
    {
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(10)
                ->seed(3)
                ->throws(\DomainException::class)
                ->check(static function (int $value): void {});

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            $previous = $failure->getPrevious();
            self::assertInstanceOf(PropertyViolationException::class, $previous);

            $reason = $previous->getPrevious();
            self::assertInstanceOf(\RuntimeException::class, $reason);
            self::assertSame('Expected DomainException to be thrown, but it was not', $reason->getMessage());
        }
    }

    public function testThrowsFailsWhenTheBodyThrowsAnotherClass(): void
    {
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(10)
                ->seed(3)
                ->throws(\DomainException::class)
                ->check(static function (int $value): void {
                    throw new \RangeException('wrong one');
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            $previous = $failure->getPrevious();
            self::assertInstanceOf(PropertyViolationException::class, $previous);

            // The unexpected throw itself is the counterexample's failure,
            // exactly as it would be without throws().
            self::assertInstanceOf(\RangeException::class, $previous->getPrevious());
        }
    }

    public function testTheMissingThrowShrinksLikeAnyOtherCounterexample(): void
    {
        // Failing inputs are the ones that do not throw (value >= 100), so the
        // descent lands on the smallest of them — the same shape the seeded
        // falsification test pins for an ordinary assertion.
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->runs(100)
                ->seed(42)
                ->throws(\DomainException::class)
                ->check(static function (int $value): void {
                    if ($value < 100) {
                        throw new \DomainException('small enough');
                    }
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            self::assertStringContainsString('seed=42', $failure->getMessage());
            self::assertStringContainsString('Shrunk:   value=100', $failure->getMessage());
        }
    }

    public function testASkipUnderThrowsIsStillASkipNotAPass(): void
    {
        // A skip is the environment's verdict about the run; it cannot earn
        // the pass that throwing the expected class would.
        $this->expectException(SkippedWithMessageException::class);
        $this->expectExceptionMessage('no redis here');

        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(5)
            ->throws(\DomainException::class)
            ->check(static function (int $value): void {
                self::markTestSkipped('no redis here');
            });
    }

    public function testThrowsRejectsAClassThatIsNotAThrowable(): void
    {
        // A typoed class name would otherwise falsify every run without a
        // word of explanation: instanceof against a nonexistent class is
        // false, never an error.
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->throws(\stdClass::class);

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Invalid expected exception class "stdClass": not a Throwable', $exception->getMessage());
        }
    }

    public function testExhaustedDiscardBudgetSurfacesTheGaveUpFailure(): void
    {
        $devnull = fopen('php://memory', 'r+');
        \assert(\is_resource($devnull));

        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(5)
                ->maxDiscards(3)
                ->seed(1)
                ->output($devnull, $devnull)
                ->check(static function (int $value): void {
                    Assume::that(condition: false);
                });

            self::fail('The property should have given up');
        } catch (AssertionFailedError $failure) {
            self::assertInstanceOf(GaveUpException::class, $failure->getPrevious());
        }
    }

    public function testFailingExampleShortCircuitsUnshrunk(): void
    {
        $bodies = 0;

        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(50)
                ->seed(1)
                ->examples([[999]])
                ->check(static function (int $value) use (&$bodies): void {
                    ++$bodies;

                    self::assertLessThanOrEqual(10, $value);
                });

            self::fail('The pinned example should have failed');
        } catch (AssertionFailedError $failure) {
            self::assertInstanceOf(ExampleViolationException::class, $failure->getPrevious());
            self::assertSame(1, $bodies);
        }
    }

    public function testUnmetCoverageFailsThePassingProperty(): void
    {
        try {
            $this->forAll(['value' => Gen::intBetween(0, 1_000)])
                ->runs(20)
                ->seed(3)
                ->check(static function (int $value): void {
                    Classify::cover($value < 0, 'negative', 99.0);

                    self::assertGreaterThanOrEqual(0, $value);
                });

            self::fail('The coverage requirement should have failed');
        } catch (AssertionFailedError $failure) {
            self::assertInstanceOf(CoverageViolationException::class, $failure->getPrevious());
        }
    }

    public function testMaxShrinksZeroReportsTheOriginalCounterexample(): void
    {
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->runs(100)
                ->seed(42)
                ->maxShrinks(0)
                ->check(static function (int $value): void {
                    self::assertLessThan(100, $value);
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            $previous = $failure->getPrevious();
            self::assertInstanceOf(PropertyViolationException::class, $previous);

            $example = $previous->getCounterExample();
            self::assertSame($example->originalArguments, $example->shrunkArguments);
            self::assertSame(0, $example->shrinkSteps);
        }
    }

    public function testTheSameSeedReproducesTheSameCounterexample(): void
    {
        self::assertSame(
            $this->falsifiedOriginal(),
            $this->falsifiedOriginal(),
        );
    }

    public function testTimeoutAndBudgetSettersAreAcceptedByTheEngine(): void
    {
        // Generous limits: this pins the wiring (values reach PropertyConfig
        // without exploding), not the timing behaviour the engine already
        // characterises.
        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(10)
            ->seed(5)
            ->timeoutMs(60_000)
            ->budgetMs(60_000)
            ->check(static function (int $value): void {
                self::assertGreaterThanOrEqual(0, $value);
            });
    }

    public function testAFakeClockMakesTheRunDeadlineDeterministic(): void
    {
        // Six milliseconds per reading against a five-millisecond deadline: the
        // first run overruns, and it does so without the suite waiting for real
        // time. This is what the clock seam exists for.
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(10)
                ->seed(5)
                ->timeoutMs(5)
                ->clock(new FakeClock(6_000_000))
                ->check(static function (int $value): void {
                    self::assertGreaterThanOrEqual(0, $value);
                });

            self::fail('expected the run deadline to be exceeded');
        } catch (AssertionFailedError $e) {
            self::assertInstanceOf(DeadlineExceededException::class, $e->getPrevious());
        }
    }

    public function testAFakeClockMakesThePhaseBudgetDeterministic(): void
    {
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(100)
                ->seed(5)
                ->budgetMs(5)
                ->clock(new FakeClock(6_000_000))
                ->check(static function (int $value): void {
                    self::assertGreaterThanOrEqual(0, $value);
                });

            self::fail('expected the phase budget to be exceeded');
        } catch (AssertionFailedError $e) {
            self::assertInstanceOf(TimeBudgetExceededException::class, $e->getPrevious());
        }
    }

    public function testShrinkOffReportsTheCounterexampleAsGenerated(): void
    {
        // Same behaviour as maxShrinks(0), reached through the mode the engine
        // resolves internally — the two are one behaviour with one
        // implementation, and this pins that the setter reaches it.
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->runs(100)
                ->seed(42)
                ->shrink(ShrinkMode::Off)
                ->check(static function (int $value): void {
                    self::assertLessThan(100, $value);
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            $previous = $failure->getPrevious();
            self::assertInstanceOf(PropertyViolationException::class, $previous);

            $example = $previous->getCounterExample();
            self::assertSame($example->originalArguments, $example->shrunkArguments);
            self::assertSame(0, $example->shrinkSteps);
        }
    }

    public function testPhasesWithoutRandomNeverReachesTheGenerators(): void
    {
        // Examples and corpus only: the property below would be falsified by
        // the very first random draw (the generator never yields -1), and
        // passes because that phase is not in the list; only the example runs.
        // An empty corpus of its own keeps a stray PROPERTY_DB from replaying.
        $restore = Env::set('PROPERTY_DB', sys_get_temp_dir() . '/prop-db-' . bin2hex(random_bytes(6)));
        $calls = 0;

        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->runs(100)
                ->examples([[-1]])
                ->phases([Phase::Examples, Phase::Corpus])
                ->check(static function (int $value) use (&$calls): void {
                    ++$calls;
                    self::assertSame(-1, $value);
                });
        } finally {
            $restore();
        }

        self::assertSame(1, $calls);
    }

    public function testDerandomizeMakesAnUnseededPropertyRepeatItself(): void
    {
        // The seed is what the knob decides, and the event reports the one the
        // engine ran with — a generated value would also match for a generator
        // that ignored its seed.
        $seed = static function (self $case): int {
            $listener = new RecordingListener();

            $case->forAll(['value' => Gen::intBetween(0, 1_000_000)])
                ->id('check::derandomize')
                ->runs(1)
                ->derandomize()
                ->listeners($listener)
                ->check(static function (int $value): void {
                    self::assertGreaterThanOrEqual(0, $value);
                });

            foreach ($listener->events as $event) {
                if ($event instanceof PropertyStarted) {
                    return $event->seed;
                }
            }

            self::fail('No PropertyStarted event was recorded');
        };

        self::assertSame($seed($this), $seed($this));
    }

    public function testPathReplaysTheRecordedDescent(): void
    {
        $path = '';
        $trialsWithoutPath = 0;

        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->runs(100)
                ->seed(4242)
                ->check(static function (int $value): void {
                    self::assertLessThan(100, $value);
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            $previous = $failure->getPrevious();
            self::assertInstanceOf(PropertyViolationException::class, $previous);
            $path = $previous->getCounterExample()->path;
            $trialsWithoutPath = $previous->getCounterExample()->shrinkTrials;
        }

        self::assertNotSame('', $path);

        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->runs(100)
                ->seed(4242)
                ->path($path)
                ->check(static function (int $value): void {
                    self::assertLessThan(100, $value);
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            $previous = $failure->getPrevious();
            self::assertInstanceOf(PropertyViolationException::class, $previous);

            // The replay walks the recorded steps instead of searching for
            // them: same counterexample, same path, and strictly fewer trials —
            // one body execution per accepted step rather than one per
            // candidate tried. The trial count is what fails if path() is
            // ignored, since a deterministic search reproduces the path anyway.
            self::assertSame($path, $previous->getCounterExample()->path);
            self::assertLessThan($trialsWithoutPath, $previous->getCounterExample()->shrinkTrials);
        }
    }

    public function testShrinkBudgetSetterIsAcceptedByTheEngine(): void
    {
        // Generous budget: this pins the wiring, not the timing — the budget
        // is the one knob that costs determinism, and the engine already
        // characterises what it does.
        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(10)
            ->seed(5)
            ->shrinkBudgetMs(60_000)
            ->check(static function (int $value): void {
                self::assertGreaterThanOrEqual(0, $value);
            });
    }

    public function testDistributionReportIsPrintedForClassifiedPasses(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));

        $this->forAll(['value' => Gen::intBetween(-100, 100)])
            ->runs(50)
            ->seed(11)
            ->output($stdout, $stderr)
            ->check(static function (int $value): void {
                Classify::when($value >= 0, 'non-negative');
                Classify::when($value < 0, 'negative');

                self::assertGreaterThanOrEqual(-100, $value);
            });

        rewind($stdout);
        $report = (string) stream_get_contents($stdout);

        self::assertStringContainsString('distribution:', $report);
        self::assertStringContainsString('non-negative', $report);
    }

    public function testExcessiveDiscardsPrintTheWarning(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));

        // Seed 5 draws its first 0 on attempt 17: sixteen discards for one
        // check is comfortably past the 90% warning threshold, and the
        // property still passes.
        $this->forAll(['value' => Gen::intBetween(0, 100)])
            ->runs(1)
            ->seed(5)
            ->maxDiscards(1_000)
            ->output($stdout, $stderr)
            ->check(static function (int $value): void {
                Assume::that($value === 0);

                self::assertSame(0, $value);
            });

        rewind($stderr);
        $warning = (string) stream_get_contents($stderr);

        self::assertStringContainsString('discarded', $warning);
        self::assertStringContainsString('consider narrowing the generators', $warning);
    }

    public function testAutoDerivesEveryGeneratorFromTheClosureSignature(): void
    {
        // No forAll() map at all: the docblock annotations and the native bool
        // are the whole specification.
        $before = $this->numberOfAssertionsPerformed();

        $this->forAll()
            ->auto()
            ->runs(30)
            ->seed(1)
            ->check(
                /**
                 * @param int<1, 300> $base
                 * @param int<1, 86400> $cap
                 */
                static function (int $base, int $cap, bool $flag): void {
                    self::assertGreaterThanOrEqual(1, $base);
                    self::assertLessThanOrEqual(300, $base);
                    self::assertGreaterThanOrEqual(1, $cap);
                    self::assertLessThanOrEqual(86_400, $cap);
                    self::assertIsBool($flag);
                },
            );

        self::assertGreaterThan($before, $this->numberOfAssertionsPerformed());
    }

    public function testAutoTreatsTheForAllMapAsPartialOverrides(): void
    {
        // The map covers the type-inexpressible float range; the annotated int
        // is derived from the closure's signature.
        $this->forAll(['multiplier' => Gen::floatBetween(1.0, 4.0)])
            ->auto()
            ->runs(30)
            ->seed(1)
            ->check(
                /** @param int<1, 40> $attempt */
                static function (float $multiplier, int $attempt): void {
                    self::assertGreaterThanOrEqual(1.0, $multiplier);
                    self::assertLessThanOrEqual(4.0, $multiplier);
                    self::assertGreaterThanOrEqual(1, $attempt);
                    self::assertLessThanOrEqual(40, $attempt);
                },
            );
    }

    public function testAutoWithAFullMapDerivesNothing(): void
    {
        $this->forAll(['x' => Gen::constant(7)])
            ->auto()
            ->runs(5)
            ->seed(1)
            ->check(static function (int $x): void {
                self::assertSame(7, $x);
            });
    }

    public function testAutoRejectsATypeItCannotReadNamingFunctionAndParameter(): void
    {
        try {
            $this->forAll()
                ->auto()
                ->check(static function (array $anything): void {});

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('parameter $anything is typed array', $exception->getMessage());
            self::assertStringContainsString('pass an override', $exception->getMessage());
        }
    }

    public function testAutoRejectsAMapKeyThatIsNotAParameter(): void
    {
        // Merge semantics would silently replace a typoed map entry with a
        // signature-derived generator; an unknown key must be an error instead.
        try {
            $this->forAll(['y' => Gen::constant(7)])
                ->auto()
                ->check(static function (int $x): void {});

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('forAll() covers "y"', $exception->getMessage());
            self::assertStringContainsString('not a parameter', $exception->getMessage());
        }
    }

    public function testAMapKeyThatIsNotAParameterIsRejectedWithoutAutoToo(): void
    {
        // Without auto the engine would simply never read the entry — the
        // typo runs green in whatever domain "value" happens to have.
        try {
            $this->forAll(['vlaue' => Gen::constant(7), 'value' => Gen::constant(7)])
                ->check(static function (int $value): void {});

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'Property "testAMapKeyThatIsNotAParameterIsRejectedWithoutAutoToo": forAll() covers "vlaue", which is not a parameter of the property',
                $exception->getMessage(),
            );
        }
    }

    public function testAListInsteadOfAMapIsRejectedByItsIntegerKey(): void
    {
        try {
            $this->forAll([Gen::constant(7)])
                ->check(static function (int $value): void {});

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('forAll() covers "0", which is not a parameter', $exception->getMessage());
        }
    }

    /**
     * @param array<array-key, mixed> $generators
     */
    #[DataProvider('nonArbitraryValueProvider')]
    public function testAValueThatIsNotAnArbitraryIsRejectedNamingTheKeyAndTheType(array $generators, string $expected): void
    {
        // Before this check the engine failed on `generate()` of a non-object,
        // naming neither the key nor the property.
        try {
            $this->forAll($generators)
                ->check(static function (int $value): void {});

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'Property "testAValueThatIsNotAnArbitraryIsRejectedNamingTheKeyAndTheType": ' . $expected,
                $exception->getMessage(),
            );
        }
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function nonArbitraryValueProvider(): iterable
    {
        yield 'an int' => [['value' => 5], 'forAll() expects array<string, ArbitraryInterface>, got int for key "value"'];
        yield 'a closure' => [['value' => static fn(): int => 5], 'forAll() expects array<string, ArbitraryInterface>, got Closure for key "value"'];
        yield 'null' => [['value' => null], 'forAll() expects array<string, ArbitraryInterface>, got null for key "value"'];
        // The value is checked before the key: a wrong value under a wrong
        // key is reported as the value, the way Testo reports it.
        yield 'a string under a typoed key' => [['vlaue' => 'Gen::int()'], 'forAll() expects array<string, ArbitraryInterface>, got string for key "vlaue"'];
    }

    public function testAValueIsRejectedEvenUnderAuto(): void
    {
        try {
            $this->forAll(['value' => 5])
                ->auto()
                ->check(static function (int $value): void {});

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('got int for key "value"', $exception->getMessage());
        }
    }

    public function testAFalsifiedPropertyStillCountsItsOneAssertion(): void
    {
        $before = $this->numberOfAssertionsPerformed();

        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->runs(100)
                ->seed(42)
                ->check(static function (int $value): void {
                    // No PHPUnit assertion in the body: without the check's
                    // own assertion this test would be Failed and Risky.
                    if ($value >= 100) {
                        throw new \RuntimeException('too big');
                    }
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            self::assertInstanceOf(PropertyViolationException::class, $failure->getPrevious());
            // Mid-test the counter reflects only addToAssertionCount(): the
            // one the check registered, on the failing path as on the passing.
            self::assertSame($before + 1, $this->numberOfAssertionsPerformed());
        }
    }

    public function testAPropertyThatGaveUpStillCountsItsOneAssertion(): void
    {
        $devnull = fopen('php://memory', 'r+');
        \assert(\is_resource($devnull));
        $before = $this->numberOfAssertionsPerformed();

        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(5)
                ->maxDiscards(3)
                ->seed(1)
                ->output($devnull, $devnull)
                ->check(static function (int $value): void {
                    Assume::that(condition: false);
                });

            self::fail('The property should have given up');
        } catch (AssertionFailedError $failure) {
            self::assertInstanceOf(GaveUpException::class, $failure->getPrevious());
            self::assertSame($before + 1, $this->numberOfAssertionsPerformed());
        }
    }

    public function testAPropertyWhoseEveryRunIsSkippedCountsNoAssertion(): void
    {
        // A skipped test is the environment's verdict, not a check that ran;
        // it gets no assertion, so the skip is reported as a skip.
        $before = $this->numberOfAssertionsPerformed();

        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])
                ->runs(3)
                ->seed(1)
                ->check(static function (int $value): void {
                    self::markTestSkipped('no redis here');
                });

            self::fail('The property should have been skipped');
        } catch (SkippedWithMessageException) {
            self::assertSame($before, $this->numberOfAssertionsPerformed());
        }
    }

    /**
     * @param \Closure(PropertyCheck): PropertyCheck $configure
     */
    #[DataProvider('rejectedSetterValueProvider')]
    public function testASetterRejectsAValueBelowItsMinimumNamingTheProperty(\Closure $configure, string $expected): void
    {
        // The engine rejects the same values, but a dozen properties in one
        // class need to know which chain was wrong — and at the setter, not
        // at check().
        $check = $this->forAll(['value' => Gen::intBetween(0, 10)]);

        try {
            $configure($check);

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'Property "testASetterRejectsAValueBelowItsMinimumNamingTheProperty": ' . $expected,
                $exception->getMessage(),
            );
        }
    }

    /**
     * @return iterable<string, array{\Closure(PropertyCheck): PropertyCheck, string}>
     */
    public static function rejectedSetterValueProvider(): iterable
    {
        yield 'runs(0)' => [static fn(PropertyCheck $check): PropertyCheck => $check->runs(0), 'runs must be greater than or equal to 1'];
        yield 'runs(-1)' => [static fn(PropertyCheck $check): PropertyCheck => $check->runs(-1), 'runs must be greater than or equal to 1'];
        yield 'maxShrinks(-1)' => [static fn(PropertyCheck $check): PropertyCheck => $check->maxShrinks(-1), 'maxShrinks must be greater than or equal to 0'];
        yield 'maxDiscards(-1)' => [static fn(PropertyCheck $check): PropertyCheck => $check->maxDiscards(-1), 'maxDiscards must be greater than or equal to 0'];
        yield 'timeoutMs(0)' => [static fn(PropertyCheck $check): PropertyCheck => $check->timeoutMs(0), 'timeoutMs must be greater than or equal to 1'];
        yield 'budgetMs(0)' => [static fn(PropertyCheck $check): PropertyCheck => $check->budgetMs(0), 'budgetMs must be greater than or equal to 1'];
        yield 'shrinkBudgetMs(0)' => [static fn(PropertyCheck $check): PropertyCheck => $check->shrinkBudgetMs(0), 'shrinkBudgetMs must be greater than or equal to 1'];
        yield 'exhaustiveBudget(0)' => [static fn(PropertyCheck $check): PropertyCheck => $check->exhaustiveBudget(0), 'exhaustiveBudget must be greater than or equal to 1'];
        yield 'flakyReplays(-1)' => [static fn(PropertyCheck $check): PropertyCheck => $check->flakyReplays(-1), 'flakyReplays must be greater than or equal to 0'];
        yield 'searchRuns(-1)' => [static fn(PropertyCheck $check): PropertyCheck => $check->searchRuns(-1), 'searchRuns must be greater than or equal to 0'];
    }

    public function testEverySetterAcceptsItsMinimum(): void
    {
        $listener = new RecordingListener();

        // runs(1) is one run; maxShrinks(0) is "no shrinking"; the rest are
        // one millisecond — every boundary is a legal value, not an error.
        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(1)
            ->maxShrinks(0)
            ->maxDiscards(0)
            ->timeoutMs(1)
            ->budgetMs(1)
            ->seed(1)
            ->listeners($listener)
            ->check(static function (int $value): void {
                self::assertGreaterThanOrEqual(0, $value);
            });

        self::assertSame(1, $listener->count(RunStarted::class));

        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(1)
            ->shrinkBudgetMs(1)
            ->seed(1)
            ->check(static function (int $value): void {
                self::assertGreaterThanOrEqual(0, $value);
            });

        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(1)
            ->exhaustiveBudget(1)
            ->flakyReplays(0)
            ->searchRuns(0)
            ->seed(1)
            ->check(static function (int $value): void {
                self::assertGreaterThanOrEqual(0, $value);
            });
    }

    public function testExhaustiveWalksTheWholeDomainAndSaysSo(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));
        $seen = [];

        $this->forAll(['flag' => Gen::bool(), 'n' => Gen::intBetween(0, 2)])
            ->runs(2)
            ->seed(1)
            ->exhaustive()
            ->output($stdout, $stderr)
            ->check(static function (bool $flag, int $n) use (&$seen): void {
                $seen[] = [$flag, $n];
            });

        self::assertSame([[false, 0], [false, 1], [false, 2], [true, 0], [true, 1], [true, 2]], $seen);
        rewind($stdout);
        self::assertSame("\n" . 'Property "testExhaustiveWalksTheWholeDomainAndSaysSo" enumerated its whole domain of 6 input(s)' . "\n", (string) stream_get_contents($stdout));
        rewind($stderr);
        self::assertSame('', (string) stream_get_contents($stderr));
    }

    /**
     * A corpus that cannot be reached used to be swallowed whole. It is a
     * warning on stderr now, without PROPERTY_VERBOSE, and the verdict is
     * untouched. A filesystem corpus is only written when a property falsifies
     * (a missing document reads as an empty corpus), so that is where an
     * unusable directory (here: one whose parent is a file) shows; an unreachable Redis already fails the read.
     */
    #[DataProvider('unreachableCorpusProvider')]
    public function testWarnsOnceWhenTheCorpusIsUnavailable(string $kind, string $operation, bool $falsify): void
    {
        $file = tempnam(sys_get_temp_dir(), 'prop-db-file-');
        \assert(\is_string($file));
        $restore = Env::set('PROPERTY_DB', match ($kind) {
            'uncreatable directory' => $file . '/corpus',
            'regular file' => $file,
            default => 'redis://127.0.0.1:1',
        });
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));
        $failed = false;

        try {
            $this->forAll(['n' => Gen::intBetween(0, 9)])
                ->id('corpus-warning')
                ->runs(3)
                ->output($stdout, $stderr)
                ->check(static function (int $n) use ($falsify): void {
                    self::assertFalse($falsify);
                });
        } catch (AssertionFailedError $failure) {
            $failed = true;
            self::assertInstanceOf(PropertyViolationException::class, $failure->getPrevious());
        } finally {
            $restore();
            @unlink($file);
        }

        self::assertSame($falsify, $failed);
        rewind($stderr);
        $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($stderr))));
        self::assertCount(1, $lines);
        self::assertMatchesRegularExpression(sprintf('/^Property "corpus-warning" corpus unavailable \\(%s\\): /', $operation), $lines[0]);
        rewind($stdout);
        self::assertSame('', (string) stream_get_contents($stdout));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function unreachableCorpusProvider(): iterable
    {
        yield 'uncreatable directory' => ['uncreatable directory', '(recall|remember)', true];
        yield 'regular file' => ['regular file', '(recall|remember)', true];
        yield 'refused redis' => ['refused redis', 'recall', false];
    }

    public function testWarnsWhenARecordedSeedReplaysInconclusively(): void
    {
        $dir = sys_get_temp_dir() . '/prop-db-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $id = 'inconclusive-replay';
        file_put_contents($dir . '/' . sha1($id) . '.json', json_encode([
            'format' => FilesystemCorpus::FORMAT_VERSION,
            'property' => $id,
            'entries' => [['kind' => 'seed', 'seed' => 999, 'epoch' => FilesystemCorpus::SEQUENCE_EPOCH]],
        ], JSON_THROW_ON_ERROR));
        $restore = Env::set('PROPERTY_DB', $dir);
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));
        $replays = 0;

        try {
            // The replay of seed 999 discards every input and gives up; the
            // random phase that follows checks normally and passes.
            $this->forAll(['n' => Gen::intBetween(0, 9)])
                ->id($id)
                ->runs(3)
                ->maxDiscards(2)
                ->output($stdout, $stderr)
                ->check(static function (int $n) use (&$replays): void {
                    if (++$replays <= 3) {
                        Assume::that(condition: false);
                    }

                    self::assertGreaterThanOrEqual(0, $n);
                });
        } finally {
            $restore();
            array_map(static fn(string $f): bool => unlink($dir . '/' . $f), array_diff(scandir($dir) ?: [], ['.', '..']));
            rmdir($dir);
        }

        rewind($stderr);
        self::assertStringContainsString(
            "\n" . 'Property "inconclusive-replay" replay inconclusive for corpus seed 999 (GaveUp); the entry is kept' . "\n",
            (string) stream_get_contents($stderr),
        );
    }

    public function testExhaustiveThatDeclinesWarnsWhy(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));

        $this->forAll(['flag' => Gen::bool(), 'n' => Gen::intBetween(0, 2)])
            ->runs(2)
            ->seed(1)
            ->exhaustive()
            ->exhaustiveBudget(5)
            ->output($stdout, $stderr)
            ->check(static function (bool $flag, int $n): void {});

        rewind($stderr);
        self::assertSame("\n" . 'Property "testExhaustiveThatDeclinesWarnsWhy" could not enumerate its domain and sampled instead: the domain has 6 inputs, above the exhaustive budget of 5' . "\n", (string) stream_get_contents($stderr));
    }

    public function testTabulatedCategoriesArePrintedWithTheirIntersections(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));

        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(4)
            ->seed(3)
            ->output($stdout, $stderr)
            ->check(static function (int $value): void {
                Classify::tabulate('features', ['a', 'b']);
            });

        rewind($stdout);
        self::assertSame("\n" . 'Property "testTabulatedCategoriesArePrintedWithTheirIntersections" table features: a 100% (4/4), b 100% (4/4); together: a & b 100% (4/4)' . "\n", (string) stream_get_contents($stdout));
    }

    public function testTableSharesAreRoundedToTheNearestPercent(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));
        $invocation = 0;

        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(3)
            ->seed(3)
            ->output($stdout, $stderr)
            ->check(static function (int $value) use (&$invocation): void {
                ++$invocation;

                Classify::tabulate('features', $invocation === 1 ? ['one', 'rest'] : ['rest']);
            });

        rewind($stdout);
        // 1/3 is 33.3 (ceil would say 34) and 2/3 is 66.7 (floor would say 66).
        self::assertSame(
            "\n" . 'Property "testTableSharesAreRoundedToTheNearestPercent" table features: rest 100% (3/3), one 33% (1/3); together: one & rest 33% (1/3)' . "\n",
            (string) stream_get_contents($stdout),
        );
    }

    public function testAPairSeenInTwoOfThreeRunsIsRoundedUp(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));
        $invocation = 0;

        $this->forAll(['value' => Gen::intBetween(0, 10)])
            ->runs(3)
            ->seed(3)
            ->output($stdout, $stderr)
            ->check(static function (int $value) use (&$invocation): void {
                ++$invocation;

                Classify::tabulate('features', $invocation === 1 ? ['solo'] : ['left', 'right']);
            });

        rewind($stdout);
        self::assertSame(
            "\n" . 'Property "testAPairSeenInTwoOfThreeRunsIsRoundedUp" table features: left 67% (2/3), right 67% (2/3), solo 33% (1/3); together: left & right 67% (2/3)' . "\n",
            (string) stream_get_contents($stdout),
        );
    }

    public function testATargetingBodyRunsNoSearchByDefault(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));
        $calls = 0;

        $this->forAll(['a' => Gen::intBetween(0, 1000)])
            ->runs(5)
            ->seed(3)
            ->output($stdout, $stderr)
            ->check(static function (int $a) use (&$calls): void {
                ++$calls;
                Target::maximize('a', $a);
            });

        rewind($stdout);
        self::assertSame(5, $calls);
        self::assertStringNotContainsString('search:', (string) stream_get_contents($stdout));
    }

    public function testTheSearchReportIsPrintedForATargetingBody(): void
    {
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        \assert(\is_resource($stdout) && \is_resource($stderr));

        $this->forAll(['a' => Gen::intBetween(0, 1000), 'b' => Gen::intBetween(0, 1000)])
            ->runs(10)
            ->seed(3)
            ->searchRuns(20)
            ->output($stdout, $stderr)
            ->check(static function (int $a, int $b): void {
                Target::maximize('sum', $a + $b);
            });

        rewind($stdout);
        self::assertSame(1, preg_match(
            '/^\nProperty "\w+" search: 20 evaluation\(s\); sum max \d+ \(\d+ improvement\(s\)\)\n$/',
            (string) stream_get_contents($stdout),
        ));
    }

    public function testAFlakyCounterexampleIsNamedInTheFailure(): void
    {
        $failed = false;

        try {
            $this->forAll(['value' => Gen::intBetween(50, 100)])
                ->runs(5)
                ->seed(2)
                ->check(static function (int $value) use (&$failed): void {
                    if (!$failed) {
                        $failed = true;

                        self::fail('once');
                    }
                });

            self::fail('Expected the property to be falsified');
        } catch (AssertionFailedError $failure) {
            self::assertStringContainsString('Flaky:    the minimised input passed on replay 1;', $failure->getMessage());
        }
    }

    public function testASetterErrorLeavesTheEngineMessageOutOfIt(): void
    {
        // One error, the adapter's, with the property's name — not the engine's
        // nameless one wrapped around it.
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10)])->runs(0);

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertNull($exception->getPrevious());
            self::assertStringNotContainsString('Runs must be', $exception->getMessage());
        }
    }

    public function testAPathWithoutASeedIsRejectedAtCheckNamingTheProperty(): void
    {
        // path() and seed() may come in either order, so the check lives in
        // check() — before the engine's own, nameless refusal.
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->path('value:1')
                ->check(static function (int $value): void {});

            self::fail('Expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(
                'Property "testAPathWithoutASeedIsRejectedAtCheckNamingTheProperty": replaying a shrink path requires an explicit seed — seed() or PROPERTY_SEED',
                $exception->getMessage(),
            );
        }
    }

    public function testAPathBeforeItsSeedIsAccepted(): void
    {
        // The order of the two setters must not matter — which is why the
        // seed requirement is not checked inside path().
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->runs(100)
                ->path($this->pathOfAFailure())
                ->seed(4242)
                ->check(static function (int $value): void {
                    self::assertLessThan(100, $value);
                });

            self::fail('The property should have been falsified');
        } catch (AssertionFailedError $failure) {
            self::assertInstanceOf(PropertyViolationException::class, $failure->getPrevious());
        }
    }

    private function pathOfAFailure(): string
    {
        try {
            $this->forAll(['value' => Gen::intBetween(0, 10_000)])
                ->id(self::class . '::pathOfAFailure')
                ->runs(100)
                ->seed(4242)
                ->check(static function (int $value): void {
                    self::assertLessThan(100, $value);
                });
        } catch (AssertionFailedError $failure) {
            $previous = $failure->getPrevious();
            \assert($previous instanceof PropertyViolationException);

            return $previous->getCounterExample()->path;
        }

        self::fail('The property should have been falsified');
    }

    public function testWithoutAutoTheForAllMapIsUsedVerbatim(): void
    {
        // auto stays opt-in: no derivation happens unless auto() was called,
        // so a parameter the map does not cover is refused, not derived.
        try {
            $this->forAll(['x' => Gen::constant(7)])
                ->runs(1)
                ->seed(1)
                ->check(static function (int $x, int $missing): void {});

            self::fail('Expected a failure about the missing generator');
        } catch (\InvalidArgumentException $failure) {
            self::assertStringEndsWith(
                'parameter $missing has no generator; pass an override or #[Generate]',
                $failure->getMessage(),
            );
        }
    }

    public function testWithoutAutoAGenerateAttributeCoversItsParameter(): void
    {
        $seen = [];

        $this->forAll(['x' => Gen::constant(7)])
            ->runs(20)
            ->seed(1)
            ->check(static function (int $x, #[Generate(new IntArbitrary(3, 3))] int $y) use (&$seen): void {
                $seen[] = [$x, $y];
            });

        self::assertNotSame([], $seen);
        self::assertSame([[7, 3]], array_values(array_unique($seen, SORT_REGULAR)));
    }

    public function testAutoReadsAGenerateAttributeBeforeTheType(): void
    {
        $seen = [];

        $this->forAll()
            ->auto()
            ->runs(20)
            ->seed(1)
            ->check(static function (#[Generate(new IntArbitrary(5, 5))] int $n) use (&$seen): void {
                $seen[] = $n;
            });

        self::assertSame([5], array_values(array_unique($seen)));
    }

    private function falsifiedOriginal(): mixed
    {
        try {
            $this->forAll(['value' => Gen::intBetween(0, 100_000)])
                // Pinned: forAll() is one level down from the test method here.
                ->id(self::class . '::falsifiedOriginal')
                ->runs(100)
                ->seed(2026)
                ->check(static function (int $value): void {
                    self::assertLessThan(1_000, $value);
                });
        } catch (AssertionFailedError $failure) {
            $previous = $failure->getPrevious();
            \assert($previous instanceof PropertyViolationException);

            return $previous->getCounterExample()->originalArguments;
        }

        self::fail('The property should have been falsified');
    }
}
