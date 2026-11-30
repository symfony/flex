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

use Symfony\Component\Yaml\Yaml;

/**
 * Finds the comments of a YAML document and the values they belong to.
 *
 * The YAML parser drops comments, so this line-based scanner tracks the block
 * structure of the document (mappings and sequences) to attach each comment to
 * the path of a value. It only has to understand the structure, values are
 * still read by the parser: when it meets a construct it does not support, it
 * stops and returns the comments found so far, so a comment can be lost but
 * never misplaced in a way that changes the configuration.
 *
 * @internal
 */
final class YamlCommentScanner
{
    /**
     * @var list<array{indent: int, path: list<string|int>, item: bool, items: int}>
     */
    private $stack;

    /**
     * @var list<array{int, string}|''>
     */
    private $pending;

    private $comments;

    public function scan(string $yaml): YamlComments
    {
        $this->comments = new YamlComments();
        $this->stack = [['indent' => -1, 'path' => [], 'item' => false, 'items' => 0]];
        $this->pending = [];

        try {
            $this->scanLines(explode("\n", str_replace(["\r\n", "\r"], "\n", $yaml)));
        } catch (UnconvertibleValueException) {
            // keep what was found before the unsupported construct
            return $this->comments;
        }

        if (array_filter($this->pending)) {
            $this->attachToEnclosingBlock();
        }

        return $this->comments;
    }

    private function scanLines(array $lines): void
    {
        for ($n = 0, $count = \count($lines); $n < $count; ++$n) {
            $line = rtrim($lines[$n]);
            $code = ltrim($line, ' ');
            $indent = \strlen($line) - \strlen($code);

            if ('' === $code) {
                if (!$this->pending || '' !== end($this->pending)) {
                    $this->pending[] = '';
                }
                continue;
            }

            if ("\t" === $code[0]) {
                throw new UnconvertibleValueException();
            }

            if ('#' === $code[0]) {
                if (!str_starts_with(ltrim(substr($code, 1)), 'yaml-language-server:')) {
                    $this->pending[] = [$indent, substr($code, 1)];
                }
                continue;
            }

            if ('---' === $code || '%' === $code[0]) {
                // a single document is supported, directives are irrelevant
                continue;
            }

            $quote = null;
            $depth = 0;
            [$code, $comment] = $this->splitComment($code, $quote, $depth);

            if (preg_match('{^-( +|$)}', $code, $m)) {
                $path = $this->openItem($indent);
                $rest = substr($code, \strlen($m[0]));
                $keyIndent = $indent + \strlen($m[0]);
                if (str_starts_with($rest, '-')) {
                    // nested sequences on a single line
                    throw new UnconvertibleValueException();
                }
            } else {
                $path = null;
                $rest = $code;
                $keyIndent = $indent;
            }

            if (null !== $colon = $this->findMappingColon($rest)) {
                $path = $this->openKey($keyIndent, substr($rest, 0, $colon), null === $path);
                $value = ltrim(substr($rest, $colon + 1));
                $valueIndent = $keyIndent;
            } elseif (null === $path) {
                // continuation of a multi-line scalar
                $this->pending = [];
                continue;
            } else {
                $value = $rest;
                $valueIndent = $indent;
            }

            if (null !== $comment) {
                $this->comments->trailing[YamlComments::key($path)] = $comment;
            }

            $n = $this->skipMultilineValue($lines, $n, $value, $valueIndent, $quote, $depth);
        }
    }

    /**
     * @return list<string|int>
     */
    private function openItem(int $indent): array
    {
        $leading = $this->takePending($indent, true);

        while (end($this->stack)['indent'] > $indent || (end($this->stack)['indent'] === $indent && end($this->stack)['item'])) {
            array_pop($this->stack);
        }

        $parent = array_key_last($this->stack);
        $path = [...$this->stack[$parent]['path'], $this->stack[$parent]['items']++];
        $this->stack[] = ['indent' => $indent, 'path' => $path, 'item' => true, 'items' => 0];

        if ($leading) {
            $this->comments->leading[YamlComments::key($path)] = $leading;
        }

        return $path;
    }

    /**
     * @return list<string|int>
     */
    private function openKey(int $indent, string $key, bool $attachPending): array
    {
        $leading = $attachPending ? $this->takePending($indent) : [];

        while (end($this->stack)['indent'] >= $indent) {
            array_pop($this->stack);
        }

        $path = [...end($this->stack)['path'], $this->parseKey($key)];
        $this->stack[] = ['indent' => $indent, 'path' => $path, 'item' => false, 'items' => 0];

        if ($leading) {
            $this->comments->leading[YamlComments::key($path)] = $leading;
        }

        return $path;
    }

    /**
     * Returns the pending comments that precede the entry starting at $indent.
     *
     * Comments more indented than the entry close the previous blocks instead,
     * unless they are indented in the block that contains the entry.
     */
    private function takePending(int $indent, bool $item = false): array
    {
        $pending = $this->pending;
        $this->pending = [];

        $parent = \count($this->stack) - 1;
        while ($this->stack[$parent]['indent'] > $indent || ($this->stack[$parent]['indent'] === $indent && ($this->stack[$parent]['item'] || !$item))) {
            --$parent;
        }

        // the leading comments are the ones after the last group of comments that belongs to another block
        $split = 0;
        foreach ($this->groupComments($pending) as [$first, $last, $groupIndent]) {
            if ($groupIndent > $indent && $this->findEnclosingFrame($groupIndent) !== $parent) {
                $split = $last + 1;
            }
        }

        if ($split) {
            $this->pending = \array_slice($pending, 0, $split);
            $this->attachToEnclosingBlock();
        }

        return \array_slice($pending, $split);
    }

