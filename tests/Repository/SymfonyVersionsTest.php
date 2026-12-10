<?php

declare(strict_types=1);

namespace YorvoID\Tests\Repository;

use Composer\Semver\Semver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * YorvoID supports Symfony 7.4 (LTS) and 8.1 or later. CI runs the tests on both, but from the root
 * composer.json: a package that narrows its own constraint would still pass there, and lock out every
 * application on the other version, such as those of frameworks that stay on Symfony 7.4. Contracts
 * and polyfills have versions of their own and are left out.
 */
final class SymfonyVersionsTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    /** The newest 7.4 and a later 8.x: a constraint that accepts both accepts 7.4 and 8.1 or later. */
    private const array SUPPORTED = ['7.4.99', '8.99.0'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function constraints(): iterable
    {
        $files = glob(self::ROOT.'/packages/*/composer.json');
        \assert(\is_array($files) && [] !== $files);

        foreach ($files as $file) {
            $composer = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
            \assert(\is_array($composer) && \is_string($composer['name']));
            $require = $composer['require'] ?? [];
            \assert(\is_array($require));

            foreach ($require as $name => $constraint) {
                \assert(\is_string($name) && \is_string($constraint));
                if (self::isVersionedWithSymfony($name)) {
                    yield $composer['name'].' requires '.$name => [$constraint];
                }
            }
        }
    }

    #[DataProvider('constraints')]
    public function testAcceptsEverySupportedSymfony(string $constraint): void
    {
        self::assertTrue(self::acceptsEverySupportedSymfony($constraint), \sprintf('"%s" has to accept Symfony 7.4 and 8.1 or later.', $constraint));
    }

    public function testRefusesAConstraintThatLeavesOneOut(): void
    {
        self::assertTrue(self::acceptsEverySupportedSymfony('^7.4.24 || ^8.1.12'));
        self::assertFalse(self::acceptsEverySupportedSymfony('^8.1'));
        self::assertFalse(self::acceptsEverySupportedSymfony('^7.4'));
    }

    public function testLeavesContractsAndPolyfillsOut(): void
    {
        self::assertTrue(self::isVersionedWithSymfony('symfony/clock'));
        self::assertFalse(self::isVersionedWithSymfony('symfony/service-contracts'));
        self::assertFalse(self::isVersionedWithSymfony('symfony/polyfill-mbstring'));
        self::assertFalse(self::isVersionedWithSymfony('psr/clock'));
    }

    private static function isVersionedWithSymfony(string $name): bool
    {
        return str_starts_with($name, 'symfony/') && !str_ends_with($name, '-contracts') && !str_starts_with($name, 'symfony/polyfill-');
    }

    private static function acceptsEverySupportedSymfony(string $constraint): bool
    {
        foreach (self::SUPPORTED as $version) {
            if (!Semver::satisfies($version, $constraint)) {
                return false;
            }
        }

        return true;
    }
}
