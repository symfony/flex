<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Flex\Tests\Config;

use Composer\Composer;
use Composer\IO\IOInterface;
use Composer\Package\Package;
use Composer\Repository\InstalledRepositoryInterface;
use Composer\Repository\RepositoryManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Flex\Config\ConfigFormat;
use Symfony\Flex\Options;

class ConfigFormatTest extends TestCase
{
    private const YAML = "framework:\n    secret: s3cr3t\n";

    protected function setUp(): void
    {
        @mkdir(FLEX_TEST_DIR.'/config', 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink(FLEX_TEST_DIR.'/config/packages/existing.yaml');
    }

    public function testYamlIsTheDefault()
    {
        $format = $this->createConfigFormat([]);

        $this->assertFalse($format->isPhp());
        $this->assertNull($format->convertRecipeFile('config/packages/framework.yaml', self::YAML, FLEX_TEST_DIR));
    }

    #[DataProvider('provideConvertedPaths')]
    public function testConvertsFilesLoadedByTheKernel(string $path, string $expectedPath, string $expectedClass)
    {
        $converted = $this->createConfigFormat()->convertRecipeFile($path, "foo:\n    bar: baz\n", FLEX_TEST_DIR);

        $this->assertSame($expectedPath, $converted[0]);
        $this->assertStringContainsString('return '.$expectedClass.'::config([', $converted[1]);
    }

    public static function provideConvertedPaths(): iterable
    {
        yield ['config/packages/framework.yaml', 'config/packages/framework.php', 'App'];
        yield ['config/packages/dev/debug.yaml', 'config/packages/dev/debug.php', 'App'];
        yield ['config/services.yaml', 'config/services.php', 'App'];
        yield ['config/services_test.yaml', 'config/services_test.php', 'App'];
        yield ['config/routes.yaml', 'config/routes.php', 'Routes'];
        yield ['config/routes/framework.yaml', 'config/routes/framework.php', 'Routes'];
        yield ['./config/routes/framework.yaml', './config/routes/framework.php', 'Routes'];
    }

    #[DataProvider('provideIgnoredPaths')]
    public function testKeepsOtherFiles(string $path)
    {
        $this->assertNull($this->createConfigFormat()->convertRecipeFile($path, self::YAML, FLEX_TEST_DIR));
    }

    public static function provideIgnoredPaths(): iterable
    {
        yield 'outside of the config dir' => ['compose.yaml'];
        yield 'not a YAML file' => ['config/packages/framework.xml'];
        yield 'yml extension' => ['config/packages/framework.yml'];
        yield 'Doctrine mapping' => ['config/doctrine/User.orm.yaml'];
        yield 'validation rules' => ['config/validator/validation.yaml'];
        yield 'other root file' => ['config/bundles.yaml'];
    }

    public function testUsesTheConfiguredConfigDir()
    {
        $format = $this->createConfigFormat(['symfony' => ['config-format' => 'php'], 'config-dir' => 'etc']);

        $this->assertNull($format->convertRecipeFile('config/packages/framework.yaml', self::YAML, FLEX_TEST_DIR));
        $this->assertSame('etc/packages/framework.php', $format->convertRecipeFile('etc/packages/framework.yaml', self::YAML, FLEX_TEST_DIR)[0]);
    }

    public function testKeepsYamlWhenTheProjectAlreadyHasTheFile()
    {
        @mkdir(FLEX_TEST_DIR.'/config/packages');
        file_put_contents(FLEX_TEST_DIR.'/config/packages/existing.yaml', self::YAML);

        $this->assertNull($this->createConfigFormat()->convertRecipeFile('config/packages/existing.yaml', self::YAML, FLEX_TEST_DIR));
    }

    public function testKeepsYamlBeforeSymfony74()
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('writeError')
            ->with('    <warning>Keeping YAML config files from recipes: the PHP format requires "symfony/dependency-injection" 7.4 or higher.</warning>');

        $format = $this->createConfigFormat(io: $io, versions: ['symfony/dependency-injection' => '7.3.5.0', 'symfony/routing' => '7.4.0.0']);

        $this->assertNull($format->convertRecipeFile('config/packages/a.yaml', self::YAML, FLEX_TEST_DIR));
        $this->assertNull($format->convertRecipeFile('config/packages/b.yaml', self::YAML, FLEX_TEST_DIR));
        $this->assertNotNull($format->convertRecipeFile('config/routes/a.yaml', "a:\n    path: /\n", FLEX_TEST_DIR));
    }

    public function testKeepsYamlWhenTheComponentIsNotInstalled()
    {
        $format = $this->createConfigFormat(versions: ['symfony/routing' => '8.0.0.0']);

        $this->assertNull($format->convertRecipeFile('config/packages/a.yaml', self::YAML, FLEX_TEST_DIR));
    }

    public function testAcceptsDevVersions()
    {
        $format = $this->createConfigFormat(versions: ['symfony/dependency-injection' => '7.4.9999999.9999999-dev']);

        $this->assertNotNull($format->convertRecipeFile('config/packages/a.yaml', self::YAML, FLEX_TEST_DIR));
    }

    public function testKeepsUnconvertibleFiles()
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->once())
            ->method('writeError')
            ->with('    <warning>Keeping "config/packages/a.yaml" in YAML format as it uses features that cannot be converted to PHP.</warning>');

        $format = $this->createConfigFormat(io: $io);

        $this->assertNull($format->convertRecipeFile('config/packages/a.yaml', "foo: !custom bar\n", FLEX_TEST_DIR));
    }

    public function testWarningsCanBeDisabled()
    {
        $io = $this->createMock(IOInterface::class);
        $io->expects($this->never())->method('writeError');

        $format = $this->createConfigFormat(io: $io, versions: []);

        $this->assertNull($format->convertRecipeFile('config/packages/a.yaml', self::YAML, FLEX_TEST_DIR, false));
    }

    private function createConfigFormat(array $extra = ['symfony' => ['config-format' => 'php']], ?IOInterface $io = null, array $versions = ['symfony/dependency-injection' => '8.0.1.0', 'symfony/routing' => '8.0.1.0']): ConfigFormat
    {
        $repository = $this->createStub(InstalledRepositoryInterface::class);
        $repository->method('findPackage')->willReturnCallback(
            static fn (string $name) => isset($versions[$name]) ? new Package($name, $versions[$name], $versions[$name]) : null
        );
        $repositoryManager = $this->createStub(RepositoryManager::class);
        $repositoryManager->method('getLocalRepository')->willReturn($repository);
        $composer = $this->createStub(Composer::class);
        $composer->method('getRepositoryManager')->willReturn($repositoryManager);

        $io ??= $this->createStub(IOInterface::class);

        return new ConfigFormat($composer, $io, new Options($extra + ['config-dir' => 'config', 'root-dir' => FLEX_TEST_DIR], $io));
    }
}
