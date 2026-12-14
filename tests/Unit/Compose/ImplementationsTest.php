<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Compose;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Hierarchy\ClassHierarchyValueExtension;
use OriPhpstan\Trace\Hierarchy\Finality;
use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\Hierarchy\ScannedFiles;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use OriPhpstan\Trace\VendorBoundary;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Toolkit\ScanExcluders;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App\Doubled;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App\Painter;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App\Shape;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App\Single;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\App\Studio;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Implementations\Many\Many;
use Tests\OriPhpstan\Trace\Unit\MarkState;
use Tests\OriPhpstan\Trace\Unit\TracedValueHooks;
use function array_map;
use function assert;
use function basename;
use function implode;
use function realpath;
use function sort;
use function strlen;
use function strncmp;
use function strtolower;

/**
 * A call of an abstract method in a closed project runs the implementation of each concrete subclass the class hierarchy
 * knows, as that class (Composer::followImplementations()); elsewhere it is traced as without the class hierarchy.
 */
final class ImplementationsTest extends PHPStanTestCase
{

	private const FIXTURES = __DIR__ . '/../Fixtures/Implementations';

	public function testAClosedProjectJoinsTheImplementationsEnteredAsTheirClasses(): void
	{
		[$marks, $entered, $composer] = $this->trace(Shape::class, 'run', $this->finality('closed', true));

		self::assertSame(
			'circle (maybe), circleDetail (maybe), end, square (maybe), start, triangle (maybe)',
			$marks,
		);
		self::assertSame(5, $entered);
		self::assertSame(
			[[ClassHierarchyValueExtension::class, strtolower(Shape::class) . Finality::TESTS]],
			$composer->getValueDependencies(),
		);
		self::assertSame(['Circle.php', 'Shape.php', 'Square.php', 'Triangle.php'], self::readFiles($composer));
	}

	public function testAnOpenProjectOrNoHierarchyFollowsTheCallAsBefore(): void
	{
		foreach ([$this->finality('open', true), null] as $finality) {
			[$marks, $entered, $composer] = $this->trace(Shape::class, 'run', $finality);

			self::assertSame('end, start', $marks);
			self::assertSame(1, $entered);
			self::assertSame([], $composer->getValueDependencies());
		}
	}

	public function testANonAbstractMethodKeepsItsOwnBody(): void
	{
		foreach ([$this->finality('closed', true), $this->finality('open', true), null] as $finality) {
			[$marks, $entered] = $this->trace(Shape::class, 'described', $finality);

			self::assertSame('shapeDescribe', $marks);
			self::assertSame(2, $entered);
		}
	}

	public function testOneImplementationRunsForCertainUnlessACountedDoubleMayReplaceIt(): void
	{
		self::assertSame('only', $this->trace(Single::class, 'run', $this->finality('closed', true))[0]);
		self::assertSame('only', $this->trace(Doubled::class, 'run', $this->finality('closed', false))[0]);
		self::assertSame('only (maybe)', $this->trace(Doubled::class, 'run', $this->finality('closed', true))[0]);
	}

	public function testAReceiverTypedAsAnInterfaceJoinsItsImplementations(): void
	{
		$hooks = new TracedValueHooks(['painter' => $this->createReflectionProvider()->getClass(Painter::class)]);

		self::assertSame(
			'brush:T (maybe), roller:T (maybe)',
			$this->trace(Studio::class, 'work', $this->finality('closed', true), $hooks)[0],
		);
		self::assertSame(
			'opaque:unreadable:' . Painter::class . '::paint():T',
			$this->trace(Studio::class, 'work', $this->finality('open', true), $hooks)[0],
		);
	}

	public function testPastTheCapTheCallIsFollowedAsBefore(): void
	{
		[$marks, $entered, $composer] = $this->trace(Many::class, 'run', $this->finality('closed', true));

		self::assertSame('', $marks);
		self::assertSame(1, $entered);
		self::assertSame(
			[[ClassHierarchyValueExtension::class, strtolower(Many::class) . Finality::TESTS]],
			$composer->getValueDependencies(),
		);
	}

