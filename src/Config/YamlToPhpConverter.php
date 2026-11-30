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

use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

/**
 * Converts YAML configuration files to the array-based PHP format
 * introduced in Symfony 7.4 (App::config() and Routes::config()).
 *
 * Since Symfony feeds these arrays to the same code that processes parsed YAML
 * files, the conversion is a structural one: values are kept as they are and
 * only YAML tags are mapped to their PHP counterparts. Whenever a file uses a
 * construct that cannot be converted safely, null is returned so the caller
 * can keep the YAML file.
 *
 * Comments are kept next to the values they document, and commented-out
 * configuration is converted to commented-out PHP code when possible.
 *
 * Requires the symfony/yaml component to be loadable.
 *
 * @internal
 */
final class YamlToPhpConverter
{
    public const TYPE_CONTAINER = 'container';
    public const TYPE_ROUTES = 'routes';

    private const TAG_PREFIX = 'flex_php_';
    private const IDENTIFIER = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*';

    private const MAX_FRAGMENT_DEPTH = 3;

    /**
     * @var array<string, true> Configurator functions used by the file being converted
     */
    private $usedFunctions = [];

    /**
     * @var YamlComments|null
     */
    private $comments;

    private $depth = 0;

    public function convert(string $yaml, string $type): ?string
    {
        if (self::TYPE_CONTAINER === $type) {
            $namespace = 'Symfony\Component\DependencyInjection\Loader\Configurator';
            $class = 'App';
        } elseif (self::TYPE_ROUTES === $type) {
            $namespace = 'Symfony\Component\Routing\Loader\Configurator';
            $class = 'Routes';
        } else {
            throw new \InvalidArgumentException(\sprintf('Unknown configuration type "%s".', $type));
        }

        $this->usedFunctions = [];

        try {
            $data = $this->parse($yaml);
            if (!\is_array($data)) {
                return null;
            }

            if (self::TYPE_CONTAINER === $type) {
                $data = $this->normalizeEmptySections($data);
            }

            $this->comments = (new YamlCommentScanner())->scan($yaml);
            $header = $this->extractHeader($data);
            $code = $this->dump($data, 1, false, []);
        } catch (\Throwable) {
            return null;
        } finally {
            $this->comments = null;
        }

        if ($this->usedFunctions && self::TYPE_ROUTES === $type) {
            // configurator functions only exist for the container
            return null;
        }

        return "<?php\n\n".($header ? $header."\n" : '')
            ."namespace {$namespace};\n\n"
            ."return {$class}::config({$code});\n";
    }

    private function parse(string $yaml): mixed
    {
        // "!php/const" and "!php/enum" are evaluated by the parser, turn them into custom tags to keep them verbatim
        return Yaml::parse(
            preg_replace('~(?<=^|[\s\[{,])!php/(const|enum)(?=[ \t])~m', '!'.self::TAG_PREFIX.'$1', $yaml),
            Yaml::PARSE_CUSTOM_TAGS | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE
        ) ?? [];
    }

    /**
     * Moves the comments at the top of the file before the namespace, unless they contain commented-out configuration.
     */
    private function extractHeader(array $data): string
    {
        $property = $data ? 'leading' : 'inner';
        $key = YamlComments::key($data ? [array_key_first($data)] : []);
        $lines = $this->comments->{$property}[$key] ?? [];

        while ($lines && '' === $lines[0]) {
            array_shift($lines);
        }
        while ($lines && '' === end($lines)) {
            array_pop($lines);
        }

        if (!$lines) {
            return '';
        }

        foreach ($lines as $line) {
            if ('' !== $line && self::isCommentedOutConfig($line[1])) {
                return '';
            }
        }

        unset($this->comments->{$property}[$key]);

        return $this->renderComments($lines, 0);
    }

    /**
     * The YAML loader accepts empty sections (e.g. "parameters:" or "framework: ~"),
     * while the PHP loader requires each of them to be an array.
     */
    private function normalizeEmptySections(array $data, bool $root = true): array
    {
        foreach ($data as $key => $value) {
            if (null === $value) {
                $data[$key] = [];
            } elseif ($root && \is_array($value) && str_starts_with($key, 'when@')) {
                $data[$key] = $this->normalizeEmptySections($value, false);
            } elseif ('services' === $key && \is_array($value) && $value) {
                $data[$key] = $this->preserveServiceDefaults($value);
            }
        }

        return $data;
    }

    /**
     * App::config() enables autowiring and autoconfiguration by default, unlike YAML files.
     */
    private function preserveServiceDefaults(array $services): array
    {
        $defaults = $services['_defaults'] ?? [];
        if (!\is_array($defaults)) {
            throw new UnconvertibleValueException();
        }

        $defaults += ['autowire' => false, 'autoconfigure' => false];

        return \array_key_exists('_defaults', $services) ? array_replace($services, ['_defaults' => $defaults]) : ['_defaults' => $defaults] + $services;
    }

