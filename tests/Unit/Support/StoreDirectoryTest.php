<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\Support\ComputedOnce;
use OriPhpstan\Trace\Support\StoreDirectory;
use OriPhpstan\Trace\Support\TokenFactsStore;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use Tests\OriPhpstan\Trace\Unit\Support\Rivals\RivalDirectories;
use function glob;
use function is_dir;

/**
 * Processes writing the first entries of a store at the same time create its directory together, and none loses them.
 */
final class StoreDirectoryTest extends BaseTestCase
{

	private string $root;

	private string $rivals;

	protected function setUp(): void
	{
		parent::setUp();
		$this->root = TempDirectory::path('store-directory');
		FileSystem::createDir($this->root);
		FileSystem::write($this->root . '/A.php', "<?php\nfinal class A {}\n");
		$this->rivals = RivalDirectories::register($this->root);
	}

	protected function tearDown(): void
	{
		RivalDirectories::unregister();
		FileSystem::delete($this->root);
		parent::tearDown();
	}

	public function testMissingLevelsAreCreated(): void
	{
		self::assertTrue(StoreDirectory::create($this->root . '/a/b'));
		self::assertTrue(is_dir($this->root . '/a/b'));
		self::assertTrue(StoreDirectory::create($this->root . '/a/b'));
	}

	public function testLevelsAnotherProcessCreatesFirstAreNoFailure(): void
	{
		self::assertTrue(StoreDirectory::create($this->rivals . '/a/b/c'));
		self::assertTrue(is_dir($this->root . '/a/b/c'));
	}

	public function testADirectoryBelowAFileCannotBeCreated(): void
	{
		self::assertFalse(StoreDirectory::create($this->root . '/A.php/a/b'));
	}

	public function testTheFirstTokenFactsAreKept(): void
	{
		$store = new TokenFactsStore($this->rivals . '/tokens/store');
		$digest = $store->digestOf($this->root . '/A.php');
		$store->flush();

		$later = new TokenFactsStore($this->rivals . '/tokens/store');
		self::assertSame($digest, $later->digestOf($this->root . '/A.php'));
		self::assertSame(0, $later->tokenisedFiles());
	}

	public function testTheFirstHierarchyFactsAreKept(): void
	{
		$store = new HierarchyFactsStore($this->rivals . '/hierarchy/store');
		$facts = $store->factsOf($this->root . '/A.php');
		$store->flush();

		$later = new HierarchyFactsStore($this->rivals . '/hierarchy/store');
		self::assertEquals($facts, $later->factsOf($this->root . '/A.php'));
		self::assertSame(0, $later->tokenisedFiles());
	}

	public function testTheFirstValueComputedOnceIsLocked(): void
	{
		(new ComputedOnce($this->rivals . '/locks/store'))->get(
			'key',
			static fn (): ?array => null,
			static fn (): int => 1,
		);

		self::assertCount(1, (array) glob($this->root . '/locks/store/*.lock'));
	}

}