	/** Adding an implementation moves the value the trace depends on and the trace enters it; removing it moves both back. */
	public function testAnImplementationAddedOrRemovedMovesTheDependencyAndTheJoin(): void
	{
		$without = $this->finality('closed', true, [self::FIXTURES . '/App/Triangle.php']);
		$with = $this->finality('closed', true);

		[$marksWithout, $enteredWithout, $composerWithout] = $this->trace(Shape::class, 'run', $without);
		[$marksWith, $enteredWith] = $this->trace(Shape::class, 'run', $with);

		self::assertSame('circle (maybe), circleDetail (maybe), end, square (maybe), start', $marksWithout);
		self::assertSame(4, $enteredWithout);
		self::assertSame(5, $enteredWith);
		self::assertStringContainsString('triangle (maybe)', $marksWith);

		$key = $composerWithout->getValueDependencies()[0][1];
		$before = (new ClassHierarchyValueExtension($this->hierarchy('closed', [self::FIXTURES . '/App/Triangle.php'])))
			->getValue($key);
		$after = (new ClassHierarchyValueExtension($this->hierarchy('closed')))->getValue($key);
		$removed = (new ClassHierarchyValueExtension(
			$this->hierarchy('closed', [self::FIXTURES . '/App/Triangle.php']),
		))
			->getValue($key);
		self::assertNotSame($before, $after);
		self::assertSame($before, $removed);
	}

	/**
	 * @param class-string $class
	 * @return array{string, int, Composer}
	 */
	private function trace(string $class, string $method, ?Finality $finality, ?TracedValueHooks $hooks = null): array
	{
		$reflectionProvider = $this->createReflectionProvider();
		$root = realpath(__DIR__ . '/../Fixtures');
		self::assertNotFalse($root);

		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$composer = new Composer(
			$reflectionProvider,
			new MethodSummaries($parser),
			new CallResolver(),
			new VendorBoundary(static fn (string $file): bool => strncmp($file, $root, strlen($root)) === 0),
			$hooks ?? new TracedValueHooks(),
			$reflectionProvider->getClass($class),
		);
		$composer->followImplementations($finality);

		$flow = $composer->invokeNamed($method, [new PathState([], new MarkState([]))]);
		$joined = null;
		foreach ($flow->buckets() as $bucket) {
			foreach ($flow->states($bucket) as $state) {
				$joined = $joined === null ? $state->getDomain() : $joined->joinedWith($state->getDomain(), '');
			}
		}

		assert($joined instanceof MarkState);
		$marks = [];
		foreach ($joined->getMarks() as $mark => $certainty) {
			$marks[] = $mark . ($certainty === 'always' ? '' : ' (maybe)');
		}

		sort($marks);

		return [implode(', ', $marks), $composer->getBodiesEntered(), $composer];
	}

	/**
	 * @return list<string>
	 */
	private static function readFiles(Composer $composer): array
	{
		$files = array_map(static fn (string $file): string => basename($file), $composer->getReadFiles());
		sort($files);

		return $files;
	}

	/**
	 * @param 'closed'|'open' $projectType
	 * @param list<string> $excluded
	 */
	private function finality(string $projectType, bool $countTestDoubles, array $excluded = []): Finality
	{
		$packageType = new PackageType($projectType);

		return new Finality(
			$packageType,
			$this->hierarchy($projectType, $excluded),
			$this->createReflectionProvider(),
			$this->testCode($packageType),
			$countTestDoubles,
		);
	}

	/**
	 * @param 'closed'|'open' $projectType
	 * @param list<string> $excluded
	 */
	private function hierarchy(string $projectType, array $excluded = []): ClassHierarchy
	{
		return new ClassHierarchy(
			new ScannedFiles(
				[self::FIXTURES . '/App', self::FIXTURES . '/Many', self::FIXTURES . '/Tests'],
				ScanExcluders::of(['analyseAndScan' => $excluded]),
			),
			new HierarchyFactsStore(),
			$this->testCode(new PackageType($projectType)),
		);
	}

	private function testCode(PackageType $packageType): TestCode
	{
		return new TestCode(
			null,
			[self::FIXTURES . '/Tests'],
			$packageType,
			ProjectInstalledVersions::fromRawData([], 'none'),
			self::FIXTURES,
		);
	}

}
