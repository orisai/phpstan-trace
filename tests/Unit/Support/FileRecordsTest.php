<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\FileHashes;
use OriPhpstan\Trace\Support\FileRecords;
use OriPhpstan\Trace\Support\FileReplacement;
use OriPhpstan\Trace\Support\InstalledPackages;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function sha1_file;

final class FileRecordsTest extends BaseTestCase
{

	private const Code = '<?php function a(): int { return 1; }';

	private const EditedBody = '<?php function a(): int { return 2; }';

	private const EditedDeclaration = '<?php function a(): float { return 1; }';

	private string $file;

	protected function setUp(): void
	{
		parent::setUp();

		$this->file = TempDirectory::path('file-records') . '/A.php';
		FileSystem::write($this->file, self::Code);
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->file);

		parent::tearDown();
	}

	public function testARecordOfTheContentHoldsWhileTheContentDoes(): void
	{
		$record = $this->records()->ofContent($this->file);
		self::assertSame(sha1_file($this->file), $record);
		self::assertTrue($this->records()->isCurrent($this->file, $record));

		FileSystem::write($this->file, self::EditedBody);
		self::assertFalse($this->records()->isCurrent($this->file, $record));
	}

	public function testARecordOfTheDeclarationsHoldsWhileTheyDo(): void
	{
		$record = $this->records()->ofDeclarations($this->file);
		self::assertTrue($this->records()->isCurrent($this->file, $record));

		FileSystem::write($this->file, self::EditedBody);
		self::assertTrue($this->records()->isCurrent($this->file, $record));
		self::assertFalse($this->records(true)->isCurrent($this->file, $record));

		FileSystem::write($this->file, self::EditedDeclaration);
		self::assertFalse($this->records()->isCurrent($this->file, $record));

		FileSystem::delete($this->file);
		self::assertFalse($this->records()->isCurrent($this->file, $record));
	}

	public function testAFileWhoseDeclarationsABodyMayTellIsRecordedByItsContent(): void
	{
		self::assertSame(sha1_file($this->file), $this->records(true)->ofDeclarations($this->file));

		FileSystem::write($this->file, '<?php trait T { function a() { return 1; } }');
		self::assertSame(sha1_file($this->file), $this->records()->ofDeclarations($this->file));

		FileSystem::delete($this->file);
		self::assertSame('', $this->records()->ofDeclarations($this->file));
		self::assertTrue($this->records()->isCurrent($this->file, ''));
	}

	public function testAFileOfAnInstalledPackageIsRecordedByItsContent(): void
	{
		$file = (string) (new ReflectionClass(TestCase::class))->getFileName();

		self::assertSame(sha1_file($file), $this->records()->ofDeclarations($file));
	}

	public function testWhatTheEditedCopyDeclaresIsComparedAndNeverRecorded(): void
	{
		$saved = $this->records()->ofDeclarations($this->file);
		$copy = TempDirectory::path('file-records') . '/Copy.php';
		foreach ([self::EditedBody => true, self::EditedDeclaration => false] as $code => $current) {
			FileSystem::write($copy, $code);
			$replacement = new FileReplacement($this->file, $copy);
			foreach ([$this->file, $copy] as $file) {
				$edited = $this->records(false, $replacement)->ofDeclarations($file);
				self::assertSame($replacement->identityOf($file), $edited, 'the copy has its own __DIR__');
				self::assertTrue($this->records(false, $replacement)->isCurrent($file, $edited));
				self::assertFalse($this->records()->isCurrent($file, $edited));
			}

			self::assertSame($current, $this->records(false, $replacement)->isCurrent($this->file, $saved));
			self::assertFalse(
				$this->records(false, $replacement)->isCurrent($this->file, (string) sha1_file($this->file)),
			);
		}

		FileSystem::delete($copy);
	}

	public function testTheContentWinsOverTheDeclarations(): void
	{
		$content = $this->records()->ofContent($this->file);
		$declarations = $this->records()->ofDeclarations($this->file);

		self::assertSame($content, FileRecords::join($content, $declarations));
		self::assertSame($content, FileRecords::join($declarations, $content));
		self::assertSame($declarations, FileRecords::join($declarations, $declarations));
	}

	private function records(bool $constructorsInferred = false, ?FileReplacement $replacement = null): FileRecords
	{
		return new FileRecords(
			new FileHashes($replacement),
			new InstalledPackages(),
			$constructorsInferred,
		);
	}

}
