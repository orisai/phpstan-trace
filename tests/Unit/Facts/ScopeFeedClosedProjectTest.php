<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ScopeFeed;
use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Hierarchy\Finality;
use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\Hierarchy\ScannedFiles;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use PHPStan\DependencyInjection\Container;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\OriPhpstan\Trace\Toolkit\ScanExcluders;

// The listed side effects of a callee a closed project's class hierarchy binds (Hierarchy\Finality): a method of a
// non-final project class no scanned subclass overrides.
/**
 * @extends RuleTestCase<ScopeFeedProbeRule>
 */
final class ScopeFeedClosedProjectTest extends RuleTestCase
{

	private const FIXTURES = __DIR__ . '/Fixtures/ScopeFeed/Closed';

	private string $projectType = 'closed';

	// $moment: no subclass; $overridden: a subclass overrides add(); $kept: a subclass not overriding add(); $sealed: final.
	public function testAClosedProjectBindsAMethodNoSubclassOverrides(): void
	{
		require_once self::FIXTURES . '/classes.php';
		$this->analyse([self::FIXTURES . '/calls.php'], [
			['stops syntax end@7:certain, scope end@7:certain; scoped yes', 7],
			['call add: resolved, returns (0 byValue read certain write never)', 18],
			['call add: resolved, returns (0 byValue read certain write never)', 19],
			['call add: resolved, returns (0 byValue read certain write never)', 20],
			['call add: resolved, returns (0 byValue read certain write never)', 21],
			['call dumpModifications: unresolved, returns ()', 22],
			[
				'events $a: argument@18:never sideEffectsClosedProject, unknownCode@18:possible, unknownCode@19:possible,'
				. ' unknownCode@20:possible, unknownCode@21:possible',
				22,
			],
			[
				'events $b: unknownCode@18:possible, argument@19:possible unknown, unknownCode@19:possible,'
				. ' unknownCode@20:possible, unknownCode@21:possible',
				22,
			],
			[
				'events $c: unknownCode@18:possible, unknownCode@19:possible, argument@20:never sideEffectsClosedProject,'
				. ' unknownCode@20:possible, unknownCode@21:possible',
				22,
			],
			[
				'events $d: unknownCode@18:possible, unknownCode@19:possible, unknownCode@20:possible,'
				. ' argument@21:never sideEffects, unknownCode@21:possible',
				22,
			],
		]);
	}

	public function testALibraryBindsByKeywordOnly(): void
	{
		$this->projectType = 'open';
		require_once self::FIXTURES . '/classes.php';
		$this->analyse([self::FIXTURES . '/calls.php'], [
			['stops syntax end@7:certain, scope end@7:certain; scoped yes', 7],
			['call add: resolved, returns (0 byValue read certain write never)', 18],
			['call add: resolved, returns (0 byValue read certain write never)', 19],
			['call add: resolved, returns (0 byValue read certain write never)', 20],
			['call add: resolved, returns (0 byValue read certain write never)', 21],
			['call dumpModifications: unresolved, returns ()', 22],
			[
				'events $a: argument@18:possible unknown, unknownCode@18:possible, unknownCode@19:possible,'
				. ' unknownCode@20:possible, unknownCode@21:possible',
				22,
			],
			[
				'events $b: unknownCode@18:possible, argument@19:possible unknown, unknownCode@19:possible,'
				. ' unknownCode@20:possible, unknownCode@21:possible',
				22,
			],
			[
				'events $c: unknownCode@18:possible, unknownCode@19:possible, argument@20:possible unknown,'
				. ' unknownCode@20:possible, unknownCode@21:possible',
				22,
			],
			[
				'events $d: unknownCode@18:possible, unknownCode@19:possible, unknownCode@20:possible,'
				. ' argument@21:never sideEffects, unknownCode@21:possible',
				22,
			],
		]);
	}

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/../../../extension.neon'];
	}

	protected function getRule(): Rule
	{
		$packageType = new PackageType($this->projectType === 'closed' ? 'closed' : 'open');
		$testCode = new TestCode(null, [], $packageType, ProjectInstalledVersions::fromRawData([], 'none'), __DIR__);

		return new ScopeFeedProbeRule(
			new ScopeFeed(
				$this->createReflectionProvider(),
				self::getContainer()->getByType(Container::class),
				false,
				new Finality(
					$packageType,
					new ClassHierarchy(
						new ScannedFiles([self::FIXTURES], ScanExcluders::of()),
						new HierarchyFactsStore(),
						$testCode,
					),
					$this->createReflectionProvider(),
					$testCode,
					true,
				),
			),
		);
	}

}
