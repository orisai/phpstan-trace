<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\Hierarchy\ScannedFiles;
use OriPhpstan\Trace\Support\AbsentDeclarationsRule;
use OriPhpstan\Trace\Support\AbsentSymbols;
use OriPhpstan\Trace\Support\ClassAncestors;
use OriPhpstan\Trace\Support\FileHashes;
use OriPhpstan\Trace\Support\InstalledPackages;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use PHPStan\Cache\Cache;
use PHPStan\Cache\MemoryCacheStorage;
use PHPStan\Rules\Rule;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\ScanExcluders;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function array_keys;

final class ClassAncestorsTest extends PHPStanTestCase
{

	private string $directory;

	protected function setUp(): void
	{
		parent::setUp();
		$this->directory = TempDirectory::path('declared-classes');
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
		parent::tearDown();
	}

	public function testTheAncestorsAreToldWithoutPhpstan(): void
	{
		$cache = new Cache(new MemoryCacheStorage());
		foreach (['computed', 'kept'] as $answer) {
			$classes = $this->classes($cache);

			self::assertSame([PHPStanTestCase::class], $classes->ancestorsOf(self::class), $answer);
			self::assertSame([Rule::class], $classes->ancestorsOf(AbsentDeclarationsRule::class), $answer);
			self::assertSame([], $classes->ancestorsOf(Assert::class), $answer);
			self::assertSame([Fixtures\Holder::class], $classes->ancestorsOf(Fixtures\Heir::class), $answer);
		}
	}

	public function testAClassOfAScannedFileNeedsNoAutoloader(): void
	{
		FileSystem::write($this->directory . '/legacy.php', '<?php class Legacy_Page extends Legacy_Base {}');

		self::assertSame(['Legacy_Base'], $this->classes()->ancestorsOf('Legacy_Page'));
	}

	public function testAClassOnlyPhpstanFindsIsNotTold(): void
	{
		$classes = $this->classes();

		self::assertNull($classes->ancestorsOf('stdClass'));
		self::assertNull($classes->ancestorsOf('AbsentEverywhere'));
		self::assertNull($classes->ancestorsOf('PHPUnit\Framework\testcase'));
	}

	public function testAnAbsentAncestorIsFoundTheSameWay(): void
	{
		$symbols = new AbsentSymbols(
			self::createReflectionProvider(),
			self::getParser(),
			new InstalledPackages(),
			null,
			null,
			$this->classes(),
		);

		self::assertSame(
			['class ' . __NAMESPACE__ . '\Fixtures\AbsentParent'],
			array_keys(
				$symbols->among(['class ' . Fixtures\Heir::class, 'class ' . TestCase::class, 'class stdClass']),
			),
		);
	}

	private function classes(?Cache $cache = null): ClassAncestors
	{
		$hashes = new FileHashes();

		return new ClassAncestors(
			new ClassHierarchy(
				new ScannedFiles([$this->directory], ScanExcluders::of()),
				new HierarchyFactsStore(null, $hashes, 'test'),
				new TestCode(
					null,
					[],
					new PackageType('closed'),
					ProjectInstalledVersions::fromRawData([], 'none'),
					$this->directory,
				),
			),
			$hashes,
			$cache,
		);
	}

}
