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

use PHPUnit\Framework\TestCase;
use Symfony\Flex\Config\YamlComments;
use Symfony\Flex\Config\YamlCommentScanner;

class YamlCommentScannerTest extends TestCase
{
    public function testAttachesCommentsToPaths()
    {
        $comments = (new YamlCommentScanner())->scan(<<<'YAML'
            # yaml-language-server: $schema=../schema.json
            # leading comment of "a"
            a:
                b: 'x # y' # trailing comment of "a.b"

                # leading comment of "a.c", after a blank line
                c:
                    - one # trailing comment of "a.c.0"
                    # leading comment of "a.c.1"
                    - name: two # trailing comment of "a.c.1.name"
                      value: |
                          # part of the text
                    # closes "a.c"
                # closes "a"
            # closes the document
            YAML
        );

        $this->assertSame([
            '["a"]' => [[0, ' leading comment of "a"']],
            '["a","c"]' => ['', [4, ' leading comment of "a.c", after a blank line']],
            '["a","c",1]' => [[8, ' leading comment of "a.c.1"']],
        ], $comments->leading);
        $this->assertSame([
            '["a","b"]' => ' trailing comment of "a.b"',
            '["a","c",0]' => ' trailing comment of "a.c.0"',
            '["a","c",1,"name"]' => ' trailing comment of "a.c.1.name"',
        ], $comments->trailing);
        $this->assertSame([
            '["a","c"]' => [[8, ' closes "a.c"']],
            '["a"]' => [[4, ' closes "a"']],
            '[]' => [[0, ' closes the document']],
        ], $comments->inner);
    }

    public function testCommentsIndentedInTheParentBlockLeadTheNextEntry()
    {
        $comments = (new YamlCommentScanner())->scan(<<<'YAML'
            a:
                 # leading comment of "a.b", more indented than it
                b: true
            YAML
        );

        $this->assertSame(['["a","b"]' => [[5, ' leading comment of "a.b", more indented than it']]], $comments->leading);
        $this->assertSame([], $comments->inner);
    }

    public function testMisalignedCommentsStayInTheirGroup()
    {
        $comments = (new YamlCommentScanner())->scan(<<<'YAML'
            a:
                b: true
            #c:
                    # misaligned
            #    d: true
            YAML
        );

        $this->assertSame(['[]' => [[0, 'c:'], [8, ' misaligned'], [0, '    d: true']]], $comments->inner);
    }

    public function testSequencesAtTheIndentationOfTheirKey()
    {
        $comments = (new YamlCommentScanner())->scan("a:\n- one # first\n- two # second\nb: true # third\n");

        $this->assertSame([
            '["a",0]' => ' first',
            '["a",1]' => ' second',
            '["b"]' => ' third',
        ], $comments->trailing);
    }

    public function testMultilineFlowCollectionsAndStringsAreSkipped()
    {
        $comments = (new YamlCommentScanner())->scan(<<<'YAML'
            a: [
                'x', 'y'
            ]
            b: 'first line
                # second line'
            c: true # comment of "c"
            YAML
        );

        $this->assertSame(['["c"]' => ' comment of "c"'], $comments->trailing);
    }

    public function testStopsAtUnsupportedConstructs()
    {
        $comments = (new YamlCommentScanner())->scan("a: true # kept\nb:\n    - - nested\nc: true # lost\n");

        $this->assertSame(['["a"]' => ' kept'], $comments->trailing);
        $this->assertTrue($comments->hasComments(['a']));
        $this->assertFalse($comments->hasComments(['c']));
    }

    public function testPathKeysUseParsedKeys()
    {
        $comments = (new YamlCommentScanner())->scan("'App\\': true # quoted\n404: true # numeric\n");

        $this->assertSame([
            YamlComments::key(['App\\']) => ' quoted',
            YamlComments::key([404]) => ' numeric',
        ], $comments->trailing);
    }
}
