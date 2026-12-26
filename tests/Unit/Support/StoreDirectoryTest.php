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

	/**
	 * @param class-string<TokenFactsStore|HierarchyFactsStore> $class
	 *
	 * @dataProvider provideStores
	 */
	public function testAStoreKeepsWhatAnotherProcessWroteAfterItWasRead(string $class): void
	{
		FileSystem::write($this->root . '/B.php', "<?php\nfinal class B {}\n");
		$first = new $class($this->root . '/store');
		self::assertFalse($first->holds($this->root . '/A.php'));
		$second = new $class($this->root . '/store');
		self::compute($second, $this->root . '/B.php');
		$second->flush();
		self::compute($first, $this->root . '/A.php');
		$first->flush();

		$later = new $class($this->root . '/store');
		self::assertTrue($later->holds($this->root . '/A.php'));
		self::assertTrue($later->holds($this->root . '/B.php'));
	}

	/**
	 * @param class-string<TokenFactsStore|HierarchyFactsStore> $class
	 *
	 * @dataProvider provideStores
	 */
	public function testAStoreIsReadAndWrittenUnderItsLock(string $class): void
	{
		$store = new $class($this->rivals . '/store');
		self::compute($store, $this->root . '/A.php');
		RivalDirectories::takeOpened();
		$store->flush();

		self::assertSame([true, true], RivalDirectories::takeOpened(), 'the store read and the store written');
	}

	/**
	 * @return iterable<string, array{class-string<TokenFactsStore|HierarchyFactsStore>}>
	 */
	public static function provideStores(): iterable
	{
		yield 'token facts' => [TokenFactsStore::class];
		yield 'hierarchy facts' => [HierarchyFactsStore::class];
	}

	/**
	 * @param TokenFactsStore|HierarchyFactsStore $store
	 */
	private static function compute(object $store, string $file): void
	{
		if ($store instanceof TokenFactsStore) {
			$store->digestOf($file);
		} else {
			$store->factsOf($file);
		}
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
