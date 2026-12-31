<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\PhpUnit\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rasuvaeff\PropertyTesting\Gen;

/**
 * Runs what the documentation tells a reader to run, in a PHPUnit process of
 * its own, and compares the output it promises.
 */
#[CoversNothing]
final class DocumentationTest extends TestCase
{
    #[DataProvider('readmeProvider')]
    public function testTheFirstPropertyFailsAsTheReadmeShows(string $file, string $heading): void
    {
        $section = self::section($file, $heading);
        [$test, $fixed] = self::blocks($section, 'php');
        [$promised] = self::blocks($section, 'text');
        self::assertSame(1, preg_match('/^PROPERTY_SEED=(\d+) /m', $section, $seed));

        [$exit, $output] = self::phpunit('ExcerptTest', $test, $seed[1]);

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString($promised, $output);

        $repaired = preg_replace_callback('/^function excerpt\(.*?^}\n/ms', static fn(): string => $fixed, $test, count: $count);
        self::assertSame(1, $count);

        [$exit, $output] = self::phpunit('ExcerptTest', (string) $repaired, $seed[1]);

        self::assertSame(0, $exit, $output);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function readmeProvider(): iterable
    {
        yield 'English' => ['README.md', 'Your first property'];
        yield 'Russian' => ['README.ru.md', 'Первое свойство'];
    }

    public function testTheMigratedExamplePasses(): void
    {
        [, $migrated] = self::blocks(self::section('docs/migrating-from-eris.md', 'A complete example'), 'php');

        [$exit, $output] = self::phpunit('HoursTest', $migrated, '1');

        self::assertSame(0, $exit, $output);
    }

    public function testTheGuideNamesOnlyGeneratorsThatExist(): void
    {
        preg_match_all('/Gen::(\w+)\(/', self::section('docs/migrating-from-eris.md', 'Generators'), $matches);
        self::assertNotSame([], $matches[1]);

        foreach ($matches[1] as $generator) {
            self::assertTrue(method_exists(Gen::class, $generator), 'Gen::' . $generator);
        }
    }

    private static function section(string $file, string $heading): string
    {
        $markdown = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../' . $file));
        self::assertSame(1, preg_match('/^## ' . preg_quote($heading, '/') . '\n(.*?)(?=^## )/ms', $markdown, $section), $file);

        return $section[1];
    }

    /**
     * @return non-empty-list<string>
     */
    private static function blocks(string $section, string $language): array
    {
        preg_match_all('/^```' . $language . '\n(.*?)^```$/ms', $section, $blocks);
        self::assertNotSame([], $blocks[1]);

        return $blocks[1];
    }

    /**
     * @return array{int, string}
     */
    private static function phpunit(string $class, string $code, string $seed): array
    {
        $root = \dirname(__DIR__);
        $directory = sys_get_temp_dir() . '/property-testing-docs-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $file = $directory . '/' . $class . '.php';
        file_put_contents($file, $code);
        // Only the seed: a corpus or a run count of this suite must not leak in.
        $environment = array_filter(getenv(), static fn(string $name): bool => !str_starts_with($name, 'PROPERTY_'), \ARRAY_FILTER_USE_KEY);

        try {
            $process = proc_open(
                [\PHP_BINARY, $root . '/vendor/bin/phpunit', '--no-configuration', '--do-not-cache-result', '--colors=never', '--bootstrap', $root . '/vendor/autoload.php', $file],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                $directory,
                ['PROPERTY_SEED' => $seed] + $environment,
            );
            \assert(\is_resource($process));
            $output = str_replace("\r\n", "\n", (string) stream_get_contents($pipes[1]));
            fclose($pipes[1]);

            return [proc_close($process), $output];
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }
}