    /**
     * @param list<string|int>|null $path The path of the value in the document, null when it has no comments
     */
    private function dump(mixed $value, int $level, bool $serviceContext, ?array $path = null): string
    {
        if ($value instanceof TaggedValue) {
            return $this->dumpTaggedValue($value, $level, $path);
        }

        if (\is_array($value)) {
            return $this->dumpArray($value, $level, $serviceContext, $path);
        }

        if (\is_string($value)) {
            if (str_contains($value, '!'.self::TAG_PREFIX)) {
                // the tag was renamed inside a quoted string
                throw new UnconvertibleValueException();
            }

            return $serviceContext ? $this->dumpServiceString($value) : self::exportString($value);
        }

        return self::exportScalar($value);
    }

    private function dumpArray(array $array, int $level, bool $serviceContext, ?array $path = null): string
    {
        $closingIndent = str_repeat('    ', $level - 1);

        if (!$array) {
            $inner = null === $path ? null : $this->takeComments('inner', $path);

            return $inner ? "[\n".$this->renderComments($inner, $level).$closingIndent.']' : '[]';
        }

        if (array_is_list($array) && !array_filter($array, static fn ($value) => \is_array($value) || \is_object($value)) && !$this->hasNestedComments($array, $path)) {
            $inline = '['.implode(', ', array_map(fn ($value) => $this->dump($value, $level + 1, $serviceContext), $array)).']';
            if (\strlen($inline) <= 60 && !str_contains($inline, "\n")) {
                return $inline;
            }
        }

        return "[\n".$this->dumpEntries($array, $level, $serviceContext, $path).$closingIndent.']';
    }

    private function dumpEntries(array $array, int $level, bool $serviceContext, ?array $path): string
    {
        $indent = str_repeat('    ', $level);
        $isList = array_is_list($array);
        $code = '';

        foreach ($array as $key => $value) {
            $childPath = null === $path ? null : [...$path, $key];
            if (null !== $childPath && $leading = $this->takeComments('leading', $childPath)) {
                if ('' === $leading[0] && '' === $code) {
                    array_shift($leading);
                }
                $code .= $this->renderComments($leading, $level);
            }

            $code .= $indent;
            if (!$isList) {
                if (\is_string($key) && str_contains($key, '!'.self::TAG_PREFIX)) {
                    throw new UnconvertibleValueException();
                }
                $code .= (\is_int($key) ? $key : self::exportString($key)).' => ';
            }

            $dumped = $this->dump($value, $level + 1, $serviceContext, $childPath);
            $trailing = null === $childPath ? null : $this->takeComments('trailing', $childPath);
            if (null === $trailing) {
                $code .= $dumped.",\n";
            } elseif (str_contains($dumped, "\n")) {
                // comment the line opening the value
                $code .= preg_replace('{\n}', ' '.self::formatComment($trailing)."\n", $dumped, 1).",\n";
            } else {
                $code .= $dumped.', '.self::formatComment($trailing)."\n";
            }

            if (null !== $childPath && $inner = $this->takeComments('inner', $childPath)) {
                // comments after a scalar value
                $code .= $this->renderComments($inner, $level);
            }
        }

        if (null !== $path && $inner = $this->takeComments('inner', $path)) {
            $code .= $this->renderComments($inner, $level);
        }

        return $code;
    }

