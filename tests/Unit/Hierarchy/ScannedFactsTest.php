<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy;

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\Hierarchy\ScannedFacts;
use OriPhpstan\Trace\Hierarchy\ScannedFiles;
use OriPhpstan\Trace\Support\ForkedRunner;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use OriPhpstan\Trace\Support\TokenFactsStore;
use PHPStan\Process\CpuCoreCounter;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\ScanExcluders;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;
use function realpath;

final class ScannedFactsTest extends PHPStanTestCase
{

	private const Files = 6;

	private string $directory;

	protected function setUp(): void
	{
		parent::setUp();

		$this->directory = TempDirectory::path('scanned-facts');
		FileSystem::createDir($this->directory . '/src');
		for ($i = 0; $i < self::Files; $i++) {
			FileSystem::write(
				$this->directory . '/src/C' . $i . '.php',
				"<?php\nnamespace App;\nclass C" . $i . ($i === 0 ? '' : ' extends C' . ($i - 1))
					. ' { public function m' . $i . "(): void { \$this->p = 1; } }\n",
			);
		}

		$this->directory = (string) realpath($this->directory);
	}

	protected function tearDown(): void
	{
		FileSystem::delete($this->directory);
	}

	/**
	 * @return iterable<string, array{int}>
	 */
	public static function provideWorkers(): iterable
	{
		yield 'in this process' => [1];
		yield 'in forked workers' => [2];
	}

	/**
	 * @dataProvider provideWorkers
	 */
	public function testEachFileIsTokenisedOnceForBothStores(int $workers): void
	{
		$expectedTokens = new TokenFactsStore();
		$expected = (new ClassHierarchy($this->files(), new HierarchyFactsStore(), $this->testCode()))
			->answer('App\C0', false);

		$runner = $this->runner($workers);
		$hierarchyFacts = new HierarchyFactsStore($this->directory . '/hierarchy');
		$tokens = new TokenFactsStore($this->directory . '/tokens');
		$hierarchy = $this->hierarchy($hierarchyFacts, $tokens, $runner);
		self::assertSame($expected->getDigest(), $hierarchy->answer('App\C0', false)->getDigest());
		self::assertSame($workers > 1 ? $workers : 0, $runner->getForks());
		self::assertSame(self::Files, $hierarchyFacts->tokenisedFiles());
		for ($i = 0; $i < self::Files; $i++) {
			$file = $this->directory . '/src/C' . $i . '.php';
			self::assertSame($expectedTokens->digestOf($file), $tokens->digestOf($file));
			self::assertSame([['App\C' . $i, true]], $tokens->declarationsIn($file));
		}

		self::assertSame(self::Files, $tokens->tokenisedFiles());

		$runner = $this->runner($workers);
		$hierarchyFacts = new HierarchyFactsStore($this->directory . '/hierarchy');
		$tokens = new TokenFactsStore($this->directory . '/tokens');
		$hierarchy = $this->hierarchy($hierarchyFacts, $tokens, $runner);
		self::assertSame($expected->getDigest(), $hierarchy->answer('App\C0', false)->getDigest());
		self::assertSame([['App\C1', true]], $tokens->declarationsIn($this->directory . '/src/C1.php'));
		self::assertSame(0, $runner->getForks());
		self::assertSame(0, $hierarchyFacts->tokenisedFiles());
		self::assertSame(0, $tokens->tokenisedFiles());
	}

	public function testTheHierarchyIsBuiltBeforeAWorkerIsForked(): void
	{
		$facts = new HierarchyFactsStore();
		$runner = new ForkedRunner(
			2,
			'auto',
			self::cores(),
			$this->directory . '/workers',
			'test',
			null,
			new ClassHierarchy($this->files(), $facts, $this->testCode()),
		);
		if ($runner->getWorkers() < 2) {
			self::markTestSkipped('Needs pcntl.');
		}

		self::assertSame(
			['a' => self::Files, 'b' => self::Files],
			$runner->run(['a', 'b'], static fn (): int => $facts->tokenisedFiles(), 2),
		);
	}

	private function hierarchy(
		HierarchyFactsStore $facts,
		TokenFactsStore $tokens,
		ForkedRunner $runner
	): ClassHierarchy
	{
		return new ClassHierarchy(
			$this->files(),
			$facts,
			$this->testCode(),
			null,
			null,
			new ScannedFacts($facts, $tokens, $runner, 1),
		);
	}

	private function runner(int $workers): ForkedRunner
	{
		$runner = new ForkedRunner(
			$workers,
			'auto',
			self::cores(),
			$this->directory . '/workers',
			'test',
		);
		if ($runner->getWorkers() < $workers) {
			self::markTestSkipped('Needs pcntl.');
		}

		return $runner;
	}

	private static function cores(): CpuCoreCounter
	{
		return self::getContainer()->getByType(CpuCoreCounter::class); // @phpstan-ignore phpstanApi.classConstant
	}

	private function files(): ScannedFiles
	{
		return new ScannedFiles([$this->directory . '/src'], ScanExcluders::of());
	}

	private function testCode(): TestCode
	{
		return new TestCode(
			null,
			[],
			new PackageType('closed'),
			ProjectInstalledVersions::fromRawData([], 'none'),
			$this->directory,
		);
	}

}
