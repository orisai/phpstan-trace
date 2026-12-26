<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\ProjectPaths;
use OriPhpstan\Trace\Support\FileHashes;
use OriPhpstan\Trace\Support\FileReplacement;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use OriPhpstan\Trace\Support\TokenFactsStore;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function array_column;
use function mkdir;
use function realpath;
use function sha1_file;
use function symlink;

final class FileReplacementTest extends BaseTestCase
{

	private string $dir;

	private string $file;

	private string $copy;

	private string $other;

	protected function setUp(): void
	{
		parent::setUp();

		$dir = TempDirectory::path('file-replacement');
		mkdir($dir, 0777, true);
		$this->dir = (string) realpath($dir);
		$this->file = $this->dir . '/src/File.php';
		$this->copy = $this->dir . '/editor/copy.php';
		$this->other = $this->dir . '/src/Other.php';
		FileSystem::write($this->file, '<?php class Saved {}');
		FileSystem::write($this->copy, '<?php class Edited {}');
		FileSystem::write($this->other, '<?php class Other {}');
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->dir);

		parent::tearDown();
	}

	public function testOutsideOfTheEditorModeEveryFileIsItself(): void
	{
		foreach ([new FileReplacement(), new FileReplacement($this->file), new FileReplacement(
			null,
			$this->copy,
		)] as $none) {
			self::assertNull($none->getCopy());
			self::assertFalse($none->isChanged());
			self::assertNull($none->identityOf($this->file));
			self::assertSame($this->file, $none->toProject($this->file));
			self::assertSame($this->copy, $none->toProject($this->copy));
			self::assertSame($this->file, $none->toAnalysed($this->file));
			self::assertSame([$this->file, $this->copy], $none->analysedFiles([$this->file, $this->copy]));
			self::assertSame($this->dir . '/src', $none->directoryOf($this->file));
			self::assertNull($none->directoryOf($this->dir . '/absent.php'));
		}
	}

	public function testTheCopyIsReadInsteadOfItsFileAndNamedAsIt(): void
	{
		$replacement = new FileReplacement($this->file, $this->copy);

		self::assertSame($this->copy, $replacement->getCopy());
		self::assertTrue($replacement->isChanged());
		self::assertSame($this->copy, $replacement->toAnalysed($this->file));
		self::assertSame($this->file, $replacement->toProject($this->copy));
		self::assertSame($this->other, $replacement->toAnalysed($this->other));
		self::assertSame($this->other, $replacement->toProject($this->other));
		self::assertSame($this->dir . '/src', $replacement->directoryOf($this->copy));
		self::assertSame(
			[$this->copy, $this->other],
			$replacement->analysedFiles([$this->file, $this->copy, $this->other]),
		);
	}

	public function testAPathThroughASymlinkIsTheSameFile(): void
	{
		symlink($this->dir . '/src', $this->dir . '/linked');
		symlink($this->dir . '/editor', $this->dir . '/open');
		$replacement = new FileReplacement($this->dir . '/linked/File.php', $this->dir . '/open/copy.php');

		self::assertSame($this->dir . '/linked/File.php', $replacement->toProject($this->copy));
		self::assertSame($this->dir . '/open/copy.php', $replacement->toAnalysed($this->file));
		self::assertSame($this->dir . '/src', $replacement->directoryOf($this->copy));
	}

	public function testACopyOfTheSameContentLeavesTheFileItself(): void
	{
		FileSystem::write($this->copy, '<?php class Saved {}');
		$replacement = new FileReplacement($this->file, $this->copy);

		self::assertFalse($replacement->isChanged());
		self::assertSame($this->file, $replacement->toAnalysed($this->file));
		self::assertNull($replacement->identityOf($this->file));
		self::assertNotNull($replacement->identityOf($this->copy));
		self::assertSame($this->file, $replacement->toProject($this->copy));
		self::assertSame([$this->file], $replacement->analysedFiles([$this->file, $this->copy]));
	}

	public function testAKeptAnswerOfTheCopyIsNeverTheOneOfASavedFile(): void
	{
		$hashes = new FileHashes(new FileReplacement($this->file, $this->copy));
		$edited = $hashes->of($this->file);

		self::assertNotContains($edited, [sha1_file($this->file), sha1_file($this->copy), '']);
		self::assertSame($edited, $hashes->of($this->copy));
		self::assertSame(sha1_file($this->copy), $hashes->ofContent($this->file));
		self::assertSame(sha1_file($this->other), $hashes->of($this->other));

		FileSystem::write($this->file, '<?php class Edited {}');
		self::assertSame(sha1_file($this->file), (new FileHashes())->of($this->file));
		self::assertNotSame($edited, (new FileHashes())->of($this->file));
	}

	public function testAnotherEditIsAnotherAnswer(): void
	{
		$first = (new FileReplacement($this->file, $this->copy))->identityOf($this->file);
		FileSystem::write($this->copy, '<?php class EditedAgain {}');

		self::assertNotSame($first, (new FileReplacement($this->file, $this->copy))->identityOf($this->file));
	}

	public function testTheCopyOfAFirstPartyFileIsFirstParty(): void
	{
		$paths = [$this->dir . '/src'];
		$replacement = new FileReplacement($this->file, $this->copy);

		self::assertSame([...$paths, $this->copy], (new ProjectPaths($paths, $replacement))->firstParty());
		self::assertSame($paths, (new ProjectPaths($paths, $replacement))->configured());
		self::assertSame($paths, (new ProjectPaths($paths))->firstParty());
		self::assertSame(
			[$this->dir . '/lib'],
			(new ProjectPaths([$this->dir . '/lib'], $replacement))->firstParty(),
		);
	}

	public function testTheCopyOfATestIsTestCode(): void
	{
		$installed = ProjectInstalledVersions::fromRawData([], 'none');
		$replacement = new FileReplacement($this->file, $this->copy);
		$tests = [$this->dir . '/src'];

		self::assertTrue(
			(new TestCode(null, $tests, new PackageType('closed'), $installed, $this->dir, $replacement))->isTest(
				$this->copy,
			),
		);
		self::assertFalse(
			(new TestCode(null, $tests, new PackageType('closed'), $installed, $this->dir))->isTest($this->copy),
		);
	}

	public function testTheFactsOfTheFileAreThoseOfTheCopyAndTheStoresKeepNoneOfThemForTheFile(): void
	{
		$store = $this->dir . '/store';
		self::assertSame(['Saved'], $this->declared(new FileHashes()));
		self::assertSame(['Edited'], $this->declared(new FileHashes(new FileReplacement($this->file, $this->copy))));
		self::assertSame(['Saved'], $this->declared(new FileHashes()));

		$saved = (new HierarchyFactsStore($store))->factsOf($this->file);
		$editor = new HierarchyFactsStore($store, new FileHashes(new FileReplacement($this->file, $this->copy)));
		self::assertNotSame($saved, $editor->factsOf($this->copy));
		$editor->flush();
		self::assertSame($saved, (new HierarchyFactsStore($store))->factsOf($this->file));
	}

	/**
	 * @return list<string>
	 */
	private function declared(FileHashes $hashes): array
	{
		$store = new TokenFactsStore($this->dir . '/store', $hashes);
		$declarations = $store->declarationsIn($this->file);
		$store->flush();

		return array_column($declarations, 0);
	}

}