    private function hasNestedComments(array $array, ?array $path): bool
    {
        if (null === $path || null === $this->comments) {
            return false;
        }

        if (isset($this->comments->inner[YamlComments::key($path)])) {
            return true;
        }

        foreach ($array as $key => $value) {
            if ($this->comments->hasComments([...$path, $key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the comments of a value, and forgets them so they are rendered only once.
     */
    private function takeComments(string $type, array $path): array|string|null
    {
        if (null === $this->comments) {
            return null;
        }

        $key = YamlComments::key($path);
        $comments = $this->comments->{$type}[$key] ?? null;
        unset($this->comments->{$type}[$key]);

        return $comments;
    }

    /**
     * @param list<array{int, string}|''> $lines Comment lines and blank lines
     */
    private function renderComments(array $lines, int $level): string
    {
        $code = '';
        $block = [];
        foreach ($lines as $line) {
            if ('' !== $line) {
                $block[] = $line;
                continue;
            }

            $code .= $this->renderCommentBlock($block, $level)."\n";
            $block = [];
        }

        return $code.$this->renderCommentBlock($block, $level);
    }

    /**
     * Renders consecutive comment lines, converting commented-out configuration to commented-out PHP code.
     *
     * @param list<array{int, string}> $lines
     */
    private function renderCommentBlock(array $lines, int $level): string
    {
        $indent = str_repeat('    ', $level);
        $code = '';

        for ($i = 0, $count = \count($lines); $i < $count; ++$i) {
            $text = $lines[$i][1];

            if (self::isCommentedOutConfig($text)) {
                // the configuration spans the following lines that are more indented, or that are configuration too;
                // columns are counted from the start of the line as "#" are not always aligned
                $runColumn = self::commentColumn($lines[$i]);
                $run = [ltrim($text)];
                for ($j = $i + 1; $j < $count; ++$j) {
                    $next = $lines[$j][1];
                    $column = self::commentColumn($lines[$j]);
                    $isConfig = self::isCommentedOutConfig($next);
                    if ('' === trim($next) || $column < $runColumn || ($column === $runColumn && !$isConfig)) {
                        break;
                    }
                    // text in commented-out configuration is a comment of that configuration
                    $next = ltrim($next);
                    $run[] = str_repeat(' ', $column - $runColumn).($isConfig || '#' === $next[0] ? $next : '# '.$next);
                }

                // convert the longest part of the run that is valid YAML
                for ($length = \count($run); $length > 0; --$length) {
                    if (null !== $fragment = $this->convertFragment(implode("\n", \array_slice($run, 0, $length)), $level)) {
                        $code .= $fragment;
                        $i += $length - 1;
                        continue 2;
                    }
                }
            }

            $code .= $indent.self::formatComment($text)."\n";
        }

        return $code;
    }

    /**
     * @param array{int, string} $line
     */
    private static function commentColumn(array $line): int
    {
        return $line[0] + 1 + \strlen($line[1]) - \strlen(ltrim($line[1]));
    }

    /**
     * Converts commented-out YAML configuration to commented-out PHP entries.
     */
    private function convertFragment(string $yaml, int $level): ?string
    {
        if ($this->depth >= self::MAX_FRAGMENT_DEPTH) {
            return null;
        }

        $converter = new self();
        $converter->depth = $this->depth + 1;

        try {
            $data = $converter->parse($yaml);
            if (!\is_array($data) || !$data) {
                return null;
            }

            $converter->comments = (new YamlCommentScanner())->scan($yaml);
            $code = $converter->dumpEntries($data, $level, false, []);
        } catch (\Throwable) {
            return null;
        }

        $indent = str_repeat('    ', $level);
        $lines = [];
        foreach (explode("\n", rtrim($code, "\n")) as $line) {
            $lines[] = '' === $line ? $indent.'//' : $indent.'// '.substr($line, \strlen($indent));
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Tells whether a comment looks like YAML configuration rather than text.
     */
    private static function isCommentedOutConfig(string $comment): bool
    {
        $comment = trim($comment);
        $key = '(?:[a-z0-9_.@%-]+|\'(?:[^\']|\'\')+\'|"[^"]+"|[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z0-9_]+)+\\\\?)';
        // values made of several unquoted words are more likely to be text
        $value = '(?:[\'"\[{|>!&*~].*|[^\s#]+(?:\s+#.*)?)';

        return (bool) preg_match('/^(?:-\s+)?'.$key.'\s*:(?:\s+'.$value.')?$/', $comment)
            || (bool) preg_match('/^-(?:\s+'.$value.')?$/', $comment);
    }

    private static function formatComment(string $comment): string
    {
        // a closing PHP tag ends the PHP code, even in a single-line comment
        return rtrim('// '.str_replace('?>', '? >', trim($comment)));
    }

    private function dumpTaggedValue(TaggedValue $tagged, int $level, ?array $path): string
    {
        $tag = $tagged->getTag();
        $value = $tagged->getValue();

        switch ($tag) {
            case self::TAG_PREFIX.'const':
                if (\is_string($value) && preg_match('{^\\\\?('.self::IDENTIFIER.'(?:\\\\'.self::IDENTIFIER.')*(?:::'.self::IDENTIFIER.')?)$}', $value, $m)) {
                    return '\\'.$m[1];
                }
                break;

            case self::TAG_PREFIX.'enum':
                if (\is_string($value) && preg_match('{^\\\\?('.self::IDENTIFIER.'(?:\\\\'.self::IDENTIFIER.')*)(::'.self::IDENTIFIER.'(?:->value)?)?$}', $value, $m)) {
                    return '\\'.$m[1].($m[2] ?? '::cases()');
                }
                break;

            case 'abstract':
                if (\is_string($value)) {
                    return $this->call('abstract_arg', self::exportString($value));
                }
                break;

            case 'iterator':
                if (\is_array($value) && array_is_list($value)) {
                    return $this->call('iterator', $this->dumpArray($value, $level, true, $path));
                }
                break;

            case 'service_locator':
                if (\is_array($value)) {
                    return $this->call('service_locator', $this->dumpArray($value, $level, true, $path));
                }
                break;

            case 'service_closure':
                if (\is_string($value) && null !== $reference = $this->dumpReference($value, 'service_closure')) {
                    return $reference;
                }
                break;

            case 'tagged':
            case 'tagged_iterator':
            case 'tagged_locator':
                return $this->dumpTaggedServices('tagged_locator' === $tag ? 'tagged_locator' : 'tagged_iterator', $value);
        }

        throw new UnconvertibleValueException();
    }

    private function dumpTaggedServices(string $function, mixed $value): string
    {
        if (\is_string($value) && '' !== $value) {
            return $this->call($function, self::exportString($value));
        }

        if (!\is_array($value) || !\is_string($value['tag'] ?? null) || '' === $value['tag']) {
            throw new UnconvertibleValueException();
        }

        $arguments = [self::exportString($value['tag'])];
        unset($value['tag']);

        // the "default_*_method" options are deprecated since Symfony 8.1 and their
        // arguments changed position, so they cannot be converted portably
        $names = [
            'index_by' => 'indexAttribute',
            'exclude' => 'exclude',
            'exclude_self' => 'excludeSelf',
        ];
        foreach ($value as $key => $argument) {
            if (!isset($names[$key]) || \is_object($argument)) {
                throw new UnconvertibleValueException();
            }
            $arguments[] = $names[$key].': '.(\is_array($argument) ? $this->dumpArray($argument, 1, false) : $this->dump($argument, 1, false));
        }

        return $this->call($function, implode(', ', $arguments));
    }

    /**
     * Mirrors how YamlFileLoader resolves service references, which does not
     * happen for values nested in the objects returned by configurator functions.
     */
    private function dumpServiceString(string $value): string
    {
        if (str_starts_with($value, '@=')) {
            // expressions nested in configurator functions are not resolved by the PHP loader
            throw new UnconvertibleValueException();
        }

        if (str_starts_with($value, '@>')) {
            return $this->dumpReference('@'.substr($value, 2), 'service_closure') ?? throw new UnconvertibleValueException();
        }

        return $this->dumpReference($value, 'service') ?? self::exportString($value);
    }

    private function dumpReference(string $value, string $function): ?string
    {
        if (!str_starts_with($value, '@')) {
            return null;
        }

        if (str_starts_with($value, '@@')) {
            return 'service' === $function ? self::exportString(substr($value, 1)) : null;
        }

        $suffix = '';
        if (str_starts_with($value, '@?')) {
            $value = substr($value, 1);
            $suffix = '->ignoreOnInvalid()';
        } elseif (str_starts_with($value, '@!')) {
            $value = substr($value, 1);
            $suffix = '->ignoreOnUninitialized()';
        }

        return $this->call($function, self::exportString(substr($value, 1))).$suffix;
    }

    private function call(string $function, string $arguments): string
    {
        $this->usedFunctions[$function] = true;

        return $function.'('.$arguments.')';
    }

    /**
     * Exports a plain PHP value (scalars and arrays of scalars) as PHP code.
     */
    public static function export(mixed $value): string
    {
        return (new self())->dump($value, 1, false);
    }

    private static function exportString(string $value): string
    {
        if (!preg_match('{[\x00-\x1f\x7f]}', $value)) {
            // a backslash only needs escaping before another backslash, a quote or the end of the string
            return "'".str_replace("'", "\\'", preg_replace('{\\\\(?=[\\\\\']|$)}', '\\\\\\\\', $value))."'";
        }

        return '"'.preg_replace_callback('{[\x00-\x1f\x7f\\\\"$]}', static fn (array $m) => match ($m[0]) {
            "\n" => '\n',
            "\r" => '\r',
            "\t" => '\t',
            '\\' => '\\\\',
            '"' => '\"',
            '$' => '\$',
            default => \sprintf('\x%02x', \ord($m[0])),
        }, $value).'"';
    }

    private static function exportScalar(mixed $value): string
    {
        if (null === $value) {
            return 'null';
        }

        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (\is_int($value)) {
            return (string) $value;
        }

        if (\is_float($value)) {
            if (is_nan($value)) {
                return '\NAN';
            }
            if (is_infinite($value)) {
                return $value > 0 ? '\INF' : '-\INF';
            }

            return var_export($value, true);
        }

        // DateTime and other objects are only created with parser flags that are not used
        throw new UnconvertibleValueException();
    }
}
