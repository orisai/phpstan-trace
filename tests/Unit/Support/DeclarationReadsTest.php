<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\DeclarationReads;
use OriPhpstan\Trace\Support\InstalledPackages;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;

final class DeclarationReadsTest extends PHPStanTestCase
{

	public function testTheFilesAValueIsReadThroughAreFollowed(): void
	{
		self::assertSame(
			[__DIR__ . '/Fixtures/Holder.php', __DIR__ . '/Fixtures/Held.php'],
			$this->reads()->filesOf([__DIR__ . '/Fixtures/Rereader.php']),
		);
	}

	public function testAFileThatOnlyNamesClassesReadsNothing(): void
	{
		self::assertSame([], $this->reads()->filesOf([__DIR__ . '/Fixtures/Heir.php']));
	}

	public function testAFileOfAnInstalledPackageIsNotRead(): void
	{
		$file = (new ReflectionClass(TestCase::class))->getFileName();
		self::assertNotFalse($file);

		self::assertSame([], $this->reads()->filesOf([$file]));
	}

	public function testAFileThatDoesNotParseReadsNothing(): void
	{
		$directory = TempDirectory::path('declaration-reads');
		FileSystem::write($directory . '/broken.php', '<?php const A = B::');

		self::assertSame([], $this->reads()->filesOf([$directory . '/broken.php']));
		FileSystem::delete($directory);
	}

	private function reads(): DeclarationReads
	{
		return new DeclarationReads(self::createReflectionProvider(), self::getParser(), new InstalledPackages());
	}

}
