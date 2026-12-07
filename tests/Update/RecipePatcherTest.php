<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Flex\Tests\Update;

use Composer\IO\BufferIO;
use Composer\IO\IOInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Flex\Lock;
use Symfony\Flex\Update\RecipePatch;
use Symfony\Flex\Update\RecipePatcher;
use Symfony\Flex\Update\UntrackedFilesException;

class RecipePatcherTest extends TestCase
{
    private static $filesystem;

    protected function setUp(): void
    {
        self::getFilesystem()->remove(FLEX_TEST_DIR);
        self::getFilesystem()->mkdir(FLEX_TEST_DIR);
    }

    #[DataProvider('getGeneratePatchTests')]
    public function testGeneratePatch(array $originalFiles, array $newFiles, string $expectedPatch, array $expectedDeletedFiles = [])
    {
        self::getFilesystem()->remove(FLEX_TEST_DIR);
        self::getFilesystem()->mkdir(FLEX_TEST_DIR);
        // original files need to be present to avoid patcher thinking they were deleting and skipping patch
        foreach ($originalFiles as $file => $contents) {
            file_put_contents(FLEX_TEST_DIR.'/'.$file, $contents ?? '');
        }

        // make sure the test directory is a git repo
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', '"Flex Updater"'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', '""'], FLEX_TEST_DIR))->mustRun();
        if (0 !== \count($originalFiles)) {
            (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
            (new Process(['git', 'commit', '-m', '"original files"'], FLEX_TEST_DIR))->mustRun();
        }

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));

        $patch = $patcher->generatePatch($originalFiles, $newFiles);
        $this->assertSame($expectedPatch, rtrim($patch->getPatch(), "\n"));
        $this->assertSame($expectedDeletedFiles, $patch->getDeletedFiles());

        // when testing ignored files the patch is empty
        if ('' === $expectedPatch) {
            return;
        }

        // find all "index 7d30dc7.." in patch
        $matches = [];
        preg_match_all('/index\ ([0-9|a-z]+)\.\./', $patch->getPatch(), $matches);
        $expectedBlobs = $matches[1];
        // new files (0000000) do not need a blob
        $expectedBlobs = array_values(array_filter($expectedBlobs, static function ($blob) {
            return '0000000' !== $blob;
        }));

        $actualShortenedBlobs = array_map(static function ($blob) {
            return substr($blob, 0, 7);
        }, array_keys($patch->getBlobs()));

        $this->assertSame($expectedBlobs, $actualShortenedBlobs);
    }

    public static function getGeneratePatchTests(): iterable
    {
        yield 'updated_file' => [
            ['file1.txt' => 'Original contents', 'file2.txt' => 'Original file2'],
            ['file1.txt' => 'Updated contents', 'file2.txt' => 'Updated file2'],
            <<<DIFF
                diff --git a/file1.txt b/file1.txt
                index 7d30dc7..1a78767 100644
                --- a/file1.txt
                +++ b/file1.txt
                @@ -1 +1 @@
                -Original contents
                \ No newline at end of file
                +Updated contents
                \ No newline at end of file
                diff --git a/file2.txt b/file2.txt
                index b3b20af..4e66429 100644
                --- a/file2.txt
                +++ b/file2.txt
                @@ -1 +1 @@
                -Original file2
                \ No newline at end of file
                +Updated file2
                \ No newline at end of file
                DIFF,
        ];

        yield 'file_created_in_update_because_missing' => [
            [],
            ['file1.txt' => 'New file'],
            <<<DIFF
                diff --git a/file1.txt b/file1.txt
                new file mode 100644
                index 0000000..b78ca63
                --- /dev/null
                +++ b/file1.txt
                @@ -0,0 +1 @@
                +New file
                \ No newline at end of file
                DIFF,
        ];

        yield 'file_created_in_update_because_null' => [
            ['file1.txt' => null],
            ['file1.txt' => 'New file'],
            <<<DIFF
                diff --git a/file1.txt b/file1.txt
                new file mode 100644
                index 0000000..b78ca63
                --- /dev/null
                +++ b/file1.txt
                @@ -0,0 +1 @@
                +New file
                \ No newline at end of file
                DIFF,
        ];

        yield 'file_deleted_in_update_because_missing' => [
            ['file1.txt' => 'New file'],
            [],
            '',
            ['file1.txt'],
        ];

        yield 'file_deleted_in_update_because_null' => [
            ['file1.txt' => 'New file'],
            ['file1.txt' => null],
            '',
            ['file1.txt'],
        ];

        yield 'mixture_of_added_updated_removed' => [
            ['file1.txt' => 'Original file1', 'will_be_deleted.txt' => 'file to delete'],
            ['file1.txt' => 'Updated file1', 'will_be_created.text' => 'file to create'],
            <<<DIFF
                diff --git a/file1.txt b/file1.txt
                index aed3283..cdbcdc0 100644
                --- a/file1.txt
                +++ b/file1.txt
                @@ -1 +1 @@
                -Original file1
                \ No newline at end of file
                +Updated file1
                \ No newline at end of file
                diff --git a/will_be_created.text b/will_be_created.text
                new file mode 100644
                index 0000000..f5074b6
                --- /dev/null
                +++ b/will_be_created.text
                @@ -0,0 +1 @@
                +file to create
                \ No newline at end of file
                DIFF,
            ['will_be_deleted.txt'],
        ];

        yield 'ignored_file' => [
            ['file1.txt' => 'Original contents', '.gitignore' => 'file1.txt'],
            ['file1.txt' => 'Updated contents', '.gitignore' => 'file1.txt'],
            '',
        ];
    }

    public function testGeneratePatchOnDeletedFileInSubfolder()
    {
        @mkdir(FLEX_TEST_DIR.'/ProjectA', 0777, true);
        file_put_contents(FLEX_TEST_DIR.'/ProjectA/kept.txt', "kept\n");
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();

        $patcher = new RecipePatcher(FLEX_TEST_DIR.'/ProjectA', $this->createStub(IOInterface::class), $this->createStub(Lock::class));

        // removed.txt does not exist in the project
        $patch = $patcher->generatePatch(['kept.txt' => "kept\n", 'removed.txt' => "original\n"], ['kept.txt' => "kept\nupdated\n", 'removed.txt' => "updated\n"]);

        $this->assertStringContainsString('diff --git a/ProjectA/kept.txt b/ProjectA/kept.txt', $patch->getPatch());
        $this->assertStringNotContainsString('removed.txt', $patch->getPatch());
        $this->assertSame(['removed.txt'], array_keys($patch->getRemovedPatches()));
        $this->assertStringContainsString('diff --git a/ProjectA/removed.txt b/ProjectA/removed.txt', $patch->getRemovedPatches()['removed.txt']);
    }

    public function testGeneratePatchOnDeletedFile()
    {
        // make sure the target directory is empty
        self::getFilesystem()->remove(FLEX_TEST_DIR);
        self::getFilesystem()->mkdir(FLEX_TEST_DIR);

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));

        // try to update a file that does not exist in the project
        $patch = $patcher->generatePatch(['.env' => 'original contents'], ['.env' => 'new contents']);
        $this->assertSame('', $patch->getPatch());
    }

    public function testGeneratePatchSkipsFilesOutsideOfTheProject()
    {
        @mkdir(FLEX_TEST_DIR.'/project', 0777, true);
        file_put_contents(FLEX_TEST_DIR.'/project/file1.txt', 'Original contents');
        file_put_contents(FLEX_TEST_DIR.'/outside.txt', 'Outside contents');
        (new Process(['git', 'init'], FLEX_TEST_DIR.'/project'))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR.'/project'))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR.'/project'))->mustRun();
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR.'/project'))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR.'/project'))->mustRun();

        $io = new BufferIO();
        $patcher = new RecipePatcher(FLEX_TEST_DIR.'/project', $io, $this->createStub(Lock::class));

        // the patch is computed in a subdirectory of the temporary directory
        $outsideFromTmpDir = self::getFilesystem()->makePathRelative(FLEX_TEST_DIR, sys_get_temp_dir().'/_flex_recipe_update').'outside.txt';

        $patch = $patcher->generatePatch(
            ['file1.txt' => 'Original contents', '../outside.txt' => 'Outside contents'],
            ['file1.txt' => 'New contents', $outsideFromTmpDir => 'New contents', '.git/config' => "[invalid\n"]
        );

        $this->assertStringContainsString('diff --git a/file1.txt b/file1.txt', $patch->getPatch());
        $this->assertStringNotContainsString('outside.txt', $patch->getPatch());
        $this->assertStringNotContainsString('.git/config', $patch->getPatch());
        $this->assertSame([], $patch->getDeletedFiles());
        $this->assertStringEqualsFile(FLEX_TEST_DIR.'/outside.txt', 'Outside contents');
        $this->assertStringContainsString('"'.$outsideFromTmpDir.'" is outside of the project directory and was not updated.', $io->getOutput());
        $this->assertStringContainsString('"../outside.txt" is outside of the project directory and was not updated.', $io->getOutput());
    }

    public function testDeletedFileModifiedInAppIsKept()
    {
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();

        $dir = FLEX_TEST_DIR.'/config/packages';
        @mkdir($dir, 0777, true);
        $modifiedContents = <<<YAML
            framework:
                workflows:
                    blog_publishing:
                        places: [draft, published]
            YAML;
        file_put_contents($dir.'/workflow.yaml', $modifiedContents);
        file_put_contents($dir.'/untouched.yaml', '# untouched');
        file_put_contents($dir.'/crlf.yaml', "# untouched\r\n");
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();

        $io = new BufferIO();
        $patcher = new RecipePatcher(FLEX_TEST_DIR, $io, $this->createStub(Lock::class));

        $patch = $patcher->generatePatch([
            'config/packages/workflow.yaml' => "framework:\n    workflows: null\n",
            'config/packages/untouched.yaml' => '# untouched',
            'config/packages/crlf.yaml' => "# untouched\n",
            'config/packages/missing.yaml' => '# missing',
        ], []);

        $this->assertSame('', $patch->getPatch());
        $this->assertSame(['config/packages/untouched.yaml', 'config/packages/crlf.yaml'], $patch->getDeletedFiles());
        $this->assertSame(['config/packages/workflow.yaml'], $patch->getKeptFiles());

        $this->assertTrue($patcher->applyPatch($patch));
        $this->assertSame($modifiedContents, file_get_contents($dir.'/workflow.yaml'));
        $this->assertFileDoesNotExist($dir.'/untouched.yaml');
        $this->assertFileDoesNotExist($dir.'/crlf.yaml');
        $this->assertSame("D  config/packages/crlf.yaml\nD  config/packages/untouched.yaml\n", (new Process(['git', 'status', '--porcelain'], FLEX_TEST_DIR))->mustRun()->getOutput());
        $this->assertStringContainsString("they were kept because you modified them. You might need to remove them manually:</warning>\n      - config/packages/workflow.yaml\n", $io->getOutput());
    }

    public function testDeletedFileNotTrackedInAppIsRemoved()
    {
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();

        file_put_contents(FLEX_TEST_DIR.'/tracked.yaml', '# tracked');
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();
        file_put_contents(FLEX_TEST_DIR.'/untracked.yaml', '# untracked');

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));

        $patch = $patcher->generatePatch(['tracked.yaml' => '# tracked', 'untracked.yaml' => '# untracked'], []);
        $this->assertSame(['tracked.yaml', 'untracked.yaml'], $patch->getDeletedFiles());

        $this->assertTrue($patcher->applyPatch($patch));
        $this->assertFileDoesNotExist(FLEX_TEST_DIR.'/tracked.yaml');
        $this->assertFileDoesNotExist(FLEX_TEST_DIR.'/untracked.yaml');
        $this->assertSame("D  tracked.yaml\n", (new Process(['git', 'status', '--porcelain'], FLEX_TEST_DIR))->mustRun()->getOutput());
    }

    public function testDeletedFileWithGlobCharactersInItsNameIsRemoved()
    {
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();

        @mkdir(FLEX_TEST_DIR.'/config', 0777, true);
        file_put_contents(FLEX_TEST_DIR.'/config/a.yaml', '# a');
        file_put_contents(FLEX_TEST_DIR.'/config/b.yaml', '# b');
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();
        file_put_contents(FLEX_TEST_DIR.'/config/[ab].yaml', '# untracked');

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));

        $patch = $patcher->generatePatch(['config/[ab].yaml' => '# untracked'], []);
        $this->assertSame(['config/[ab].yaml'], $patch->getDeletedFiles());

        $this->assertTrue($patcher->applyPatch($patch));
        $this->assertFileDoesNotExist(FLEX_TEST_DIR.'/config/[ab].yaml');
        $this->assertFileExists(FLEX_TEST_DIR.'/config/a.yaml');
        $this->assertFileExists(FLEX_TEST_DIR.'/config/b.yaml');
        $this->assertSame('', (new Process(['git', 'status', '--porcelain'], FLEX_TEST_DIR))->mustRun()->getOutput());
    }

    #[DataProvider('provideApplyPatchCases')]
    public function testApplyPatch(array $filesCurrentlyInApp, RecipePatch $recipePatch, array $expectedFiles, bool $expectedConflicts)
    {
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();

        foreach ($filesCurrentlyInApp as $file => $contents) {
            $path = FLEX_TEST_DIR.'/'.$file;
            if (!file_exists(\dirname($path))) {
                @mkdir(\dirname($path), 0777, true);
            }
            file_put_contents($path, $contents);
        }
        if (\count($filesCurrentlyInApp) > 0) {
            (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
            (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();
        }

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));
        $hadConflicts = !$patcher->applyPatch($recipePatch);

        foreach ($expectedFiles as $file => $expectedContents) {
            if (null === $expectedContents) {
                $this->assertFileDoesNotExist(FLEX_TEST_DIR.'/'.$file);

                continue;
            }
            $this->assertFileExists(FLEX_TEST_DIR.'/'.$file);
            $this->assertSame($expectedContents, file_get_contents(FLEX_TEST_DIR.'/'.$file));
        }

        $this->assertSame($expectedConflicts, $hadConflicts);
    }

    public function testApplyPatchFileOwnedByMultipleRecipes()
    {
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();

        $dir = FLEX_TEST_DIR.'/config/packages';
        @mkdir($dir, 0777, true);
        file_put_contents($dir.'/security.yaml', '# contents');
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();

        $lock = $this->createStub(Lock::class);
        $lock->method('all')->willReturn([
            'symfony/security-bundle' => ['files' => ['config/packages/security.yaml']],
            'symfony/security' => ['files' => ['config/packages/security.yaml']],
        ]);
        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $lock);

        $patchData = $this->generatePatchData('config/packages/security.yaml', '# contents', null);
        $hadConflicts = !$patcher->applyPatch(new RecipePatch(
            '',
            [$patchData['hash'] => $patchData['blob']],
            ['config/packages/security.yaml']
        ), 'symfony/security-bundle');

        $this->assertFileExists($dir.'/security.yaml');
        $this->assertSame('# contents', file_get_contents($dir.'/security.yaml'));
        $this->assertFalse($hadConflicts);
    }

    #[DataProvider('provideProjectRootPaths')]
    public function testApplyPatchWithUntrackedFiles(string $projectRootPath)
    {
        $files = self::getFilesForPatching($projectRootPath);
        $projectPath = FLEX_TEST_DIR.'/'.$projectRootPath;
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();

        @mkdir($projectPath.'config/packages', 0777, true);
        file_put_contents($projectPath.'package.json', $files['package_json_conflict']['in_app']);
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();
        file_put_contents($projectPath.'config/packages/webpack_encore.yaml', '# untracked');

        $patcher = new RecipePatcher($projectPath, $this->createStub(IOInterface::class), $this->createStub(Lock::class));

        $this->expectException(UntrackedFilesException::class);
        $this->expectExceptionMessage('the following files are not tracked by git: "config/packages/webpack_encore.yaml"');

        $patcher->applyPatch(new RecipePatch(
            $files['package_json_conflict']['patch']."\n".$files['webpack_encore_added']['patch'],
            [$files['package_json_conflict']['hash'] => $files['package_json_conflict']['blob']],
            []
        ));
    }

    public function testApplyPatchFailsWhenAFilePatchDoesNotApply()
    {
        $files = self::getFilesForPatching();
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();

        // .env is missing from the app, package.json has conflicts
        file_put_contents(FLEX_TEST_DIR.'/package.json', $files['package_json_conflict']['in_app']);
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));

        try {
            $patcher->applyPatch(new RecipePatch(
                $files['package_json_conflict']['patch']."\n".$files['dot_env_clean']['patch'],
                [
                    $files['package_json_conflict']['hash'] => $files['package_json_conflict']['blob'],
                    $files['dot_env_clean']['hash'] => $files['dot_env_clean']['blob'],
                ],
                []
            ));
            $this->fail('An exception should have been thrown.');
        } catch (\LogicException $e) {
            $this->assertStringStartsWith('Error applying the patch: ', $e->getMessage());
        }

        $this->assertSame($files['package_json_conflict']['in_app'], file_get_contents(FLEX_TEST_DIR.'/package.json'));
        $this->assertSame('', (new Process(['git', 'status', '--porcelain'], FLEX_TEST_DIR))->mustRun()->getOutput());
    }

    public static function provideProjectRootPaths(): iterable
    {
        yield 'root' => [''];
        yield 'subfolder' => ['ProjectA/'];
    }

    public static function provideApplyPatchCases(): iterable
    {
        yield from self::getApplyPatchTests('');
    }

    #[DataProvider('provideApplyPatchOnSubfolderCases')]
    public function testApplyPatchOnSubfolder(array $filesCurrentlyInApp, RecipePatch $recipePatch, array $expectedFiles, bool $expectedConflicts)
    {
        $mainProjectPath = FLEX_TEST_DIR;
        $subProjectPath = FLEX_TEST_DIR.'/ProjectA';

        (new Process(['git', 'init'], $mainProjectPath))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], $mainProjectPath))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], $mainProjectPath))->mustRun();

        if (!file_exists($subProjectPath)) {
            mkdir($subProjectPath, 0777, true);
        }

        foreach ($filesCurrentlyInApp as $file => $contents) {
            $path = $subProjectPath.'/'.$file;
            if (!file_exists(\dirname($path))) {
                @mkdir(\dirname($path), 0777, true);
            }
            file_put_contents($path, $contents);
        }
        if (\count($filesCurrentlyInApp) > 0) {
            (new Process(['git', 'add', '-A'], $subProjectPath))->mustRun();
            (new Process(['git', 'commit', '-m', 'Committing original files'], $subProjectPath))->mustRun();
        }

        $patcher = new RecipePatcher($subProjectPath, $this->createStub(IOInterface::class), $this->createStub(Lock::class));
        $hadConflicts = !$patcher->applyPatch($recipePatch);

        foreach ($expectedFiles as $file => $expectedContents) {
            if (null === $expectedContents) {
                $this->assertFileDoesNotExist($subProjectPath.'/'.$file);

                continue;
            }
            $this->assertFileExists($subProjectPath.'/'.$file);
            $this->assertSame($expectedContents, file_get_contents($subProjectPath.'/'.$file));
        }

        $this->assertSame($expectedConflicts, $hadConflicts);
    }

    public static function provideApplyPatchOnSubfolderCases(): iterable
    {
        yield from self::getApplyPatchTests('ProjectA/');
    }

    #[DataProvider('provideObjectFormats')]
    public function testApplyPatchWithConflictsUsesTheObjectFormatOfTheApp(string $objectFormat, string $defaultObjectFormat)
    {
        if (0 !== (new Process(['git', 'init', '--object-format='.$objectFormat], FLEX_TEST_DIR))->run()) {
            $this->markTestSkipped('This version of git does not support choosing the object format.');
        }
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();
        file_put_contents(FLEX_TEST_DIR.'/file.txt', "line 1\nline 2 in app\nline 3\n");
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));
        $_ENV['GIT_DEFAULT_HASH'] = $defaultObjectFormat;
        try {
            $patch = $patcher->generatePatch(['file.txt' => "line 1\nline 2\nline 3\n"], ['file.txt' => "line 1\nline 2 in recipe\nline 3\n"]);
        } finally {
            unset($_ENV['GIT_DEFAULT_HASH']);
        }

        $this->assertFalse($patcher->applyPatch($patch));
        $this->assertSame("line 1\n<<<<<<< ours\nline 2 in app\n=======\nline 2 in recipe\n>>>>>>> theirs\nline 3\n", file_get_contents(FLEX_TEST_DIR.'/file.txt'));
    }

    public static function provideObjectFormats(): iterable
    {
        yield 'sha256 app' => ['sha256', 'sha1'];
        yield 'sha1 app, sha256 by default' => ['sha1', 'sha256'];
    }

    public static function getApplyPatchTests(string $projectRootPath): iterable
    {
        $files = self::getFilesForPatching($projectRootPath);
        $dotEnvClean = $files['dot_env_clean'];
        $packageJsonConflict = $files['package_json_conflict'];
        $webpackEncoreAdded = $files['webpack_encore_added'];
        $securityRemoved = $files['security_removed'];

        yield 'cleanly_patch_one_file' => [
            ['.env' => $dotEnvClean['in_app']],
            new RecipePatch(
                $dotEnvClean['patch'],
                [$dotEnvClean['hash'] => $dotEnvClean['blob']],
                []
            ),
            ['.env' => $dotEnvClean['expected']],
            false,
        ];

        yield 'conflict_on_one_file' => [
            ['package.json' => $packageJsonConflict['in_app']],
            new RecipePatch(
                $packageJsonConflict['patch'],
                [$packageJsonConflict['hash'] => $packageJsonConflict['blob']],
                []
            ),
            ['package.json' => $packageJsonConflict['expected']],
            true,
        ];

        yield 'add_one_new_file' => [
            // file is not currently in the app
            [],
            new RecipePatch(
                $webpackEncoreAdded['patch'],
                // no blobs needed for a new file
                [],
                []
            ),
            ['config/packages/webpack_encore.yaml' => $webpackEncoreAdded['expected']],
            false,
        ];

        yield 'removed_one_file' => [
            ['config/packages/security.yaml' => $securityRemoved['in_app']],
            new RecipePatch(
                '',
                [$securityRemoved['hash'] => $securityRemoved['blob']],
                ['config/packages/security.yaml']
            ),
            // expected to be deleted
            ['config/packages/security.yaml' => null],
            false,
        ];

        yield 'complex_mixture' => [
            [
                '.env' => $dotEnvClean['in_app'],
                'package.json' => $packageJsonConflict['in_app'],
                // webpack_encore.yaml not in starting project
                'config/packages/security.yaml' => $securityRemoved['in_app'],
            ],
            new RecipePatch(
                $dotEnvClean['patch']."\n".$packageJsonConflict['patch']."\n".$webpackEncoreAdded['patch'],
                [
                    $dotEnvClean['hash'] => $dotEnvClean['blob'],
                    $packageJsonConflict['hash'] => $packageJsonConflict['blob'],
                    // no blob needed for the new webpack_encore.yaml file
                    $securityRemoved['hash'] => $securityRemoved['blob'],
                ],
                [
                    'config/packages/security.yaml',
                ]
            ),
            [
                '.env' => $dotEnvClean['expected'],
                'package.json' => $packageJsonConflict['expected'],
                'config/packages/webpack_encore.yaml' => $webpackEncoreAdded['expected'],
                'config/packages/security.yaml' => null,
            ],
            true,
        ];
    }

    #[DataProvider('getIntegrationTests')]
    public function testIntegration(bool $useNullForMissingFiles)
    {
        $files = self::getFilesForPatching();
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();

        $startingFiles = [
            '.env' => $files['dot_env_clean']['in_app'],
            'package.json' => $files['package_json_conflict']['in_app'],
            // no webpack_encore.yaml in app
            'config/packages/security.yaml' => $files['security_removed']['in_app'],
            // no cache.yaml in app - the update patch will be skipped
        ];
        foreach ($startingFiles as $file => $contents) {
            if (!file_exists(\dirname(FLEX_TEST_DIR.'/'.$file))) {
                @mkdir(\dirname(FLEX_TEST_DIR.'/'.$file), 0777, true);
            }

            file_put_contents(FLEX_TEST_DIR.'/'.$file, $contents);
        }
        // commit the files in the app
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'committing in app start files'], FLEX_TEST_DIR))->mustRun();

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));
        $originalFiles = [
            '.env' => $files['dot_env_clean']['original_recipe'],
            'package.json' => $files['package_json_conflict']['original_recipe'],
            'config/packages/security.yaml' => $files['security_removed']['original_recipe'],
            'config/packages/cache.yaml' => 'original cache.yaml',
        ];
        if ($useNullForMissingFiles) {
            $originalFiles['config/packages/webpack_encore.yaml'] = null;
        }

        $updatedFiles = [
            '.env' => $files['dot_env_clean']['updated_recipe'],
            'package.json' => $files['package_json_conflict']['updated_recipe'],
            'config/packages/webpack_encore.yaml' => $files['webpack_encore_added']['updated_recipe'],
            'config/packages/cache.yaml' => 'updated cache.yaml',
        ];
        if ($useNullForMissingFiles) {
            $updatedFiles['config/packages/security.yaml'] = null;
        }

        $recipePatch = $patcher->generatePatch($originalFiles, $updatedFiles);
        $appliedCleanly = $patcher->applyPatch($recipePatch);

        $this->assertFalse($appliedCleanly);
        $this->assertSame($files['dot_env_clean']['expected'], file_get_contents(FLEX_TEST_DIR.'/.env'));
        $this->assertSame($files['package_json_conflict']['expected'], file_get_contents(FLEX_TEST_DIR.'/package.json'));
        $this->assertSame($files['webpack_encore_added']['expected'], file_get_contents(FLEX_TEST_DIR.'/config/packages/webpack_encore.yaml'));
        $this->assertFileDoesNotExist(FLEX_TEST_DIR.'/config/packages/security.yaml');
    }

    public static function getIntegrationTests(): iterable
    {
        yield 'missing_files_set_to_null' => [true];
        yield 'missing_files_not_in_array' => [false];
    }

    public function testConflictsCanBeResolvedWithGit()
    {
        $files = self::getFilesForPatching();
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();
        file_put_contents(FLEX_TEST_DIR.'/package.json', $files['package_json_conflict']['in_app']);
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));
        $patch = $patcher->generatePatch(
            ['package.json' => $files['package_json_conflict']['original_recipe']],
            ['package.json' => $files['package_json_conflict']['updated_recipe']]
        );
        $this->assertFalse($patcher->applyPatch($patch));

        $unmergedEntries = (new Process(['git', 'ls-files', '--unmerged'], FLEX_TEST_DIR))->mustRun()->getOutput();
        $this->assertStringContainsString($files['package_json_conflict']['hash']." 1\tpackage.json", $unmergedEntries);
        (new Process(['git', 'cat-file', '-e', $files['package_json_conflict']['hash']], FLEX_TEST_DIR))->mustRun();

        (new Process(['git', 'checkout', '-m', '--', 'package.json'], FLEX_TEST_DIR))->mustRun();
        $this->assertSame($files['package_json_conflict']['expected'], file_get_contents(FLEX_TEST_DIR.'/package.json'));
    }

    public function testApplyPatchKeepsBlobsUsedByTheIndex()
    {
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], FLEX_TEST_DIR))->mustRun();
        file_put_contents(FLEX_TEST_DIR.'/file1.txt', "x\n");
        file_put_contents(FLEX_TEST_DIR.'/file2.txt', "A\nb\nc\nd\ne\n");
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], FLEX_TEST_DIR))->mustRun();

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));
        // the new contents of file1.txt are the original contents of file2.txt
        $patch = $patcher->generatePatch(
            ['file1.txt' => "x\n", 'file2.txt' => "a\nb\nc\nd\ne\n"],
            ['file1.txt' => "a\nb\nc\nd\ne\n", 'file2.txt' => "a\nb\nc\nd\nE\n"]
        );
        $this->assertTrue($patcher->applyPatch($patch));

        (new Process(['git', 'commit', '-m', 'Updating the recipe'], FLEX_TEST_DIR))->mustRun();
        $this->assertSame("a\nb\nc\nd\ne\n", (new Process(['git', 'show', 'HEAD:file1.txt'], FLEX_TEST_DIR))->mustRun()->getOutput());
    }

    public function testApplyPatchInGitWorktree()
    {
        $files = self::getFilesForPatching();
        $mainPath = FLEX_TEST_DIR.'/main';
        $worktreePath = FLEX_TEST_DIR.'/worktree';
        @mkdir($mainPath, 0777, true);
        (new Process(['git', 'init'], $mainPath))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], $mainPath))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], $mainPath))->mustRun();
        file_put_contents($mainPath.'/.env', $files['dot_env_clean']['in_app']);
        file_put_contents($mainPath.'/package.json', $files['package_json_conflict']['in_app']);
        (new Process(['git', 'add', '-A'], $mainPath))->mustRun();
        (new Process(['git', 'commit', '-m', 'Committing original files'], $mainPath))->mustRun();
        (new Process(['git', 'worktree', 'add', '--detach', $worktreePath], $mainPath))->mustRun();

        $patcher = new RecipePatcher($worktreePath, $this->createStub(IOInterface::class), $this->createStub(Lock::class));
        $patch = $patcher->generatePatch(
            ['.env' => $files['dot_env_clean']['original_recipe'], 'package.json' => $files['package_json_conflict']['original_recipe']],
            ['.env' => $files['dot_env_clean']['updated_recipe'], 'package.json' => $files['package_json_conflict']['updated_recipe']]
        );

        $this->assertFalse($patcher->applyPatch($patch));
        $this->assertSame($files['dot_env_clean']['expected'], file_get_contents($worktreePath.'/.env'));
        $this->assertSame($files['package_json_conflict']['expected'], file_get_contents($worktreePath.'/package.json'));
        (new Process(['git', 'checkout', '-m', '--', 'package.json'], $worktreePath))->mustRun();
    }

    /**
     * Returns files with keys:
     *      * filename
     *      * in_app:   Contents the file currently has in the app
     *      * patch     The diff/patch to apply to the file
     *      * expected  The expected final contents
     *      * hash      hash-object used for the blob address
     *      * blob      The raw file blob of the original recipe contents
     *      * original_recipe
     *      * updated_recipe.
     */
    private static function getFilesForPatching(string $projectPath = ''): array
    {
        $files = [
            // .env
            'dot_env_clean' => [
                'filename' => '.env',
                'original_recipe' => <<<EOF
                    ###> symfony/framework-bundle ###
                    APP_ENV=dev
                    APP_SECRET=cd0019c56963e76bacd77eee67e1b222
                    ###< symfony/framework-bundle ###

                    ###> doctrine/doctrine-bundle ###
                    # Format described at https://www.doctrine-project.org/projects/doctrine-dbal/en/latest/reference/configuration.html#connecting-using-a-url
                    # For an SQLite database, use: "sqlite:///%kernel.project_dir%/var/data.db"
                    DATABASE_URL=sqlite:///%kernel.project_dir%/var/data.db
                    ###< doctrine/doctrine-bundle ###
                    EOF,
                'updated_recipe' => <<<EOF
                    ###> symfony/framework-bundle ###
                    APP_ENV=dev
                    APP_SECRET=cd0019c56963e76bacd77eee67e1b222
                    ###< symfony/framework-bundle ###

                    ###> doctrine/doctrine-bundle ###
                    # Format described at https://www.doctrine-project.org/projects/doctrine-dbal/en/latest/reference/configuration.html#connecting-using-a-url
                    # For an SQL-HEAVY database, use: "sqlheavy:///%kernel.project_dir%/var/data.db"
                    DATABASE_URL=sqlite:///%kernel.project_dir%/var/data.db
                    ###< doctrine/doctrine-bundle ###
                    EOF,
                'in_app' => <<<EOF
                    ###> symfony/framework-bundle ###
                    APP_ENV=CHANGED_TO_PROD_ENVIRONMENT
                    APP_SECRET=cd0019c56963e76bacd77eee67e1b222
                    ###< symfony/framework-bundle ###

                    ###> doctrine/doctrine-bundle ###
                    # Format described at https://www.doctrine-project.org/projects/doctrine-dbal/en/latest/reference/configuration.html#connecting-using-a-url
                    # For an SQLite database, use: "sqlite:///%kernel.project_dir%/var/data.db"
                    DATABASE_URL=sqlite:///%kernel.project_dir%/var/data.db
                    ###< doctrine/doctrine-bundle ###
                    EOF,
                'expected' => <<<EOF
                    ###> symfony/framework-bundle ###
                    APP_ENV=CHANGED_TO_PROD_ENVIRONMENT
                    APP_SECRET=cd0019c56963e76bacd77eee67e1b222
                    ###< symfony/framework-bundle ###

                    ###> doctrine/doctrine-bundle ###
                    # Format described at https://www.doctrine-project.org/projects/doctrine-dbal/en/latest/reference/configuration.html#connecting-using-a-url
                    # For an SQL-HEAVY database, use: "sqlheavy:///%kernel.project_dir%/var/data.db"
                    DATABASE_URL=sqlite:///%kernel.project_dir%/var/data.db
                    ###< doctrine/doctrine-bundle ###
                    EOF,
            ],

            // package.json
            'package_json_conflict' => [
                'filename' => 'package.json',
                'original_recipe' => <<<JSON
                    {
                        "devDependencies": {
                            "@hotwired/stimulus": "^2.0.0",
                            "@symfony/stimulus-bridge": "^3.0.0",
                            "@symfony/webpack-encore": "^1.4.0"
                        }
                    }
                    JSON,
                'updated_recipe' => <<<JSON
                    {
                        "devDependencies": {
                            "@hotwired/stimulus": "^3.0.0",
                            "@symfony/stimulus-bridge": "^3.0.0",
                            "@symfony/webpack-encore": "^1.7.0"
                        }
                    }
                    JSON,
                'in_app' => <<<JSON
                    {
                        "devDependencies": {
                            "@hotwired/stimulus": "^2.1.0",
                            "@symfony/stimulus-bridge": "^3.0.0",
                            "@symfony/webpack-encore": "^1.4.0"
                        }
                    }
                    JSON,
                'expected' => <<<JSON
                    {
                        "devDependencies": {
                    <<<<<<< ours
                            "@hotwired/stimulus": "^2.1.0",
                    =======
                            "@hotwired/stimulus": "^3.0.0",
                    >>>>>>> theirs
                            "@symfony/stimulus-bridge": "^3.0.0",
                            "@symfony/webpack-encore": "^1.7.0"
                        }
                    }
                    JSON,
            ],

            // config/packages/webpack_encore.yaml
            'webpack_encore_added' => [
                'filename' => 'config/packages/webpack_encore.yaml',
                'original_recipe' => null,
                'updated_recipe' => <<<YAML
                    webpack_encore:
                        # The path where Encore is building the assets - i.e. Encore.setOutputPath()
                        output_path: '%kernel.project_dir%/public/build'
                        # If multiple builds are defined (as shown below), you can disable the default build:
                        # output_path: false
                    YAML,
                'in_app' => null,
                'expected' => <<<YAML
                    webpack_encore:
                        # The path where Encore is building the assets - i.e. Encore.setOutputPath()
                        output_path: '%kernel.project_dir%/public/build'
                        # If multiple builds are defined (as shown below), you can disable the default build:
                        # output_path: false
                    YAML,
            ],

            // config/packages/security.yaml
            'security_removed' => [
                'filename' => 'config/packages/security.yaml',
                'original_recipe' => <<<YAML
                    security:
                        password_hashers:
                            Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface: 'auto'
                    YAML,
                'updated_recipe' => null,
                'in_app' => <<<YAML
                    security:
                        password_hashers:
                            Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface: 'auto'
                    YAML,
                'expected' => null,
            ],
        ];

        // calculate the patch, hash & blob from the files for convenience
        // (it's easier than storing those in the test directly)
        foreach ($files as $key => $data) {
            $files[$key] = array_merge(
                $data,
                self::generatePatchData($projectPath.$data['filename'], $data['original_recipe'], $data['updated_recipe'])
            );
        }

        return $files;
    }

    private static function generatePatchData(string $filename, ?string $start, ?string $end): array
    {
        $dir = sys_get_temp_dir().'/_flex_diff';
        if (file_exists($dir)) {
            self::getFilesystem()->remove($dir);
        }
        @mkdir($dir);
        (new Process(['git', 'init'], $dir))->mustRun();
        (new Process(['git', 'config', 'user.name', 'Unit test'], $dir))->mustRun();
        (new Process(['git', 'config', 'user.email', ''], $dir))->mustRun();

        if (!file_exists(\dirname($dir.'/'.$filename))) {
            @mkdir(\dirname($dir.'/'.$filename), 0777, true);
        }

        $hash = null;
        $blob = null;
        if (null !== $start) {
            file_put_contents($dir.'/'.$filename, $start);
            (new Process(['git', 'add', '-A'], $dir))->mustRun();
            (new Process(['git', 'commit', '-m', 'adding file'], $dir))->mustRun();

            $process = (new Process(['git', 'hash-object', $filename], $dir))->mustRun();
            $hash = trim($process->getOutput());
            $blob = (new Process(['git', 'cat-file', 'blob', $hash], $dir))->mustRun()->getOutput();
        }

        if (null === $end) {
            unlink($dir.'/'.$filename);
        } else {
            file_put_contents($dir.'/'.$filename, $end);
        }
        (new Process(['git', 'add', '-A'], $dir))->mustRun();
        $process = (new Process(['git', 'diff', '--cached'], $dir))->mustRun();
        $diff = $process->getOutput();

        return [
            'patch' => $diff,
            'hash' => $hash,
            'blob' => $blob,
        ];
    }

    private static function getFilesystem(): Filesystem
    {
        if (null === self::$filesystem) {
            self::$filesystem = new Filesystem();
        }

        return self::$filesystem;
    }

    public function testGeneratePatchSkipsNewFilesIgnoredByTheProject()
    {
        file_put_contents(FLEX_TEST_DIR.'/.gitignore', "/ignored.txt\n");
        file_put_contents(FLEX_TEST_DIR.'/file1.txt', 'Original contents');
        (new Process(['git', 'init'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.name', '"Flex Updater"'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'config', 'user.email', '""'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'add', '-A'], FLEX_TEST_DIR))->mustRun();
        (new Process(['git', 'commit', '-m', '"original files"'], FLEX_TEST_DIR))->mustRun();

        $patcher = new RecipePatcher(FLEX_TEST_DIR, $this->createStub(IOInterface::class), $this->createStub(Lock::class));

        $patch = $patcher->generatePatch(['file1.txt' => 'Original contents'], ['ignored.txt' => 'New contents', 'file1.txt' => 'Original contents']);
        $this->assertSame('', $patch->getPatch());
    }
}
