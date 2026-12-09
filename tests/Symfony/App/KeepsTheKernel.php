<?php

declare(strict_types=1);

namespace YorvoID\Tests\Symfony\App;

/**
 * The test kernel a test case boots, and the way to reach it once booted.
 *
 * The accessor types the kernel the same way under every supported Symfony version: PHPStan
 * narrows a nullable property differently across them, so a nullsafe call or an assert on the
 * property passes under one and fails under another.
 */
trait KeepsTheKernel
{
    private ?TestKernel $kernel = null;

    private function kernel(): TestKernel
    {
        \assert(null !== $this->kernel, 'Boot the kernel first.');

        return $this->kernel;
    }
}
