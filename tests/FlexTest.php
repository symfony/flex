<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Flex\Tests;

use Composer\Composer;
use Composer\Config;
use Composer\DependencyResolver\Operation\InstallOperation;
use Composer\DependencyResolver\Operation\UninstallOperation;
use Composer\Factory;
use Composer\Installer\InstallationManager;
use Composer\Installer\PackageEvent;
use Composer\IO\BufferIO;
use Composer\Package\CompletePackage;
use Composer\Package\Link;
use Composer\Package\Locker;
use Composer\Package\Package;
use Composer\Package\RootPackageInterface;
use Composer\Plugin\PluginEvents;
use Composer\Plugin\PluginInterface;
use Composer\Plugin\PreCommandRunEvent;
use Composer\Repository\LockArrayRepository;
use Composer\Repository\RepositoryInterface;
use Composer\Repository\RepositoryManager;
use Composer\Repository\WritableRepositoryInterface;
use Composer\Script\Event;
use Composer\Script\ScriptEvents;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Util\Http\Response as ComposerResponse;
use Composer\Util\HttpDownloader;
use Composer\Util\Loop;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Flex\Configurator;
use Symfony\Flex\Downloader;
use Symfony\Flex\Flex;
use Symfony\Flex\Lock;
use Symfony\Flex\Options;
use Symfony\Flex\Recipe;
use Symfony\Flex\Response;

class FlexTest extends TestCase
{
    public function testPostInstall()
    {
        $data = [
            'manifests' => [
                'dummy/dummy' => [
                    'manifest' => [
                        'post-install-output' => ['line 1 %CONFIG_DIR%', 'line 2 %VAR_DIR%'],
                        'bundles' => [
                            'Symfony\\Bundle\\FrameworkBundle\\FrameworkBundle' => ['all'],
                        ],
                    ],
                    'origin' => 'dummy/dummy:1.0@github.com/symfony/recipes:main',
                ],
            ],
            'locks' => [
                'dummy/dummy' => [
                    'recipe' => [],
                    'version' => '',
                ],
            ],
        ];

        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);
        $package = new Package('dummy/dummy', '1.0.0', '1.0.0');
        $recipe = new Recipe($package, 'dummy/dummy', 'install', $data['manifests']['dummy/dummy'], $data['locks']['dummy/dummy']);

        $rootPackage = $this->mockRootPackage();
        $flex = $this->mockFlex($io, $rootPackage, $recipe, $data);
        $flex->record($this->mockPackageEvent($package));
        $flex->install($this->mockFlexEvent());

        $expected = [
            '<bg=blue;fg=white>              </>',
            '<bg=blue;fg=white> What\'s next? </>',
            '<bg=blue;fg=white>              </>',
            '',
            '<info>Some files have been created and/or updated to configure your new packages.</>',
            'Please <comment>review</>, <comment>edit</> and <comment>commit</> them: these files are <comment>yours</>.',
            '',
            '<bg=yellow;fg=white> dummy/dummy </> instructions:',
            '',
            'line 1 config',
            'line 2 var',
            '',
        ];
        $postInstallOutput = \Closure::bind(function () {
            return $this->postInstallOutput;
        }, $flex, Flex::class)->__invoke();
        $this->assertSame($expected, $postInstallOutput);

