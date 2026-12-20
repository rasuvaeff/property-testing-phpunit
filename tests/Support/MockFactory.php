<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\PhpUnit\Tests\Support;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Creates a mock on a test case that never runs, so its expectations are not
 * verified at the end of the test that uses it: that test pins the failure
 * the property reports, not PHPUnit's own end-of-test verdict.
 */
final class MockFactory extends TestCase
{
    /**
     * @template T of object
     * @param class-string<T> $type
     * @return MockObject&T
     */
    public function mockOf(string $type): MockObject
    {
        return $this->createMock($type);
    }
}
