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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Flex\Config\YamlToPhpConverter;

class YamlToPhpConverterTest extends TestCase
{
    private const FIXTURES_DIR = __DIR__.'/../Fixtures/config-format';

    #[DataProvider('provideFixtures')]
    public function testConvertFixtures(string $yamlFile, string $type)
    {
        $php = (new YamlToPhpConverter())->convert(file_get_contents($yamlFile), $type);

        $this->assertSame(file_get_contents(substr($yamlFile, 0, -\strlen('.yaml')).'.php'), $php);
    }

    public static function provideFixtures(): iterable
    {
        foreach (glob(self::FIXTURES_DIR.'/*.yaml') as $file) {
            $type = str_starts_with(basename($file), 'routes') ? YamlToPhpConverter::TYPE_ROUTES : YamlToPhpConverter::TYPE_CONTAINER;

            yield basename($file) => [$file, $type];
        }
    }

    public function testConvertEmptyFile()
    {
        $this->assertSame(<<<'PHP'
            <?php

            // nothing to configure yet

            namespace Symfony\Component\DependencyInjection\Loader\Configurator;

            return App::config([]);

            PHP,
            (new YamlToPhpConverter())->convert("# nothing to configure yet\n", YamlToPhpConverter::TYPE_CONTAINER)
        );
    }

    public function testEmptySectionsBecomeArrays()
    {
        $php = (new YamlToPhpConverter())->convert(<<<'YAML'
            framework: ~
            when@dev:
                twig:
                debug:
                    enabled: ~
            YAML,
            YamlToPhpConverter::TYPE_CONTAINER
        );

        $this->assertStringContainsString(<<<'PHP'
            return App::config([
                'framework' => [],
                'when@dev' => [
                    'twig' => [],
                    'debug' => [
                        'enabled' => null,
                    ],
                ],
            ]);
            PHP,
            $php
        );
    }

    public function testRouteSectionsAreKeptAsIs()
    {
        $php = (new YamlToPhpConverter())->convert("index:\n    path: /\n    defaults: ~\n", YamlToPhpConverter::TYPE_ROUTES);

        $this->assertStringContainsString("namespace Symfony\Component\Routing\Loader\Configurator;\n\nreturn Routes::config([", $php);
        $this->assertStringContainsString("'defaults' => null,", $php);
    }

    #[DataProvider('provideUnconvertibleYaml')]
    public function testUnconvertibleYamlReturnsNull(string $yaml, string $type = YamlToPhpConverter::TYPE_CONTAINER)
    {
        $this->assertNull((new YamlToPhpConverter())->convert($yaml, $type));
    }

    public static function provideUnconvertibleYaml(): iterable
    {
        yield 'invalid YAML' => ["foo: [bar\n"];
        yield 'scalar document' => ['just a string'];
        yield 'inline service' => ["services:\n    App\\Foo:\n        arguments: [!service { class: App\\Bar }]\n"];
        yield 'closure' => ["services:\n    App\\Foo:\n        arguments: [!closure '@app.bar']\n"];
        yield 'unknown tag' => ["foo: !custom bar\n"];
        yield 'PHP object' => ["foo: !php/object 'O:8:\"stdClass\":0:{}'\n"];
        yield 'constant as a key' => ["foo:\n    !php/const App\\Foo::BAR: baz\n"];
        yield 'invalid constant name' => ["foo: !php/const 'App\\Foo::bar()'\n"];
        yield 'tag inside a quoted string' => ["foo: 'see !php/const PHP_EOL'\n"];
        yield 'unsupported tagged iterator option' => ["foo: !tagged_iterator { tag: app.handler, unknown: true }\n"];
        yield 'deprecated tagged iterator option' => ["foo: !tagged_iterator { tag: app.handler, default_index_method: getKey }\n"];
        yield 'expression in a service locator' => ["foo: !service_locator { bar: '@=service(\"baz\")' }\n"];
        yield 'configurator function in routes' => ["index:\n    path: !abstract foo\n", YamlToPhpConverter::TYPE_ROUTES];
    }

    public function testUnknownTypeIsRejected()
    {
        $this->expectException(\InvalidArgumentException::class);

        (new YamlToPhpConverter())->convert('', 'xml');
    }

    public function testExport()
    {
        $this->assertSame("'App\\Entity'", YamlToPhpConverter::export('App\Entity'));
        $this->assertSame("'it\\'s'", YamlToPhpConverter::export("it's"));
        $this->assertSame('"a\nb"', YamlToPhpConverter::export("a\nb"));
        $this->assertSame("['a', 1, true, null]", YamlToPhpConverter::export(['a', 1, true, null]));
        $this->assertSame("[\n    'key' => 1.5,\n]", YamlToPhpConverter::export(['key' => 1.5]));
    }
}
