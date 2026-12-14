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

/**
 * The listed side effects of a callee a closed project's class hierarchy binds (Hierarchy\Finality): a method of a
 * non-final project class no scanned subclass overrides.
 *
 * @extends RuleTestCase<ScopeFeedProbeRule>
 */
final class ScopeFeedClosedProjectTest extends RuleTestCase
{

	private const FIXTURES = __DIR__ . '/Fixtures/ScopeFeed/Closed';

	private string $projectType = 'closed';

	/**
	 * $moment: no subclass; $overridden: a subclass overrides add(); $kept: a subclass not overriding add(); $sealed: final;
	 * $abstractOverridden, $abstractKept: abstract classes, a subclass overriding add() and one not overriding it.
	 */
	public function testAClosedProjectBindsAMethodNoSubclassOverrides(): void
	{
		require_once self::FIXTURES . '/classes.php';
		$this->analyse([self::FIXTURES . '/calls.php'], [
			['stops syntax end@7:certain, scope end@7:certain; scoped yes', 7],
			['call add: resolved, returns (0 byValue read certain write never)', 22],
			['call add: resolved, returns (0 byValue read certain write never)', 23],
			['call add: resolved, returns (0 byValue read certain write never)', 24],
			['call add: resolved, returns (0 byValue read certain write never)', 25],
			['call add: resolved, returns (0 byValue read certain write never)', 26],
			['call add: resolved, returns (0 byValue read certain write never)', 27],
			['call dumpModifications: unresolved, returns ()', 28],
			[
				'events $a: argument@22:never sideEffectsClosedProject, unknownCode@22:possible, unknownCode@23:possible,'
				. ' unknownCode@24:possible, unknownCode@25:possible, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $b: unknownCode@22:possible, argument@23:possible unknown, unknownCode@23:possible,'
				. ' unknownCode@24:possible, unknownCode@25:possible, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $c: unknownCode@22:possible, unknownCode@23:possible, argument@24:never sideEffectsClosedProject,'
				. ' unknownCode@24:possible, unknownCode@25:possible, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $d: unknownCode@22:possible, unknownCode@23:possible, unknownCode@24:possible,'
				. ' argument@25:never sideEffects, unknownCode@25:possible, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $e: unknownCode@22:possible, unknownCode@23:possible, unknownCode@24:possible,'
				. ' unknownCode@25:possible, argument@26:possible unknown, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $f: unknownCode@22:possible, unknownCode@23:possible, unknownCode@24:possible,'
				. ' unknownCode@25:possible, unknownCode@26:possible, argument@27:never sideEffectsClosedProject, unknownCode@27:possible',
				28,
			],
		]);
	}

	public function testALibraryBindsByKeywordOnly(): void
	{
		$this->projectType = 'open';
		require_once self::FIXTURES . '/classes.php';
		$this->analyse([self::FIXTURES . '/calls.php'], [
			['stops syntax end@7:certain, scope end@7:certain; scoped yes', 7],
			['call add: resolved, returns (0 byValue read certain write never)', 22],
			['call add: resolved, returns (0 byValue read certain write never)', 23],
			['call add: resolved, returns (0 byValue read certain write never)', 24],
			['call add: resolved, returns (0 byValue read certain write never)', 25],
			['call add: resolved, returns (0 byValue read certain write never)', 26],
			['call add: resolved, returns (0 byValue read certain write never)', 27],
			['call dumpModifications: unresolved, returns ()', 28],
			[
				'events $a: argument@22:possible unknown, unknownCode@22:possible, unknownCode@23:possible,'
				. ' unknownCode@24:possible, unknownCode@25:possible, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $b: unknownCode@22:possible, argument@23:possible unknown, unknownCode@23:possible,'
				. ' unknownCode@24:possible, unknownCode@25:possible, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $c: unknownCode@22:possible, unknownCode@23:possible, argument@24:possible unknown,'
				. ' unknownCode@24:possible, unknownCode@25:possible, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $d: unknownCode@22:possible, unknownCode@23:possible, unknownCode@24:possible,'
				. ' argument@25:never sideEffects, unknownCode@25:possible, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $e: unknownCode@22:possible, unknownCode@23:possible, unknownCode@24:possible,'
				. ' unknownCode@25:possible, argument@26:possible unknown, unknownCode@26:possible, unknownCode@27:possible',
				28,
			],
			[
				'events $f: unknownCode@22:possible, unknownCode@23:possible, unknownCode@24:possible,'
				. ' unknownCode@25:possible, unknownCode@26:possible, argument@27:possible unknown, unknownCode@27:possible',
				28,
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