    private function findEnclosingFrame(int $indent): int
    {
        for ($i = \count($this->stack) - 1; $this->stack[$i]['indent'] >= $indent; --$i) {
        }

        return $i;
    }

    /**
     * Attaches each pending comment to the end of the block it is indented in.
     */
    private function attachToEnclosingBlock(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        while ($pending && '' === end($pending)) {
            array_pop($pending);
        }

        foreach ($this->groupComments($pending) as [$first, $last, $groupIndent]) {
            $key = YamlComments::key($this->stack[$this->findEnclosingFrame($groupIndent)]['path']);
            $lines = \array_slice($pending, $first, $last - $first + 1);
            if ($first > 0 && '' === $pending[$first - 1]) {
                array_unshift($lines, '');
            }
            $this->comments->inner[$key] = [...$this->comments->inner[$key] ?? [], ...$lines];
        }
    }

    /**
     * Groups consecutive comment lines: a line less indented than the first one of its group starts a new group.
     *
     * @return list<array{int, int, int}> The first and last offsets of each group, and its indentation
     */
    private function groupComments(array $lines): array
    {
        $groups = [];
        $current = null;
        foreach ($lines as $i => $line) {
            if ('' === $line) {
                $current = null;
            } elseif (null === $current || $line[0] < $groups[$current][2]) {
                $current = \count($groups);
                $groups[] = [$i, $i, $line[0]];
            } else {
                $groups[$current][1] = $i;
            }
        }

        return $groups;
    }

    private function parseKey(string $key): string|int
    {
        if ('' === $key || \in_array($key[0], ['?', '[', '{', '&', '*', '!', '<'], true)) {
            throw new UnconvertibleValueException();
        }

        try {
            $parsed = Yaml::parse($key.': ~');
        } catch (\Throwable) {
            throw new UnconvertibleValueException();
        }

        if (!\is_array($parsed) || 1 !== \count($parsed)) {
            throw new UnconvertibleValueException();
        }

        return array_key_first($parsed);
    }

    /**
     * Skips the lines of block scalars, multi-line flow collections and multi-line quoted strings.
     *
     * @return int The last line of the value
     */
    private function skipMultilineValue(array $lines, int $n, string $value, int $parentIndent, ?string $quote, int $depth): int
    {
        if (preg_match('{^(?:[!&]\S*\s+)*[|>][1-9+-]*$}', $value)) {
            while (isset($lines[$n + 1]) && ('' === trim($lines[$n + 1]) || \strlen($lines[$n + 1]) - \strlen(ltrim($lines[$n + 1], ' ')) > $parentIndent)) {
                ++$n;
            }

            return $n;
        }

        while ((null !== $quote || $depth > 0) && isset($lines[++$n])) {
            [, $comment] = $this->splitComment($lines[$n], $quote, $depth);
            if (null !== $comment) {
                // comments in multi-line flow collections are not supported
                throw new UnconvertibleValueException();
            }
        }

        return $n;
    }

    /**
     * Splits a line between its code and its comment.
     *
     * @param string|null $quote The quote of the string open at the beginning of the line, updated for the next line
     * @param int         $depth The nesting level of flow collections, updated for the next line
     *
     * @return array{string, string|null}
     */
    private function splitComment(string $line, ?string &$quote, int &$depth): array
    {
        for ($i = 0, $length = \strlen($line); $i < $length; ++$i) {
            $char = $line[$i];

            if (null !== $quote) {
                if ('\\' === $char && '"' === $quote) {
                    ++$i;
                } elseif ($char === $quote) {
                    if ("'" === $quote && "'" === ($line[$i + 1] ?? null)) {
                        ++$i;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }

            // a quote only starts a string at the beginning of a value
            if (("'" === $char || '"' === $char) && (0 === $i || str_contains(" \t[{,", $line[$i - 1]))) {
                $quote = $char;
            } elseif ('[' === $char || '{' === $char) {
                ++$depth;
            } elseif (']' === $char || '}' === $char) {
                $depth = max(0, $depth - 1);
            } elseif ('#' === $char && (0 === $i || ' ' === $line[$i - 1] || "\t" === $line[$i - 1])) {
                return [rtrim(substr($line, 0, $i)), substr($line, $i + 1)];
            }
        }

        return [$line, null];
    }

    /**
     * Returns the position of the colon ending a mapping key, if any.
     */
    private function findMappingColon(string $code): ?int
    {
        if ('' === $code || '[' === $code[0] || '{' === $code[0]) {
            return null;
        }

        $quote = null;
        for ($i = 0, $length = \strlen($code); $i < $length; ++$i) {
            $char = $code[$i];

            if (null !== $quote) {
                if ('\\' === $char && '"' === $quote) {
                    ++$i;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if (0 === $i && ("'" === $char || '"' === $char)) {
                $quote = $char;
            } elseif (':' === $char && (!isset($code[$i + 1]) || ' ' === $code[$i + 1] || "\t" === $code[$i + 1])) {
                return $i;
            }
        }

        return null;
    }
}
