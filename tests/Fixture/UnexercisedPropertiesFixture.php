<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\PhpUnit\Tests\Fixture;

use PHPUnit\Framework\TestCase;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\PhpUnit\PropertyTesting;

/**
 * Run in a child PHPUnit process by NotExercisedSummaryTest with
 * PROPERTY_PHASES=examples,corpus; the file name keeps it out of the suite.
 */
final class UnexercisedPropertiesFixture extends TestCase
{
    use PropertyTesting;

    public function testFirst(): void
    {
        $this->forAll(['n' => Gen::intBetween(0, 9)])->check(static function (int $n): void {
            self::assertGreaterThanOrEqual(0, $n);
        });
    }

    public function testSecond(): void
    {
        $this->forAll(['n' => Gen::intBetween(0, 9)])->check(static function (int $n): void {
            self::assertGreaterThanOrEqual(0, $n);
        });
    }

    public function testWithAnExample(): void
    {
        $this->forAll(['n' => Gen::intBetween(0, 9)])->examples([[1]])->check(static function (int $n): void {
            self::assertSame(1, $n);
        });
    }
}
