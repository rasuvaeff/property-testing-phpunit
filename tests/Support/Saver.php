<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\PhpUnit\Tests\Support;

interface Saver
{
    public function save(int $value): void;
}
