<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\FileHashes;
use OriPhpstan\Trace\Support\FileNames;
use PHPStan\Cache\Cache;
use PHPStan\Cache\MemoryCacheStorage;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;

final class FileNamesTest extends PHPStanTestCase
{

	private string $file;

	protected function setUp(): void
	{
		parent::setUp();
		$this->file = TempDirectory::path('file-names') . '/names.php';
	}

	protected function tearDown(): void
	{
		FileSystem::delete(TempDirectory::path('file-names'));
		parent::tearDown();
	}

	public function testTheNamesAreReadOnceForAContent(): void
	{
		$cache = new Cache(new MemoryCacheStorage());
		FileSystem::write($this->file, '<?php function f(Typed $a) { new Used(); }');
		$names = new FileNames(self::getParser(), new FileHashes(), $cache);
		self::assertSame(['class Typed' => false, 'class Used' => false], $names->in($this->file));
		self::assertSame(['class Typed' => false], $names->inDeclarationsOf($this->file));

		$unread = $this->createMock(Parser::class);
		$unread->expects(self::never())->method('parseFile');
		$kept = new FileNames($unread, new FileHashes(), $cache);
		self::assertSame($names->in($this->file), $kept->in($this->file));
		self::assertSame($names->inDeclarationsOf($this->file), $kept->inDeclarationsOf($this->file));

		FileSystem::write($this->file, '<?php new Edited();');
		self::assertSame(
			['class Edited' => false],
			(new FileNames(self::getParser(), new FileHashes(), $cache))->in($this->file),
		);
	}

	public function testAFileThatIsMissingOrDoesNotParseNamesNothing(): void
	{
		$names = new FileNames(self::getParser(), new FileHashes(), new Cache(new MemoryCacheStorage()));
		FileSystem::write($this->file, '<?php new Broken(');

		self::assertSame([], $names->in($this->file));
		self::assertSame([], $names->in($this->file . '.missing'));
	}

}
