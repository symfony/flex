<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Flex\Config;

use Composer\Composer;
use Composer\IO\IOInterface;
use Symfony\Component\Yaml\Yaml;
use Symfony\Flex\Options;

/**
 * Decides in which format configuration files from recipes are written.
 *
 * The format is set with "extra.symfony.config-format" in composer.json:
 * "yaml" (the default) copies files as they are, "php" converts YAML files
 * loaded by the kernel to the array-based PHP format of Symfony 7.4+.
 *
 * @internal
 */
class ConfigFormat
{
    public const YAML = 'yaml';
    public const PHP = 'php';

    private const REQUIRED_PACKAGES = [
        YamlToPhpConverter::TYPE_CONTAINER => 'symfony/dependency-injection',
        YamlToPhpConverter::TYPE_ROUTES => 'symfony/routing',
    ];

    private $composer;
    private $io;
    private $options;
    private $converter;
    private $supportedTypes = [];
    private $yamlLoaded;
    private $warned = [];

    public function __construct(Composer $composer, IOInterface $io, Options $options)
    {
        $this->composer = $composer;
        $this->io = $io;
        $this->options = $options;
    }

    public function isPhp(): bool
    {
        return self::PHP === $this->options->getConfigFormat();
    }

    /**
     * Converts a file from a recipe to the configured format when applicable.
     *
     * @param string $path    The path of the file, relative to $rootDir
     * @param string $rootDir The project directory, used to detect existing YAML files
     * @param bool   $warn    Whether to tell the user why a file is kept in YAML
     *
     * @return array{string, string}|null The new path and contents, or null to keep the file as is
     */
    public function convertRecipeFile(string $path, string $contents, string $rootDir, bool $warn = true): ?array
    {
        if (!$this->isPhp() || null === $type = $this->getConfigType($path)) {
            return null;
        }

        if (is_file(rtrim($rootDir, '/').'/'.$path)) {
            // the project already uses YAML for this file, writing a PHP one too would load the configuration twice
            return null;
        }

        if (!$this->supportsType($type)) {
            $warn && $this->warnOnce($type, \sprintf('Keeping YAML config files from recipes: the PHP format requires "%s" 7.4 or higher.', self::REQUIRED_PACKAGES[$type]));

            return null;
        }

        if (!$this->loadYamlComponent()) {
            $warn && $this->warnOnce('yaml', 'Keeping YAML config files from recipes: converting them to PHP requires the "symfony/yaml" package.');

            return null;
        }

        $this->converter ??= new YamlToPhpConverter();
        if (null === $php = $this->converter->convert($contents, $type)) {
            $warn && $this->io->writeError(\sprintf('    <warning>Keeping "%s" in YAML format as it uses features that cannot be converted to PHP.</warning>', $path));

            return null;
        }

        return [substr($path, 0, -\strlen('.yaml')).'.php', $php];
    }

    /**
     * Only files loaded by the kernel are converted: other YAML files in the
     * config directory (Doctrine mappings, validation rules...) are kept.
     */
    private function getConfigType(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        if (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        $configDir = trim($this->options->expandTargetDir('%CONFIG_DIR%'), '/');
        if (!str_starts_with($path, $configDir.'/') || !str_ends_with($path, '.yaml')) {
            return null;
        }

        $path = substr($path, \strlen($configDir) + 1);

        if ('routes.yaml' === $path || str_starts_with($path, 'routes/')) {
            return YamlToPhpConverter::TYPE_ROUTES;
        }

        if (str_starts_with($path, 'packages/') || preg_match('{^services(?:_[^/]+)?\.yaml$}', $path)) {
            return YamlToPhpConverter::TYPE_CONTAINER;
        }

        return null;
    }

    private function supportsType(string $type): bool
    {
        if (isset($this->supportedTypes[$type])) {
            return $this->supportedTypes[$type];
        }

        $package = $this->composer->getRepositoryManager()->getLocalRepository()->findPackage(self::REQUIRED_PACKAGES[$type], '*');

        return $this->supportedTypes[$type] = null !== $package && version_compare($package->getVersion(), '7.4.0.0-dev', '>=');
    }

    /**
     * Flex has no dependencies, so the component is loaded from the project when needed.
     */
    private function loadYamlComponent(): bool
    {
        if (null !== $this->yamlLoaded) {
            return $this->yamlLoaded;
        }

        if (class_exists(Yaml::class)) {
            return $this->yamlLoaded = true;
        }

        $dir = $this->composer->getConfig()->get('vendor-dir').'/symfony/yaml';
        if (!is_file($dir.'/Yaml.php')) {
            return $this->yamlLoaded = false;
        }

        $prefix = 'Symfony\\Component\\Yaml\\';
        spl_autoload_register(static function (string $class) use ($prefix, $dir): void {
            if (str_starts_with($class, $prefix) && is_file($file = $dir.'/'.strtr(substr($class, \strlen($prefix)), '\\', '/').'.php')) {
                require $file;
            }
        });

        return $this->yamlLoaded = class_exists(Yaml::class);
    }

    private function warnOnce(string $key, string $message): void
    {
        if (isset($this->warned[$key])) {
            return;
        }

        $this->warned[$key] = true;
        $this->io->writeError('    <warning>'.$message.'</warning>');
    }
}