        $this->assertSame(
            <<<EOF

                Symfony operations: 1 recipe ()
                  - Configuring dummy/dummy (>=1.0): From github.com/symfony/recipes:main

                EOF,
            str_replace("\r\n", "\n", $io->getOutput())
        );
    }

    public function testActivateLoadsClasses()
    {
        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);

        $package = $this->mockRootPackage();
        $package->method('getRequires')->willReturn([new Link('dummy', 'symfony/flex', class_exists(MatchAllConstraint::class) ? new MatchAllConstraint() : null)]);

        $composer = $this->mockComposer($this->mockLocker(), $package, Factory::createConfig($io));
        if (version_compare('2.0.0', PluginInterface::PLUGIN_API_VERSION, '>')) {
            $composer->setRepositoryManager($this->mockManager());
        }

        $flex = new Flex();
        $flex->activate($composer, $io);

        $this->assertTrue(class_exists(Response::class, false));
    }

    #[DataProvider('provideCommandsResolvingPackageAliases')]
    public function testPackageAliasesAreResolvedBeforeCommandRun(string $command, array $expectedPackages)
    {
        $downloader = $this->createStub(Downloader::class);
        $downloader->method('getAliases')->willReturn(['serializer' => 'symfony/serializer-pack']);
        $downloader->method('getVersions')->willReturn(['splits' => []]);
        $downloader->method('getSymfonyPacks')->willReturn(['symfony/serializer-pack']);

        $flex = $this->mockFlexCustom(new BufferIO(), $this->mockComposer($this->mockLocker(), $this->mockRootPackage()), $this->createStub(Configurator::class), $downloader, $this->mockLock());

        $input = new ArgvInput(['composer', $command, 'serializer']);
        $input->bind(new InputDefinition([new InputArgument('command'), new InputArgument('packages', InputArgument::IS_ARRAY)]));

        $listener = Flex::getSubscribedEvents()[PluginEvents::PRE_COMMAND_RUN];
        $flex->$listener(new PreCommandRunEvent(PluginEvents::PRE_COMMAND_RUN, $input, $command));

        $this->assertSame($expectedPackages, $input->getArgument('packages'));
    }

    public static function provideCommandsResolvingPackageAliases(): iterable
    {
        yield 'require' => ['require', ['symfony/serializer-pack:*']];
        yield 'remove' => ['remove', ['symfony/serializer-pack']];
        yield 'other command' => ['show', ['serializer']];
    }

    public function testContribRecipeNotApprovedIsRemovedFromLock()
    {
        $data = [
            'manifests' => [
                'contrib/package' => [
                    'manifest' => [
                        'bundles' => [
                            'Contrib\\Package\\ContribBundle' => ['all'],
                        ],
                    ],
                    'origin' => 'contrib/package:1.0@github.com/symfony/recipes-contrib:main',
                    'is_contrib' => true,
                ],
            ],
            'locks' => [
                'contrib/package' => [
                    'recipe' => [
                        'repo' => 'github.com/symfony/recipes-contrib',
                        'version' => '1.0',
                    ],
                    'version' => '1.0.0',
                ],
            ],
        ];

        // Non-interactive mode with allow-contrib disabled (BufferIO is non-interactive by default)
        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);

        $package = new Package('contrib/package', '1.0.0', '1.0.0');
        $rootPackage = $this->mockRootPackage([]); // no allow-contrib

        $downloader = $this->mockDownloader($data);
        $configurator = $this->getMockBuilder(Configurator::class)->disableOriginalConstructor()->getMock();
        // Recipe should NOT be installed
        $configurator->expects($this->never())->method('install');

        $lock = new Lock('php://memory');
        $composer = $this->mockComposer($this->mockLocker(), $rootPackage);
        $flex = $this->mockFlexCustom($io, $composer, $configurator, $downloader, $lock);

        $flex->record($this->mockPackageEvent($package));
        $flex->install($this->mockFlexEvent());
        $this->assertSame(['version' => '1.0.0'], $lock->get('contrib/package'));

        // Verify the warning message was displayed
        $output = $io->getOutput();
        $this->assertStringContainsString('IGNORING', $output);
        $this->assertStringContainsString('contrib/package', $output);
    }

    #[DataProvider('getPackagesForAutoDiscovery')]
    public function testBundlesAutoDiscovery(Package $package, array $expectedManifest)
    {
        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);

        $recipe = null;
        if (\count($expectedManifest)) {
            $recipe = new Recipe($package, $package->getName(), 'install', $expectedManifest);
        }

        $devPackages = $package->isDev() ? [['name' => $package->getName()]] : [];

        $rootPackage = $this->mockRootPackage($package->getExtra());
        $flex = $this->mockFlex($io, $rootPackage, $recipe, [], ['packages-dev' => $devPackages]);
        $flex->record($this->mockPackageEvent($package));
        $flex->install($this->mockFlexEvent());
    }

    public static function getPackagesForAutoDiscovery(): array
    {
        $return = [];

        $versions = ['1.0', '2.0-dev'];
        $packages = self::getTestPackages();

        foreach ($packages as $name => $info) {
            foreach ($versions as $version) {
                $package = new Package($name, $version, $version);
                $package->setAutoload($info['autoload']);
                if (isset($info['type'])) {
                    $package->setType($info['type']);
                }

                if (!$info['bundles']) {
                    $return[] = [$package, []];

                    continue;
                }

                $expectedManifest = [
                    'origin' => \sprintf('%s:%s@auto-generated recipe', $package->getName(),
                        $package->getPrettyVersion()),
                    'manifest' => ['bundles' => []],
                ];

                $envs = $package->isDev() ? ['dev', 'test'] : ['all'];
                foreach ($info['bundles'] as $bundle) {
                    $expectedManifest['manifest']['bundles'][$bundle] = $envs;
                }

                $return[] = [$package, $expectedManifest];
            }
        }

        return $return;
    }

    public function testRecipeLockVersionForDevBranch()
    {
        $io = new BufferIO();
        $root = $this->mockRootPackage(['symfony' => ['endpoint' => ['https://example.com/index.json']]]);
        $composer = $this->mockComposer($this->mockLocker(), $root, Factory::createConfig($io));
        $http = $this->createStub(HttpDownloader::class);
        $http->method('add')->willReturnCallback(static function ($url) {
            $body = match ($url) {
                'https://example.com/index.json' => [
                    'recipes' => ['acme/bundle' => ['1.0']],
                    'branch' => 'main',
                    '_links' => ['recipe_template' => 'https://example.com/recipe.json', 'repository' => 'acme/recipes', 'origin_template' => '{package}:{version}@acme/recipes:main'],
                ],
                'https://example.com/recipe.json' => ['manifests' => ['acme/bundle' => ['ref' => 'abc123', 'manifest' => []]]],
            };

            return \React\Promise\resolve(new ComposerResponse(['url' => $url], 200, [], json_encode($body)));
        });
        $downloader = new Downloader($composer, $io, $http);
        $package = new Package('acme/bundle', 'dev-patch-1', 'dev-patch-1');

        $recipes = $downloader->getRecipes([new InstallOperation($package)]);
        $this->assertSame('dev-patch-1', $recipes['locks']['acme/bundle']['version']);
        $this->assertSame('1.0', $recipes['locks']['acme/bundle']['recipe']['version']);

        $package->setExtra(['branch-alias' => ['dev-patch-1' => '1.2.x-dev']]);
        $recipes = $downloader->getRecipes([new InstallOperation($package)]);
        $this->assertSame('1.2', $recipes['locks']['acme/bundle']['version']);
    }

    public function testFetchRecipesOrder()
    {
        $packages = [
            ['name' => 'symfony/console', 'type' => 'library'],
            ['name' => 'symfony/flex', 'type' => 'composer-plugin'],
            ['name' => 'symfony/framework-bundle', 'type' => 'library'],
            ['name' => 'symfony/webapp-meta', 'type' => 'metapackage'],
            ['name' => 'symfony/webapp-pack', 'type' => 'symfony-pack'],
        ];

        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);
        $rootPackage = $this->mockRootPackage();

        $flex = $this->mockFlex($io, $rootPackage, null, [
            'manifests' => array_reduce($packages, static function (array $manifests, array $packageInfo) {
                $manifests[$packageInfo['name']] = ['manifest' => []];

                return $manifests;
            }, []),
        ]);

        $recipes = $flex->fetchRecipes(array_map(static function (array $packageInfo) {
            $package = new Package($packageInfo['name'], '1.0.0', '1.0.0');
            $package->setType($packageInfo['type']);

            return new InstallOperation($package);
        }, $packages), true);

        $this->assertSame([
            'symfony/flex',
            'symfony/webapp-pack',
            'symfony/webapp-meta',
            'symfony/framework-bundle',
            'symfony/console',
        ], array_keys($recipes));
    }

    public function testFetchRecipesWithConflicts()
    {
        $originalRecipes = [
            'locks' => [
                'doctrine/annotations' => [
                    'version' => '1.13',
                    'recipe' => [
                        'version' => '1.0',
                    ],
                ],
                'doctrine/doctrine-bundle' => [
                    'version' => '2.5',
                    'recipe' => [
                        'version' => '2.4',
                    ],
                ],
            ],
            'manifests' => [
                'doctrine/annotations' => [
                    'version' => '1.0',
                    'manifest' => [],
                ],
                'doctrine/doctrine-bundle' => [
                    'version' => '2.4',
                    'manifest' => [
                        'conflict' => [
                            'symfony/framework-bundle' => '<5.3',
                        ],
                    ],
                ],
            ],
        ];
        $oldRecipes = [
            'locks' => [
                'doctrine/doctrine-bundle' => [
                    // 2.5 is still being installed, but 2.3 recipe used
                    'version' => '2.5',
                    'recipe' => [
                        'version' => '2.3',
                    ],
                ],
            ],
            'manifests' => [
                'doctrine/doctrine-bundle' => [
                    'version' => '2.3',
                    'manifest' => [],
                ],
            ],
        ];

        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);
        $rootPackage = $this->mockRootPackage();

        $downloader = $this->getMockBuilder(Downloader::class)->disableOriginalConstructor()->getMock();
        $downloader->expects($this->exactly(2))
            ->method('getRecipes')
            ->willReturnOnConsecutiveCalls($originalRecipes, $oldRecipes);
        $downloader->expects($this->any())->method('isEnabled')->willReturn(true);
        $downloader->expects($this->once())->method('removeRecipeFromIndex')->with('doctrine/doctrine-bundle', '2.4');

        $locker = $this->createStub(Locker::class);
        $lockedRepository = $this->getMockBuilder(
            // LockArrayRepository does not exist on composer 1.0.2 fallback to RepositoryInterface
            class_exists(LockArrayRepository::class) ? LockArrayRepository::class : RepositoryInterface::class
        )->disableOriginalConstructor()->getMock();
        // make the conflicted package show up
        $locker
            ->method('getLockedRepository')
            ->willReturn($lockedRepository);
        $lockedRepository->expects($this->once())
            ->method('findPackage')
            ->with('symfony/framework-bundle', '<5.3')
            ->willReturn(new Package('symfony/framework-bundle', '5.2.0', '5.2.0'));
        $composer = $this->mockComposer($locker, $rootPackage);
        $configurator = $this->mockConfigurator();
        $lock = $this->mockLock();
        $flex = $this->mockFlexCustom($io, $composer, $configurator, $downloader, $lock);

        $operations = [];
        foreach ($originalRecipes['manifests'] as $name => $recipeData) {
            $package = new Package($name, $recipeData['version'], $recipeData['version']);

            $operations[] = new InstallOperation($package);
        }
        $recipes = $flex->fetchRecipes($operations, true);

        $this->assertSame([
            'doctrine/annotations',
            'doctrine/doctrine-bundle',
        ], array_keys($recipes));
        $this->assertSame('2.3', $recipes['doctrine/doctrine-bundle']->getVersion());
    }

    public function testInstallWithSymfonyAllowContribEnvVar()
    {
        $data = [
            'manifests' => [
                'dummy/contrib-package' => [
                    'manifest' => [
                        'bundles' => [
                            'Dummy\\ContribBundle\\ContribBundle' => ['all'],
                        ],
                    ],
                    'origin' => 'dummy/contrib-package:1.0@github.com/symfony/recipes-contrib:main',
                    'is_contrib' => true,
                ],
            ],
            'locks' => [
                'dummy/contrib-package' => [
                    'recipe' => [],
                    'version' => '1.0',
                ],
            ],
        ];

        $package = new Package('dummy/contrib-package', '1.0.0', '1.0.0');

        // SYMFONY_ALLOW_CONTRIB=1 should install contrib recipes even without config
        putenv('SYMFONY_ALLOW_CONTRIB=1');
        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);
        $recipe = new Recipe($package, 'dummy/contrib-package', 'install', $data['manifests']['dummy/contrib-package'], $data['locks']['dummy/contrib-package']);
        $rootPackage = $this->mockRootPackage(['symfony' => []]);
        $flex = $this->mockFlex($io, $rootPackage, $recipe, $data);
        $flex->record($this->mockPackageEvent($package));
        $flex->install($this->mockFlexEvent());

        $output = $io->getOutput();
        $this->assertStringContainsString('Configuring dummy/contrib-package', $output);
        $this->assertStringNotContainsString('IGNORING', $output);

        // SYMFONY_ALLOW_CONTRIB=0 should skip contrib recipes even with config allow-contrib=true
        putenv('SYMFONY_ALLOW_CONTRIB=0');
        $io = new BufferIO('', OutputInterface::VERBOSITY_NORMAL);
        $recipe = new Recipe($package, 'dummy/contrib-package', 'install', $data['manifests']['dummy/contrib-package'], $data['locks']['dummy/contrib-package']);
        $rootPackage = $this->mockRootPackage(['symfony' => ['allow-contrib' => true]]);
        // For this test, we expect the recipe NOT to be installed, so pass null as recipe to configurator
        $flex = $this->mockFlex($io, $rootPackage, null, $data);
        $flex->record($this->mockPackageEvent($package));
        $flex->install($this->mockFlexEvent());

        $output = $io->getOutput();
        $this->assertStringContainsString('IGNORING', $output);
        $this->assertStringNotContainsString('Configuring dummy/contrib-package', $output);

        // Cleanup
        putenv('SYMFONY_ALLOW_CONTRIB');
    }

    public function testInstallWithPackageJsonToSynchronizeSkipped()
    {
        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);
        $rootPackage = $this->mockRootPackage([
            'symfony/flex' => ['synchronize_package_json' => false],
        ]);

        $flex = $this->mockFlex($io, $rootPackage);
        $flex->install($this->mockFlexEvent());

        $this->assertStringContainsString(
            'Skip synchronizing package.json with PHP packages',
            $io->getOutput(),
        );
    }

    #[DataProvider('getDataForTestInstallWithoutPackageJsonToSynchronizeSkipped')]
    public function testInstallWithoutPackageJsonToSynchronizeSkipped(array $extra)
    {
        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);
        $rootPackage = $this->mockRootPackage($extra);

        $flex = $this->mockFlex($io, $rootPackage);
        $flex->install($this->mockFlexEvent());

        $this->assertStringNotContainsString(
            'Skip synchronizing package.json with PHP packages',
            $io->getOutput(),
        );
    }

    public static function getDataForTestInstallWithoutPackageJsonToSynchronizeSkipped(): array
    {
        return [
            'default_behavior' => [[]],
            'with_config_explicitly_set' => [['symfony/flex' => ['synchronize_package_json' => true]]],
        ];
    }

    #[DataProvider('getDataForTestRecordUninstalledImportMapEntryNames')]
    public function testRecordUninstalledImportMapEntryNames(bool $isDevMode, array $devPackages, array $expectedEntryNames)
    {
        $config = $this->createStub(Config::class);
        $config->method('get')->willReturn(__DIR__.'/Fixtures/packageJson/vendor');
        $composer = $this->mockComposer($this->mockLocker(['packages-dev' => $devPackages]), $this->mockRootPackage(), $config);
        $flex = $this->mockFlexCustom(new BufferIO(), $composer, $this->createStub(Configurator::class), $this->createStub(Downloader::class), $this->mockLock());

        $package = new CompletePackage('symfony/new-package', '1.0.0.0', '1.0.0');
        $package->setKeywords(['symfony-ux']);
        $event = $this->createStub(PackageEvent::class);
        $event->method('getOperation')->willReturn(new UninstallOperation($package));
        $event->method('isDevMode')->willReturn($isDevMode);
        $event->method('getComposer')->willReturn($composer);

        $flex->recordUninstalledImportMapEntryNames($event);

        $this->assertSame($expectedEntryNames, \Closure::bind(static fn () => $flex->uninstalledImportMapEntryNames, null, Flex::class)());
    }

    public static function getDataForTestRecordUninstalledImportMapEntryNames(): iterable
    {
        $entryNames = ['@hotcake/foo', '@symfony/new-package', '@symfony/new-package/entry.js', '@symfony/new-package/entry2.js'];

        yield 'dev mode' => [true, [['name' => 'symfony/new-package']], $entryNames];
        yield 'no-dev mode with a non-dev package' => [false, [], $entryNames];
        yield 'no-dev mode with a dev package' => [false, [['name' => 'symfony/new-package']], []];
    }

    public static function getTestPackages(): array
    {
        return [
            'symfony/debug-bundle' => [
                'autoload' => ['psr-4' => ['Symfony\\Bundle\\DebugBundle\\' => '']],
                'bundles' => ['Symfony\\Bundle\\DebugBundle\\DebugBundle'],
            ],
            'symfony/dummy' => [
                'autoload' => ['psr-4' => ['Symfony\\Bundle\\FirstDummyBundle\\' => 'FirstDummyBundle/', 'Symfony\\Bundle\\SecondDummyBundle\\' => 'SecondDummyBundle/']],
                'bundles' => ['Symfony\\Bundle\\FirstDummyBundle\\FirstDummyBundle', 'Symfony\\Bundle\\SecondDummyBundle\\SecondDummyBundle'],
            ],
            'doctrine/doctrine-cache-bundle' => [
                'autoload' => ['psr-4' => ['Doctrine\\Bundle\\DoctrineCacheBundle\\' => '']],
                'bundles' => ['Doctrine\\Bundle\\DoctrineCacheBundle\\DoctrineCacheBundle'],
            ],
            'eightpoints/guzzle-bundle' => [
                'autoload' => ['psr-0' => ['EightPoints\\Bundle\\GuzzleBundle' => '']],
                'bundles' => ['EightPoints\\Bundle\\GuzzleBundle\\GuzzleBundle'],
            ],
            'easycorp/easy-security-bundle' => [
                'autoload' => ['psr-4' => ['EasyCorp\\Bundle\\EasySecurityBundle\\' => '']],
                'bundles' => ['EasyCorp\\Bundle\\EasySecurityBundle\\EasySecurityBundle'],
            ],
            'symfony-cmf/routing-bundle' => [
                'autoload' => ['psr-4' => ['Symfony\\Cmf\\Bundle\\RoutingBundle\\' => '']],
                'bundles' => ['Symfony\\Cmf\\Bundle\\RoutingBundle\\CmfRoutingBundle'],
            ],
            'easycorp/easy-deploy-bundle' => [
                'autoload' => ['psr-4' => ['EasyCorp\\Bundle\\EasyDeployBundle\\' => ['src', 'tests']]],
                'bundles' => ['EasyCorp\\Bundle\\EasyDeployBundle\\EasyDeployBundle'],
            ],
            'web-token/jwt-bundle' => [
                'autoload' => ['psr-4' => ['Jose\\Bundle\\JoseFramework\\' => ['']]],
                'bundles' => ['Jose\\Bundle\\JoseFramework\\JoseFrameworkBundle'],
            ],
            'sylius/shop-api-plugin' => [
                'autoload' => ['psr-4' => ['Sylius\\ShopApiPlugin\\' => 'src/']],
                'bundles' => ['Sylius\\ShopApiPlugin\\ShopApiPlugin'],
                'type' => 'sylius-plugin',
            ],
            'dunglas/sylius-acme-plugin' => [
                'autoload' => ['psr-4' => ['Dunglas\\SyliusAcmePlugin\\' => 'src/']],
                'bundles' => ['Dunglas\\SyliusAcmePlugin\\DunglasSyliusAcmePlugin'],
                'type' => 'sylius-plugin',
            ],
            'composer/ca-bundle' => [
                'autoload' => ['psr-4' => ['Composer\\CaBundle\\' => ['src/']]],
                'bundles' => [],
            ],
            'symfony/nouse-bundle' => [
                'autoload' => ['psr-4' => ['Symfony\\Bundle\\NouseBundle\\' => '']],
                'bundles' => ['Symfony\\Bundle\\NouseBundle\\NouseBundle'],
            ],
            'acme/intermediate-bundle' => [
                'autoload' => ['psr-4' => ['Acme\\IntermediateBundle\\' => 'src/']],
                'bundles' => ['Acme\\IntermediateBundle\\AcmeIntermediateBundle'],
                'type' => 'symfony-bundle',
            ],
            'acme/intermediate-library' => [
                'autoload' => ['psr-4' => ['Acme\\IntermediateLibrary\\' => 'src/']],
                'bundles' => [],
            ],
        ];
    }

    private function mockPackageEvent(Package $package): PackageEvent
    {
        $event = $this->createStub(PackageEvent::class);
        $event->method('getOperation')->willReturn(new InstallOperation($package));
        $event->method('isDevMode')->willReturn(true);

        return $event;
    }

    private function mockConfigurator(?Recipe $recipe = null): Configurator
    {
        if ($recipe) {
            $configurator = $this->getMockBuilder(Configurator::class)->disableOriginalConstructor()->getMock();
            $configurator->expects($this->once())->method('install')->with($this->equalTo($recipe));

            return $configurator;
        }

        return $this->createStub(Configurator::class);
    }

    private function mockDownloader(array $recipes = []): Downloader
    {
        $downloader = $this->getMockBuilder(Downloader::class)->disableOriginalConstructor()->getMock();

        $downloader->expects($this->once())->method('getRecipes')->willReturn($recipes);
        $downloader->expects($this->any())->method('isEnabled')->willReturn(true);

        return $downloader;
    }

    private function mockLocker(array $lockData = []): Locker
    {
        $locker = $this->createStub(Locker::class);

        $lockData = array_merge(['content-hash' => 'random', 'packages-dev' => []], $lockData);
        $locker->method('getLockData')->willReturn($lockData);

        return $locker;
    }

    private function mockComposer(Locker $locker, RootPackageInterface $package, ?Config $config = null): Composer
    {
        if (null === $config) {
            $config = $this->createStub(Config::class);
            $config->method('get')->willReturn(__DIR__.'/Fixtures/vendor');
        }

        $composer = new Composer();
        $composer->setConfig($config);
        $composer->setLocker($locker);
        $composer->setPackage($package);
        $composer->setInstallationManager($this->createStub(InstallationManager::class));

        $loop = new Loop(new HttpDownloader(new BufferIO('', OutputInterface::VERBOSITY_VERBOSE), $config));
        $composer->setLoop($loop);

        return $composer;
    }

    private function mockRootPackage(array $extraData = []): RootPackageInterface
    {
        $package = $this->createStub(RootPackageInterface::class);

        $package->method('getExtra')->willReturn($extraData);

        return $package;
    }

    private function mockLock(): Lock
    {
        $lock = $this->createStub(Lock::class);
        $lock->method('has')->willReturn(false);

        return $lock;
    }

    private function mockFlexEvent(): Event
    {
        $event = $this->createStub(Event::class);
        $event->method('getName')->willReturn(ScriptEvents::POST_UPDATE_CMD);

        return $event;
    }

    private function mockManager(): RepositoryManager
    {
        $manager = $this->getMockBuilder(RepositoryManager::class)->disableOriginalConstructor()->getMock();

        $localRepo = $this->getMockBuilder(WritableRepositoryInterface::class)->disableOriginalConstructor()->getMock();
        $manager->expects($this->once())->method('getLocalRepository')->willReturn($localRepo);

        return $manager;
    }

    private function mockFlexCustom(BufferIO $io, Composer $composer, Configurator $configurator, Downloader $downloader, Lock $lock): Flex
    {
        return \Closure::bind(static function () use ($composer, $io, $configurator, $downloader, $lock) {
            $flex = new Flex();
            $flex->composer = $composer;
            $flex->config = $composer->getConfig();
            $flex->io = $io;
            $flex->configurator = $configurator;
            $flex->downloader = $downloader;
            $flex->options = new Options(['config-dir' => 'config', 'var-dir' => 'var', 'root-dir' => '.']);
            $flex->lock = $lock;

            return $flex;
        }, null, Flex::class)->__invoke();
    }

    private function mockFlex(BufferIO $io, RootPackageInterface $package, ?Recipe $recipe = null, array $recipes = [], array $lockerData = []): Flex
    {
        $composer = $this->mockComposer($this->mockLocker($lockerData), $package);

        $configurator = $this->mockConfigurator($recipe);
        $downloader = $this->mockDownloader($recipes);
        $lock = $this->mockLock();

        return $this->mockFlexCustom($io, $composer, $configurator, $downloader, $lock);
    }

    public function testUpdateComposerLockKeepsEmptyObjects()
    {
        $lock = "{\n    \"content-hash\": \"%s\",\n    \"stability-flags\": {},\n    \"platform\": {},\n    \"platform-dev\": {}\n}\n";

        @mkdir(FLEX_TEST_DIR);
        file_put_contents(FLEX_TEST_DIR.'/composer.json', "{}\n");
        file_put_contents(FLEX_TEST_DIR.'/composer.lock', \sprintf($lock, 'outdated'));

        $originalEnvComposer = $_SERVER['COMPOSER'] ?? null;
        $_SERVER['COMPOSER'] = FLEX_TEST_DIR.'/composer.json';
        // composer 2.1 and lower support
        putenv('COMPOSER='.FLEX_TEST_DIR.'/composer.json');

        $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);
        $composer = $this->mockComposer($this->mockLocker(), $this->mockRootPackage());
        $flex = $this->mockFlexCustom($io, $composer, $this->mockConfigurator(), $this->createStub(Downloader::class), $this->mockLock());

        \Closure::bind(static function () use ($flex) {
            $flex->updateComposerLock();
        }, null, Flex::class)();

        $this->assertSame(\sprintf($lock, Locker::getContentHash("{}\n")), file_get_contents(FLEX_TEST_DIR.'/composer.lock'));

        if ($originalEnvComposer) {
            $_SERVER['COMPOSER'] = $originalEnvComposer;
        } else {
            unset($_SERVER['COMPOSER']);
        }
        // composer 2.1 and lower support
        putenv('COMPOSER='.$originalEnvComposer);
        @unlink(FLEX_TEST_DIR.'/composer.json');
        @unlink(FLEX_TEST_DIR.'/composer.lock');
    }
}
