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

/**
 * Comments of a YAML document, indexed by the path of the value they belong to.
 *
 * A path is the list of keys leading to a value in the parsed document; sequence
 * items use their index. Comment lines are kept with their indentation so that
 * commented-out configuration can be parsed later on.
 *
 * @internal
 */
final class YamlComments
{
    /**
     * Comments and blank lines (empty strings) found before an entry.
     *
     * @var array<string, list<array{int, string}|''>>
     */
    public $leading = [];

    /**
     * Comments found at the end of the line of an entry.
     *
     * @var array<string, string>
     */
    public $trailing = [];

    /**
     * Comments found after the last child of an entry (or of the document).
     *
     * @var array<string, list<array{int, string}|''>>
     */
    public $inner = [];

    public static function key(array $path): string
    {
        return json_encode($path, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    public function hasComments(array $path): bool
    {
        $key = self::key($path);

        return isset($this->trailing[$key]) || isset($this->inner[$key]) || array_filter($this->leading[$key] ?? []);
    }
}
