# Migrating from Eris

For a suite written with [Eris](https://github.com/giorgiosironi/eris). Checked
against Eris 1.4.0.

Both packages can be installed at the same time, so a suite can move one test
class at a time. One class cannot use both traits: each declares `forAll()`.

## A complete example

With Eris:

```php
<?php

declare(strict_types=1);

use Eris\Attributes\ErisRepeat;
use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

function hoursUntil(int $from, int $to): int
{
    return ($to - $from + 24) % 24;
}

final class HoursTest extends TestCase
{
    use TestTrait;

    #[ErisRepeat(repeat: 200)]
    public function testThereAndBackIsOneDay(): void
    {
        $this->forAll(
            Generators::choose(0, 23),
            Generators::choose(0, 23),
        )
            ->when(static fn(int $from, int $to): bool => $from !== $to)
            ->then(static function (int $from, int $to): void {
                self::assertSame(24, hoursUntil($from, $to) + hoursUntil($to, $from));
            });
    }
}
```

With this package:

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Rasuvaeff\PropertyTesting\Assume;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\PhpUnit\PropertyTesting;

function hoursUntil(int $from, int $to): int
{
    return ($to - $from + 24) % 24;
}

final class HoursTest extends TestCase
{
    use PropertyTesting;

    public function testThereAndBackIsOneDay(): void
    {
        $this->forAll([
            'from' => Gen::intBetween(0, 23),
            'to' => Gen::intBetween(0, 23),
        ])
            ->runs(200)
            ->check(static function (int $from, int $to): void {
                Assume::that($from !== $to);

                self::assertSame(24, hoursUntil($from, $to) + hoursUntil($to, $from));
            });
    }
}
```

Three things changed:

- **Generators are named, not positional.** The keys of the map are the names
  of the closure's parameters; a name that matches none is an error.
- **`when()` became `Assume::that()`** inside the closure, before the
  assertions.
- **`#[ErisRepeat]` became `runs()`.**

## Generators

| Eris | Here | Difference |
|---|---|---|
| `int()` | `Gen::int()` | Eris stays between -200 and 200 by default. `Gen::int()` covers the whole `int` range; use `Gen::intBetween(-200, 200)` for the old domain |
| `nat()` | `Gen::intBetween(0, 200)` | Pick your own upper bound |
| `pos()` | `Gen::intPositive()` | Up to `PHP_INT_MAX`, not 201 |
| `neg()` | `Gen::intBetween(-201, -1)` | |
| `byte()` | `Gen::intBetween(0, 255)` | |
| `choose($a, $b)` | `Gen::intBetween($min, $max)` | The bounds go in order. The ends are drawn more often than the rest; `edgeCases(EdgeCases::None)` turns that off |
| `float()` | `Gen::floatBetween(-200.0, 200.0)` | `Gen::float()` is the range from 0 to 1. The upper bound is never drawn |
| `bool()` | `Gen::bool()` | |
| `char()`, `charPrintableAscii()` | `Gen::char()` | Printable ASCII only; `Gen::bytes(1, 1)` adds control characters, and bytes above 127 |
| `string()` | `Gen::stringAscii()` | Up to 100 characters, not 200, and spaces are included. `Gen::string()` is Unicode |
| `regex($pattern)` | `Gen::regex($pattern)` | No extra package; the result shrinks. A construct it cannot generate, such as a lookahead, is refused by name |
| `names()` | `Gen::elements(['Ann', 'Bob'])` | There is no list of names; bring your own |
| `date($from, $to)` | `Gen::datetime($from, $to)` | Takes and returns `DateTimeImmutable` |
| `constant($x)` | `Gen::constant($x)` | A bare value in `forAll()` is an error here, not a constant |
| `elements($a, $b)`, `elements([$a, $b])` | `Gen::elements([$a, $b])` | Always one array |
| `oneOf($g1, $g2)` | `Gen::anyOf($g1, $g2)` | `Gen::oneOf()` exists and takes **values**, not generators |
| `frequency([8, $g1], [2, $g2])` | `Gen::frequency([[8, $g1], [2, $g2]])` | One array of pairs |
| `tuple($g1, $g2)` | `Gen::tuple($g1, $g2)` | |
| `associative(['a' => $g])` | `Gen::record(['a' => $g])` | |
| `seq($g)` | `Gen::arrayOf($g)` | Up to 100 elements, not 200 |
| `vector($n, $g)` | `Gen::arrayOf($g, $n, $n)` | |
| `set($g)` | `Gen::uniqueArrayOf($g)` | |
| `subset($values)` | `Gen::subset($values)` | |
| `map($fn, $g)` | `Gen::map($g, $fn)` | The generator goes first |
| `suchThat($fn, $g)`, `filter($fn, $g)` | `Gen::filter($g, $fn)` | The generator goes first. Eris skips the run after 100 refused values; here the test fails |
| `bind($g, $fn)` | `Gen::flatMap($g, $fn)` | Both values shrink |

## Settings

| Eris | Here | Difference |
|---|---|---|
| `#[ErisRepeat(repeat: 200)]`, `limitTo(200)` | `->runs(200)` | 100 by default in both |
| `#[ErisDuration('PT5S')]`, `limitTo(new DateInterval('PT5S'))` | `->budgetMs(5_000)` | Eris stops and passes when the time is over. Here the test fails, because it checked less than asked |
| `#[ErisRatio(ratio: 50)]`, `minimumEvaluationRatio()` | `->maxDiscards(100)` | See [discarded runs](#discarded-runs) |
| `#[ErisShrink(shrink: 5)]`, `shrinkingTimeLimit(5)` | `->shrinkBudgetMs(5_000)` | |
| `disableShrinking()` | `->maxShrinks(0)` | |
| `withMaxSize(50)` | Bounds of the generator | There is no global size |
| `hook(collectFrequencies())` | `Classify::label()` in the closure | `Classify::cover()` also fails the test when a case is too rare |
| `hook(log($file))` | `PROPERTY_VERBOSE=1` | Printed, not written to a file |
| `sample($g)`, `sampleShrink($g)` | `Gen::sample($g)`, `Gen::sampleShrinks($g)` | |
| `ERIS_SEED=…` | `PROPERTY_SEED=…` | The seeds are not interchangeable |
| `ERIS_ORIGINAL_INPUT=1` | Always printed | |

## Discarded runs

Eris counts a run that `when()` refused: 200 repeats with half of them refused
make 100 checks, and the test fails below a ratio of 50%. Here `runs(200)` means
200 checks. A refused run is drawn again, and the test fails after ten refused
runs per requested one, or after `maxDiscards()`.

When most runs are refused, build a valid input instead of filtering it:
`Gen::flatMap()` draws one value from another.

## Shrinking

| | Eris | Here |
|---|---|---|
| What shrinks | A failed PHPUnit assertion. Any other exception ends the test at once, unshrunk | Any failure, exceptions included |
| What counts as the same failure | Any failed assertion | The same exception class at the same place of the test |
| `choose()` | One step of 1 at a time | Halves the distance |
| A mapped, dependent or regex value | Mapped: yes. Dependent: the second value only. Regex: no | Yes |
| Time limit | None by default | None by default, `shrinkBudgetMs()` sets one |
| What the failure shows | The message of the assertion. The input is visible only if the assertion prints it | The original input, the shrunk one, and the seed |

A test that passed under Eris may fail here on its first run. The usual reason is
the domain: `Gen::int()` reaches `PHP_INT_MAX`, and the ends of a range are drawn
more often. Read the shrunk input. If it is a value your code never receives,
narrow the generator; otherwise it is a defect Eris did not reach.
