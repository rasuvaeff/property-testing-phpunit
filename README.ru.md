# rasuvaeff/property-testing-phpunit

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/property-testing-phpunit/v)](https://packagist.org/packages/rasuvaeff/property-testing-phpunit)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/property-testing-phpunit/downloads)](https://packagist.org/packages/rasuvaeff/property-testing-phpunit)
[![Build](https://github.com/rasuvaeff/property-testing-phpunit/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/property-testing-phpunit/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/property-testing-phpunit/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/property-testing-phpunit/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/property-testing-phpunit/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/property-testing-phpunit/php)](https://packagist.org/packages/rasuvaeff/property-testing-phpunit)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

[English version](README.md)

PHPUnit-адаптер
[property-testing движка](https://github.com/rasuvaeff/property-testing-core):
трейт `PropertyTesting` с fluent-API `forAll()->check()` поверх
framework-agnostic раннера. Сотни случайных входов на тест, поиск падающего и
shrink до минимального контрпримера, который реально можно прочитать — внутри
обычного PHPUnit `TestCase`.

> Используете AI-ассистента? [llms.txt](llms.txt) — компактный API-справочник, который можно показать модели.

## Часть семейства property-testing

| Пакет | Когда использовать |
|---|---|
| [`rasuvaeff/property-testing-core`](https://github.com/rasuvaeff/property-testing-core) | Вы управляете движком сами: собственный harness, CI-страж, CLI-проверка или адаптер другого фреймворка |
| [`rasuvaeff/property-testing-testo`](https://github.com/rasuvaeff/property-testing-testo) | Вы тестируете на [Testo](https://github.com/php-testo/testo) — drop-in замена замороженного `rasuvaeff/property-testing` с тем же атрибутом `#[Property]` |
| **`rasuvaeff/property-testing-phpunit`** (этот пакет) | Вы тестируете на PHPUnit — трейт `PropertyTesting` с fluent-API `forAll()->check()` |

## Требования

- PHP 8.3 – 8.6
- [`phpunit/phpunit`](https://packagist.org/packages/phpunit/phpunit) `^11.5.50 || ^12.5.8 || ^13.0`
- [`rasuvaeff/property-testing-core`](https://packagist.org/packages/rasuvaeff/property-testing-core) `^1.10`

PHPUnit 13 требует PHP 8.4.1 или новее. На PHP 8.3 Composer выбирает
совместимый релиз PHPUnit 11 или 12.

## Установка

```bash
composer require --dev rasuvaeff/property-testing-phpunit
```

Никакой конфигурации не нужно, даже `phpunit.xml`.

## Первое свойство

`excerpt()` обрезает текст до предела и отмечает обрыв многоточием `...`. Тест с
обычным предложением и пределом 20 проходит. Запишите не пример, а правило:
результат укладывается в предел при любом тексте и любом пределе. Сохраните это
как `tests/ExcerptTest.php`:

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\PhpUnit\PropertyTesting;

function excerpt(string $text, int $limit): string
{
    return strlen($text) <= $limit ? $text : substr($text, 0, $limit - 3) . '...';
}

final class ExcerptTest extends TestCase
{
    use PropertyTesting;

    public function testExcerptFitsTheLimit(): void
    {
        $this->forAll([
            'text' => Gen::stringAscii(),
            'limit' => Gen::intBetween(1, 80),
        ])->check(static function (string $text, int $limit): void {
            self::assertLessThanOrEqual($limit, strlen(excerpt($text, $limit)));
        });
    }
}
```

`forAll()` сопоставляет каждому параметру замыкания по имени генератор,
`check()` выполняет замыкание 100 раз со случайными аргументами. Запустите:

```bash
vendor/bin/phpunit tests/ExcerptTest.php
```

Тест падает:

```text
1) ExcerptTest::testExcerptFitsTheLimit
Property falsified after 14 successful run(s); seed=13
  Original: text="na19bd:=?jRkUXdFbo", limit=2
  Shrunk:   text="aa", limit=1 (7 shrink step(s), 20 trial(s))
  Changed:  text="na19bd:=?jRkUXdFbo" -> "aa", limit=2 -> 1
  Failure:  Failed asserting that 3 is equal to 1 or is less than 1.
  Path:     text:1/limit:0/text:1/text:1/text:1/text:3/text:3
```

| Строка | Что значит |
|---|---|
| `seed` | Из чего получены случайные аргументы. На каждом запуске новый, поэтому у вас он другой |
| `Original` | Вход, который упал первым |
| `Shrunk` | Самый маленький из найденных входов, который падает так же. Читать нужно его: при пределе 1 само `...` уже длиннее |
| `Failure` | Проверка, которая не прошла на уменьшенном входе |
| `Path` | Шаги уменьшения, чтобы [повторить их](#fluent-цепочка) без нового поиска. Нужны редко |

Чтобы получить то же падение снова, передайте seed из сообщения:

```bash
PROPERTY_SEED=13 vendor/bin/phpunit tests/ExcerptTest.php
```

Теперь исправьте функцию, и та же команда пройдёт:

```php
function excerpt(string $text, int $limit): string
{
    if (strlen($text) <= $limit) {
        return $text;
    }

    return $limit <= 3 ? substr($text, 0, $limit) : substr($text, 0, $limit - 3) . '...';
}
```

В следующий раз случайные аргументы могут не попасть в этот вход. Чтобы он
проверялся всегда, закрепите его перед `check()`: `->examples([['aa', 1]])`.
[Корпус](#переменные-окружения) (`PROPERTY_DB`) повторяет падение без правки
теста, пока оно не исправлено.

Дальше: [генераторы](#генераторы), [настройки](#fluent-цепочка) и
[что меняется при переходе с Eris](docs/migrating-from-eris.md) (на английском).

## Использование

Генераторы выбираются по **именам параметров замыкания** — ровно как сигнатура
метода с `#[Property]` в адаптере Testo: порядок в карте `forAll()` не важен, а
имя, которого нет среди параметров, — ошибка.

### Fluent-цепочка

`forAll()` возвращает `PropertyCheck`; каждый сеттер возвращает его же,
`check()` запускает property.

| Метод | Значение |
|---|---|
| `id(string)` | Именует property вместо id, выведенного из вызывающего метода. Ключует корпус и события и служит отображаемым именем — обязателен, когда `forAll()` исполняется внутри замыкания |
| `runs(int)` | Сколько успешных проверок выполнить (по умолчанию 100). Discard-прогоны не считаются |
| `seed(int)` | Пинит random-фазу для воспроизведения. Одновременно отключает replay корпуса — запиненный прогон важнее |
| `maxShrinks(int)` | Потолок принятых shrink-шагов; `0` выключает shrinking |
| `maxDiscards(int)` | Порог для бюджета discard'ов **и** бюджета skip'ов. Оставленные неявными, они различаются: `runs * 10` для discard'ов и `runs` для skip'ов окружения |
| `timeoutMs(int)` | Wall-clock дедлайн одного прогона — превышение валит property с `DeadlineExceededException` |
| `budgetMs(int)` | Wall-clock бюджет всей random-фазы — исчерпание валит с `TimeBudgetExceededException` |
| `examples(array)` | Фиксированные позиционные кортежи аргументов, выполняются **до** random-фазы; упавший пример останавливает прогон и не shrink-ается |
| `listeners(...)` | `PropertyListener`-наблюдатели событий жизненного цикла движка |
| `shrink(ShrinkMode)` | Насколько усердно минимизировать: `Full` (по умолчанию), `Off` (сообщить вход как сгенерирован), `Bounded` с бюджетом |
| `shrinkBudgetMs(int)` | Бюджет спуска в реальном времени — единственная ручка, которая стоит детерминизма: докуда дойдёт спуск, зависит от того, как долго исполняется тело, поэтому на быстрой и медленной машине минимизация может закончиться по-разному |
| `phases(array)` | Какие стадии выполнять (`Phase::Examples`, `Corpus`, `Random`, `Shrink`); подмножество осознанно обменивает покрытие на время прогона |
| `derandomize(bool)` | Выводит незаданный seed из id property вместо случайного; явный `seed()` всё равно побеждает |
| `path(string)` | Воспроизводит записанный спуск shrink вместо повторного поиска; нужен seed того прогона |
| `edgeCases(EdgeCases)` | `None` выключает граничное смещение числовых генераторов — для property, которой края стоят только прогонов |
| `auto(bool = true)` | Достраивает генераторы из сигнатуры кложуры для параметров, не покрытых картой `forAll()`; карта становится частичными overrides. По умолчанию выключен и дефолтом не станет |
| `throws(string)` | Класс исключения, которое обязан бросить каждый trial: бросивший его trial проходит, не бросивший (или бросивший другой класс) валит property и shrink-ается. Замена `expectException()` на уровне property — сам `expectException()` бросок из тела не видит |
| `exhaustive(bool = true)` | Обойти весь домен параметров вместо выборки, когда каждый генератор — `Enumerable`, а произведение умещается в бюджет; иначе фаза делает выборку, а предупреждение говорит почему. `runs()` при обходе игнорируется — см. [README core](https://github.com/rasuvaeff/property-testing-core#exhaustive-mode) |
| `exhaustiveBudget(int)` | Наибольший домен, который обходит `exhaustive()` (по умолчанию 10 000) |
| `flakyReplays(int)` | Повторные исполнения минимизированного контрпримера (по умолчанию 2); прошедший помечает его flaky, со строкой `Flaky:` в сообщении. `0` выключает — см. [детекцию flaky](https://github.com/rasuvaeff/property-testing-core#flaky-detection) |
| `failOn(int)` | PHP-диагностики этих уровней (`E_WARNING \| E_DEPRECATED`, …), поднятые телом, валят прогон с `\ErrorException` в месте, где подняты, и вход сжимается, как любой другой контрпример. `0` (по умолчанию) ничего не меняет; незабранный уровень уходит собственному обработчику PHPUnit, диагностика, заглушённая `@`, остаётся заглушённой — это `#[Property(failOn: …)]` Testo-адаптера |
| `searchRuns(int)` | Сколько тел может исполнить целевой поиск после random-фазы, если тело вызывает `Target::maximize()`/`minimize()` (по умолчанию 0 — без поиска) — см. [целевой поиск](https://github.com/rasuvaeff/property-testing-core#targeted-search-target) |

Каждый сеттер проверяет аргумент в момент вызова, с именем property в
сообщении: `runs(0)` бросает
`Property "testSortIsIdempotent": runs must be greater than or equal to 1`
(так же `maxShrinks`/`maxDiscards`/`flakyReplays`/`searchRuns`/`failOn` ниже `0` и
`timeoutMs`/`budgetMs`/`shrinkBudgetMs`/`exhaustiveBudget` ниже `1`). `path()` или
`PROPERTY_PATH` без `seed()` и без `PROPERTY_SEED` — в любом порядке — так же
отвергает `check()`; `path()` вместе с `PROPERTY_SEED` принимается. Здесь
отличие от Testo-адаптера: там `path` в атрибуте без `seed` в атрибуте
отвергается, даже если задан `PROPERTY_SEED`. Карту `forAll()`
`check()` тоже проверяет до запуска движка: значение, не являющееся
`ArbitraryInterface`, даёт
`Property "…": forAll() expects array<string, ArbitraryInterface>, got int for key "x"`,
а ключ, не являющийся параметром кложуры, —
`Property "…": forAll() covers "vlaue", which is not a parameter of the property`
— с `auto()` и без него, потому что опечатанная запись иначе прошла бы зелёной
в том домене, который есть у настоящего параметра.

### Автогенераторы из сигнатуры (`auto()`)

Когда параметры кложуры полностью описаны типами, карту `forAll()` можно не
писать вовсе: `auto()` строит генератор для каждого непокрытого параметра из
сигнатуры самой кложуры через
[`Gen::forParameters()`](https://github.com/rasuvaeff/property-testing-core) —
psalm-тип из `@param`, если у кложуры есть docblock (`int<1, 300>`,
`non-empty-string`, `list<T>`, `'a'|'b'`), иначе нативный. Docblock над
кложурой — легальный PHP, и рефлексия видит его в любом естественном
размещении:

```php
$this->forAll()
    ->auto()
    ->check(
        /**
         * @param int<1, 300> $base
         * @param int<1, 86400> $cap
         */
        function (int $base, int $cap): void {
            self::assertLessThanOrEqual(86_400, $cap);
        },
    );
```

Карта `forAll()` становится **overrides** и может быть частичной — это выход
для доменов, которые psalm-типом не выразить (float-диапазон, зависимая пара
через `Gen::flatMap()`):

```php
$this->forAll(['multiplier' => Gen::floatBetween(1.0, 4.0)])
    ->auto()
    ->check(
        /** @param int<1, 40> $attempt */
        function (float $multiplier, int $attempt): void { /* … */ },
    );
```

Правила — дословно как у Testo-адаптера (`#[Property(auto: true)]`):

- **Строго opt-in.** Голый `int` или `float` достраивается до полного
  нативного домена, и только автор property знает, тот ли это домен. Всё
  более узкое — аннотировать или переопределять.
- Нечитаемый тип (голый `array`, `mixed`, параметр без типа, variadic) —
  ошибка с именем функции и параметра, никогда не «угаданный генератор
  пошире».
- Ключ `forAll()`, не являющийся параметром кложуры, — ошибка, с `auto()` и
  без него; при `auto()` merge-семантика иначе молча заменила бы опечатанную
  запись генератором из сигнатуры.
- Полная карта плюс `auto()` легальна — auto ничего не достраивает.
- Переменной окружения `PROPERTY_AUTO` нет намеренно: окружение крутит сьют,
  а `auto()` меняет смысл аргументов конкретной property.

### Генераторы на параметре (`#[Generate]`)

Параметр может нести генератор сам — атрибут `#[Generate]` из ядра
(`rasuvaeff/property-testing-core` 1.2):

```php
use Rasuvaeff\PropertyTesting\Arbitrary\IntArbitrary;
use Rasuvaeff\PropertyTesting\Generate;

$this->forAll()->check(static function (
    #[Generate(new IntArbitrary(0, 10_000))]
    int $base,
    #[Generate([Generators::class, 'attempts'])]
    int $attempt,
): void {
    // ...
});
```

- Работает **без `auto`**: карта `forAll()` может быть пустой, достаточно
  одних атрибутов — при условии, что они покрывают каждый параметр. Карта и
  атрибуты могут и поделить параметры между собой. Параметр, не покрытый ни тем, ни другим, —
  отказ с его именем; из типов ничего не выводится, пока не сказано
  `auto()`.
- Под `auto()` атрибут читается после карты `forAll()` и до `@param`-типа и
  нативного типа.
- Аргумент — arbitrary, построенный через `new`, или ссылка на статическую
  фабрику, которая его возвращает (`'method'`, `'Class::method'`,
  `[Class::class, 'method']`, invokable), — так используются `Gen::map()`,
  `Gen::email()`, `Gen::regex()` и другие генераторы на замыканиях. Что
  выражается через `new` — в README ядра.

### Имя property (`id()`)

`id()` именует property:

```php
$this->forAll(['values' => Gen::arrayOf(Gen::int())])
    ->id('sort::idempotent')
    ->runs(300)
    ->check(static function (array $values): void { /* … */ });
```

Без него имя выводится из вызывающего метода — что верно для метода теста и
неверно для **замыкания**: стабильного имени у замыкания в PHP нет. На PHP 8.3
все замыкания класса — `{closure}`, поэтому две property одного файла делят
ключ корпуса и затирают контрпримеры друг друга; с 8.4 имя выглядит как
`{closure:/path/File.php:19}`, и вставка строки выше осиротит вчерашнюю
запись. Ничего при этом не бросается — корпус просто перестаёт воспроизводить
падение, ради которого существует.

Поэтому вызывайте `id()` всегда, когда `forAll()` исполняется внутри замыкания, а не
напрямую в методе теста (обычный источник — `it()` и `test()` в Pest). Id
ключует регрессионный корпус и все события и одновременно становится
отображаемым именем: одна строка идентифицирует property и в корпусе, и в
событиях, и в печатном выводе.

### Ожидаемые исключения (`throws()`)

`expectException()` внутри кложуры `check()` работать не может: исполнитель
видит каждый бросок раньше собственного механизма ожиданий PHPUnit, и ожидаемое
исключение фальсифицировало бы property. `throws()` объявляет ожидание там, где
оно проверяется:

```php
$this->forAll(['width' => Gen::intBetween(1, 5000), 'minWidth' => Gen::intBetween(2, 5000)])
    ->runs(200)
    ->throws(ImageUploadException::class)
    ->check(static function (int $width, int $minWidth): void {
        $validator->validate(imageWithWidth($width), profileWithMinWidth($minWidth));
    });
```

Семантика, на каждый trial:

- Бросает класс (наследник подходит) — trial **проходит**.
- Возвращается нормально — trial **валится** с `Expected <class> to be thrown,
  but it was not`, и вход shrink-ается как любой контрпример.
- Бросает другой класс — этот бросок и есть падение, ровно как без `throws()`.
- Упавшая ассерция — никогда не ожидаемый бросок. `AssertionFailedError`
  PHPUnit наследует `\RuntimeException`, поэтому `throws()` отвергает класс,
  экземпляром которого она является — `\RuntimeException`, `\Exception`,
  `\Throwable` — с `a failed assertion is an instance of it`; называйте
  исключение, которое бросает тело. Упавший `assertSame()` в теле валит
  trial, какой бы класс ни ожидался.
- `markTestSkipped()`/`markTestIncomplete()` всё равно пропускают прогон, а
  `Assume::that()` — discard'ит его: вердикт окружения о прогоне никогда не
  становится пасом, заработанным броском.

Класс, не являющийся `Throwable`, отвергается сразу — опечатанное имя иначе
валило бы каждый прогон без единого слова объяснения.

### Как результаты ложатся на PHPUnit

- Проверка **и есть** assertion: каждый исход засчитывает одну assertion на
  выполняющемся `TestCase`, так что property, тело которой ничего не
  ассертит, никогда не помечается risky — ни на пассе, ни на фальсификации
  (упавшая property отчитывается один раз, как failure). Ничего не
  засчитывает только property, каждый прогон которой был пропущен: такой
  тест пропущен, а не проверен.
- Каждый **непроходной исход** (falsified, gave up, непокрытый cover, deadline,
  budget, отказ генерации, упавший example, воспроизведённая регрессия)
  становится **одним `AssertionFailedError`**: сообщение — родное сообщение
  движка (seed, original/shrunk аргументы, статистика shrink), а `previous` —
  engine-исключение (`PropertyViolationException`, `GaveUpException`,
  `RegressionViolationException`, …).
- `Assume::that()` — это **discard прогона внутри property**, движок повторяет
  попытку; PHPUnit-тест никогда не помечается skipped.
- `markTestSkipped()` / `markTestIncomplete()` внутри тела **пропускают этот
  прогон** (discard); если пропущены все прогоны, исключение пробрасывается, и
  PHPUnit помечает тест skipped/incomplete. Частично пропущенные прогоны
  тратят собственный бюджет, отдельный от `maxDiscards`: skip — не
  discard, и при исчерпании этого бюджета сообщение называет окружение, а не
  советует сузить генераторы. В отличие от discard'а по `Assume::that()`, skip
  ничего не говорит о входе, поэтому записанная регрессия, чей реплей только
  скипнулся, остаётся в корпусе, а не вычищается.
- `expectException()` не видит исключение тела: движок ловит его как падение
  прогона. Объявляйте ожидание через [`throws()`](#ожидаемые-исключения-throws)
  или проверяйте исключение внутри тела.
- `setUp()` выполняется один раз на тест, а не на каждый вход — property это
  один тестовый метод с одним `check()`. То же касается `tearDown()` и хуков
  `#[Before]`/`#[After]`: состояние, оставленное прогоном, видно следующему
  прогону и каждой попытке усадки. Фикстуры, нужные на каждый вход, стройте
  внутри тела.
- **Ожидания тест-даблов проверяются один раз на свойство.** PHPUnit
  верифицирует созданные им даблы в конце тестового метода — то есть после
  последнего прогона. Невыполненный `once()` поэтому роняет свойство целиком:
  он не привязывается к входу и не усаживается. Дабл, который должен
  проверяться на каждый вход, нужно создавать и верифицировать внутри тела.
- **Мок с `expects()` создавайте внутри замыкания `check()`.** Мок, созданный
  до `check()`, общий для всех прогонов, поэтому превышение счётчика
  (`expects($this->once())`) срабатывает на втором прогоне — и движок выдаёт
  это за контрпример: `Property … falsified after 1 successful run(s)` с
  усаженным входом и `Failure: Saver::save(1): void was not expected to be
  called more than once, actually called N times.` (N включает и
  усадочные попытки). Вход ни при чём; перенесите мок в замыкание, чтобы
  каждый прогон получал свой.
- **Покрытие учитывает попытки усадки.** Все прогоны — случайная фаза,
  воспроизведение корпуса и каждая усадочная попытка — выполняются внутри
  одного тестового метода, поэтому в покрытие теста попадают строки,
  достигнутые только во время усадки.
- Эти три следствия вытекают из того, что движок работает внутри одного
  тестового метода — так устроены точки расширения PHPUnit.
  [Testo-адаптер](https://github.com/rasuvaeff/property-testing-testo) первого
  из них лишён: там каждый прогон идёт через конвейер интерцепторов
  фреймворка, поэтому хуки жизненного цикла выполняются на каждый прогон.
- С **data provider** id корпуса несёт имя набора (`Class::method with data
  set "large"`), чтобы наборы не воспроизводили — и не удаляли — регрессии
  друг друга. Предупреждение о нестабильном id печатается только при
  включённом корпусе, один раз на id.

### Переменные окружения

Те же переменные, разобранные тем же кодом движка, что и в Testo-адаптере, — один контракт на все адаптеры, с одним отличием: здесь `PROPERTY_SEED` закрывает seed, нужный явному `path()`, а Testo-адаптер отвергает `path` в атрибуте без `seed` в атрибуте:

| Переменная | Эффект |
|---|---|
| `PROPERTY_RUNS` | Положительное целое, переопределяет число прогонов каждой property (поднять runs в CI) |
| `PROPERTY_SEED` | Целочисленный seed для property без явного `seed()` (реплей всего suite). Явный `seed()` важнее |
| `PROPERTY_VERBOSE` | Включает трассу: аргументы каждого прогона и каждый принятый shrink-шаг. `''` — не задано; `0`, `false`, `off`, `no` (регистр не важен, пробелы обрезаются) — выключено; всё остальное — включено. |
| `PROPERTY_DB` | Путь к каталогу, включающий регрессионный корпус, либо DSN `redis://host[:port][/db][?prefix=key-prefix]` (`rediss://` для TLS) для корпуса, общего между CI и разработчиками. Не задан — выключен, ничего не пишется |
| `PROPERTY_DB_PASSWORD` | Пароль Redis `AUTH` для `PROPERTY_DB` вида `redis://`/`rediss://`. Хранится вне DSN, поэтому не попадает в строки лога, цитирующие DSN. Не задан или пуст — без `AUTH`; для каталога игнорируется |
| `PROPERTY_PHASES` | Список стадий через запятую (`examples,corpus,random,shrink`, регистр не важен), перекрывающий `phases()`; неизвестное имя — исключение, а не пропуск стадии. `examples,corpus` — быстрый гейт для pull request. Property без examples при этом ничего не проверяет и проходит; такие property считаются, и прогон завершается одной строкой-предупреждением в stderr `N properties not exercised: PROPERTY_PHASES excludes random and they have no examples` (для одной — `1 property not exercised: … and it has no examples`; повторённая property считается один раз). Строка печатается при завершении PHP-процесса — одна на процесс, тест в изолированном процессе печатает свою. `phases()` без `Phase::Random` на property без examples бросает `InvalidArgumentException` (core 1.10) |
| `PROPERTY_DERANDOMIZE` | Выводит каждый незаданный seed из id property: весь сьют становится воспроизводимым без правки кода. Те же слова-переключатели, что у `PROPERTY_VERBOSE`: `''` — не задано, `0`/`false`/`off`/`no` — выключено, всё остальное — включено |
| `PROPERTY_PATH` | Записанный спуск shrink (`CounterExample::$path`) воспроизводится вместо повторного поиска. Нужен seed того прогона; явный `path()` побеждает. Он описывает одно падение, поэтому запускайте с `--filter` на этот один тест — любое другое property сообщит, что путь устарел |
| `PROPERTY_EDGE_CASES` | `mixin` или `none` (регистр не важен) — граничное смещение для всего сьюта, перекрывает `edgeCases()`. Неизвестное значение — исключение |
| `PROPERTY_EXHAUSTIVE` | Включает исчерпывающий режим для каждой property, чей домен умещается в бюджет, перекрывая `exhaustive()`; те же слова-переключатели, что у `PROPERTY_DERANDOMIZE` |
| `PROPERTY_SEARCH_RUNS` | Неотрицательное целое, перекрывающее `searchRuns()` для всего сьюта — больший бюджет поиска на ночном прогоне или `0`, чтобы выключить его. Испорченное значение — исключение |

`PROPERTY_DB` принимает либо каталог, либо Redis-DSN:

```bash
PROPERTY_DB=/tmp/corpus                           vendor/bin/phpunit   # одна машина
PROPERTY_DB=redis://127.0.0.1:6379                vendor/bin/phpunit   # общий
PROPERTY_DB=redis://redis:6379/2?prefix=suite-a:  vendor/bin/phpunit   # общий сервер, база 2, свой префикс
PROPERTY_DB=rediss://redis.example.com            vendor/bin/phpunit   # TLS
```

Форма DSN — та же, что у всех остальных (регистрация IANA, predis, Symfony):
путь — индекс базы, префикс ключей — query-параметр `prefix`, `rediss://` —
TLS. Форма до 0.6 с префиксом в пути (`redis://host/suite-a:`) отклоняется с
подсказкой нового написания. Значение разбирает `CorpusFactory` движка,
общий с Testo-адаптером.

Каталог помнит контрпример для того, кто им владеет, — в CI это машина,
которую удаляют вместе с job'ом. Redis-форма — тот же корпус в том же
документе, но общий. Нужен `ext-redis` или `predis/predis`; отсутствие обоих —
ошибка, а не тихий откат на файловую систему. `PROPERTY_DB` с любой другой
схемой — опечатка `rediss://`, другой бэкенд — тоже ошибка, а не каталог с
именем схемы. Учётные данные в DSN (`redis://user:pass@host`) отклоняются, а не
молча отбрасываются; пароль Redis AUTH передаётся в `PROPERTY_DB_PASSWORD`.

Корпус, которым нельзя воспользоваться, — каталог, который не создаётся или не
пишется, путь к обычному файлу, недоступный Redis, — не валит свойство, но и
больше не молчит: на каждую неудачную операцию печатается одно предупреждение
в stderr, без `PROPERTY_VERBOSE`, например
`Property "check" corpus unavailable (remember): …`. Каталог пишется только при
фальсификации, поэтому сломанный каталог виден именно тогда. Записанный seed,
чей повтор не воспроизвёл падение и не прошёл (gave up, кончился бюджет),
остаётся в корпусе и печатает
`Property "check" replay inconclusive for corpus seed N (GaveUp); the entry is kept`.

Формат корпуса — ровно тот, что писал `rasuvaeff/property-testing` 2.8:
корпус, записанный под Testo (или под 2.x), реплеится здесь, и наоборот. При
falsification записывается минимальный вход; следующий прогон реплеит
записанные падения **первыми** (если property не запинена `seed()`) и
всё ещё красное падение репортит как `RegressionViolationException`;
позеленевшее — вычищается.

### Распределение и discard'ы

`Classify::label()`/`when()`/`cover()` работают внутри тела property. Когда
классифицированная property проходит, адаптер печатает распределение меток:

```
Property "testSortKeepsEveryElement" distribution: long 39% (77/200), short 61% (123/200)
```

Property, отбрасывающая больше 90% попыток (через `Assume::that()`), получает
предупреждение с советом сузить генераторы. Явный пример, отброшенный телом,
всё равно проходит, но тоже получает предупреждение в stderr: он ничего не
проверил.

Рядом со строкой распределения адаптер печатает остальное, что измерил
движок: каждую таблицу `Classify::tabulate()` с долями тегов и парами,
встретившимися вместе (`Property "…" table features: compressed 40% (80/200),
retried 15% (30/200); together: compressed & retried 10% (20/200)`), обошёл ли
исчерпывающий режим домен (`enumerated its whole domain of 24 input(s)`,
stdout) или почему сделал выборку (stderr), и отчёт поиска property, которая
что-то целит (`search: 100 evaluation(s); delay max 58210 (7 improvement(s))`).
`PROPERTY_VERBOSE` дополнительно логирует каждое событие `TargetImproved` с
давшим его входом.

Эта диагностика — распределение в stdout, предупреждение о discard'ах и
предупреждения о нестабильном id в stderr — пишется прямо в потоки процесса,
пока PHPUnit печатает точки прогресса, поэтому каждая строка начинается с
собственного перевода строки (`\n` + строка + `\n`), а не приклеивается к
хвосту `....F..`. Testo-адаптер, у которого строки прогресса нет, печатает те
же строки без ведущего перевода. Потоки и точный формат — диагностика для
человека у терминала, не контракт: grep'ать стоит по префиксу
`Property "<name>"`, а не по смещению в байтах. Строки и их порядок — движка
(`DiagnosticLines`, `TraceListener`) и общие с Testo-адаптером: предупреждение
идёт в stderr, всё остальное — в stdout. Доля округляется половиной вверх по
точному отношению (`23/40` даёт 58%).

### Почему нет атрибута `#[Property]`?

Публичный extension/event API PHPUnit наблюдает за выполнением тестов, но не
даёт устойчивого контракта для перехвата и многократного повторного вызова
тестового метода — а это ровно то, что обязан делать property-атрибут. Этот
адаптер сознательно не зависит от внутренностей PHPUnit; fluent-API хватает
документированной поверхности. Атрибут может появиться позже — только если
его можно построить на документированном extension API поддерживаемых мажоров.

### Генераторы

Полный каталог генераторов (`Gen::int()` … `Gen::subset()`, `Gen::regex()`,
`Gen::commands()`, `Gen::draw()`, `Shrinkable`, собственные
`ArbitraryInterface`, stateful/model-based тестирование) — это API движка,
задокументированный в
[README core](https://github.com/rasuvaeff/property-testing-core#generators).
Всё оттуда используется из замыкания `check()` как есть.

## Публичный API этого пакета

| Тип | Роль |
|---|---|
| `Rasuvaeff\PropertyTesting\PhpUnit\PropertyTesting` | Трейт, который подмешивается в `TestCase`; единственная точка входа — `forAll()` |
| `Rasuvaeff\PropertyTesting\PhpUnit\PropertyCheck` | Fluent-строитель: резолвит цепочку и окружение в core `PropertyDefinition`, запускает движок, мапит структурный результат на PHPUnit |

`VerboseListener`, `PhpUnitTrialExecutor`, конструктор `PropertyCheck` и его
seam `output()` — `@internal`. Переменные окружения и DSN `PROPERTY_DB`
разбирает движок (`Environment`, `CorpusFactory`), он же применяет приоритет
между переменной и сеттером, поэтому под Testo-адаптером они значат то же
самое. `failOn()` — это `FailOnTrialExecutor` движка.

## Безопасность

Сгенерированные значения псевдослучайны (seeded MT19937), не криптографичны.
Seed — не секрет: он намеренно печатается в выводе падения. Файлы корпуса
`PROPERTY_DB` — тестовые артефакты: они содержат сгенерированные входы как
есть, не указывайте переменную на публикуемый каталог.

## Примеры

См. [examples/](examples/) — полный property-based `TestCase`:

```bash
vendor/bin/phpunit examples/SortPropertyTest.php
```

## Разработка

```bash
make install     # composer install (Docker)
make build       # validate + normalize + require-checker + cs + psalm + тесты
make cs-fix      # применить code style
make mutation    # мутационное тестирование infection
```

Тесты гоняются через PHPUnit (`composer test` — это `phpunit`), не Testo.

## Лицензия

[BSD-3-Clause](LICENSE.md)
