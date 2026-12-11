<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ScopeFeed;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Function_;
use PhpParser\ParserFactory;
use PHPStan\DependencyInjection\Container;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ScopeFeedProbeRule>
 */
final class ScopeFeedTest extends RuleTestCase
{

	private bool $phpDocTypesAsCertain = false;

	public function testTheScopeTierAnswersWhatTheSyntaxLeftOpen(): void
	{
		require_once __DIR__ . '/Fixtures/ScopeFeed/calls.php';
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/calls.php'], [
			['stops syntax end@8:certain, scope end@8:certain; scoped no', 8],
			['stops syntax end@13:certain, scope end@13:certain; scoped no', 13],
			['stops syntax end@17:certain, scope end@17:certain; scoped no', 17],
			['stops syntax throw@26:certain end@24:never, scope throw@26:certain end@24:never; scoped yes', 24],
			['call Exception: resolved, returns ()', 26],
			['stops syntax end@50:certain, scope end@50:certain; scoped yes', 50],
			[
				'call preg_match: resolved, returns (0 byValue read certain write never; 1 byValue read certain write never;'
				. ' 2 createsVariable read never write certain out extension back)',
				52,
			],
			['$m syntax undefined mayWrite@52 possible, scope write@52 certain', 53],
			['stops syntax end@56:certain, scope end@56:certain; scoped yes', 56],
			[
				'call getimagesize: resolved, returns (0 byValue read certain write never;'
				. ' 1 createsVariable read never write possible back)',
				58,
			],
			['$info syntax undefined mayWrite@58 possible, scope mayWrite@58 certain', 59],
			['stops syntax end@62:certain, scope end@62:certain; scoped yes', 62],
			['call promised: resolved, returns (0 createsVariable read never write certain out paramOut back)', 64],
			['call unpromised: resolved, returns (0 createsVariable read never write possible back)', 65],
			['call byValue: resolved, returns (0 byValue read certain write never)', 67],
			['$p syntax undefined mayWrite@64 possible, scope write@64 certain', 68],
			['$q syntax undefined mayWrite@65 possible, scope mayWrite@65 certain', 68],
			['$r syntax write@66 mayWrite@67 possible, scope write@66 certain', 68],
			['stops syntax end@71:certain, scope end@71:certain; scoped yes', 71],
			['call method: resolved, returns (0 createsVariable read never write possible back)', 73],
			['call staticMethod: resolved, returns (0 createsVariable read never write possible back)', 74],
			[
				'call Tests\\OriPhpstan\\Trace\\Unit\\Facts\\Fixtures\\ScopeFeed\\Holder: resolved,'
				. ' returns (0 createsVariable read never write possible back)',
				75,
			],
			['call byValue: resolved, returns (0 byValue read certain write never)', 77],
			['$a syntax undefined mayWrite@73 possible, scope mayWrite@73 certain', 78],
			['$b syntax undefined mayWrite@74 possible, scope mayWrite@74 certain', 78],
			['$c syntax write@71 mayWrite@75 possible, scope write@71 mayWrite@75 possible', 78],
			['$d syntax write@76 mayWrite@77 possible, scope write@76 certain', 78],
			['stops syntax end@81:certain, scope end@81:possible neverCall@86:possible; scoped yes', 81],
			['call stop: resolved, never returns ()', 86],
			['$x syntax write@83 write@85 possible, scope write@83 certain', 89],
			['stops syntax end@92:certain, scope end@92:certain; scoped yes', 92],
			['call unknown: unresolved, returns ()', 94],
			['$v syntax undefined mayWrite@94 possible, scope undefined mayWrite@94 possible', 95],
			['stops syntax end@98:certain, scope end@98:certain; scoped no', 98],
			['stops syntax end@102:certain, scope end@102:certain; scoped yes', 102],
			['call noParameters: resolved, returns (0 byValue read certain write never)', 105],
			['$e syntax write@104 mayWrite@105 possible, scope write@104 certain', 106],
			['stops syntax end@112:certain, scope end@112:certain; scoped yes', 112],
			['call sort: resolved, returns (0 readsArgument read certain write possible back)', 114],
			['call end: resolved, returns (0 readsArgument read certain write possible)', 115],
			[
				'call array_push: resolved, returns (0 readsArgument read certain write possible back;'
				. ' 1 byValue read certain write never)',
				116,
			],
			[
				'call settype: resolved, returns (0 readsArgument read certain write possible;'
				. ' 1 byValue read certain write never)',
				117,
			],
			[
				'$s syntax write@112 mayWrite@114 mayWrite@115 mayWrite@116 possible,'
				. ' scope write@112 mayWrite@114 mayWrite@115 mayWrite@116 possible',
				118,
			],
		]);
	}

	/**
	 * @requires PHP >= 8.1
	 */
	public function testAFirstClassCallableCallsNothing(): void
	{
		require_once __DIR__ . '/Fixtures/ScopeFeed/calls.php';
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/firstClass.php'], [
			['stops syntax end@5:certain, scope end@5:certain; scoped yes', 5],
			['call stop: resolved, returns ()', 8],
			['$x syntax write@7 certain, scope write@7 certain', 9],
		]);
	}

	public function testPhpstanDecidesDeadArmsAndLoopsThatRun(): void
	{
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/deadArms.php'], [
			['stops syntax end@5:certain, scope end@5:certain; scoped yes', 5],
			['$x syntax write@7 write@9 possible, scope write@7 certain', 11],
			['stops syntax end@14:certain, scope end@14:certain; scoped yes', 14],
			['$x syntax write@17 write@19 possible, scope write@17 certain', 21],
			['stops syntax end@24:certain, scope end@24:certain; scoped yes', 24],
			['$x syntax write@28 write@30 write@32 possible, scope write@28 write@30 possible', 34],
			['stops syntax end@40:certain, scope end@40:certain; scoped yes', 40],
			['call is_string: resolved, returns (0 byValue read certain write never)', 43],
			['$x syntax write@42 write@44 possible, scope write@42 write@44 possible, phpDoc write@44 certain', 46],
			['stops syntax end@49:certain, scope end@49:certain; scoped yes', 49],
			['$x syntax write@53 write@53 possible, scope write@53 certain', 56],
			['$y syntax write@52 write@54 write@55 possible, scope write@52 certain', 56],
			['stops syntax end@59:certain, scope end@59:certain; scoped yes', 59],
			['$x syntax write@61 write@63 possible, scope write@61 certain', 65],
			['$y syntax write@62 write@64 possible, scope write@62 write@64 possible', 65],
			['stops syntax end@68:certain, scope end@68:certain; scoped yes', 68],
			['$x syntax write@70 write@72 possible, scope write@72 certain', 74],
			['stops syntax end@77:certain, scope end@77:certain; scoped yes', 77],
			['$total syntax write@79 write@81 possible, scope write@81 certain', 83],
			['stops syntax end@86:certain, scope end@86:certain; scoped yes', 86],
			['$total syntax write@88 write@90 possible, scope write@88 certain', 92],
			['stops syntax end@95:certain, scope end@95:certain; scoped yes', 95],
			[
				'call rand: resolved, returns (0 byValue read certain write never; 1 byValue read certain write never'
				. ')',
				101,
			],
			['$x syntax write@98 write@100 possible, scope write@100 certain', 103],
			['stops syntax end@106:certain, scope end@106:certain; scoped yes', 106],
			[
				'call rand: resolved, returns (0 byValue read certain write never; 1 byValue read certain write never'
				. ')',
				111,
			],
			['$x syntax write@108 write@110 possible, scope write@110 certain', 115],
			['stops syntax end@121:certain, scope end@121:certain; scoped no', 121],
			['$x syntax write@123 write@125 possible, scope write@123 write@125 possible', 127],
			['$y syntax write@124 write@126 possible, scope write@124 write@126 possible', 127],
		]);
	}

	/**
	 * @requires PHP >= 8.0
	 */
	public function testPhpstanDecidesMatchArmsAndSwitchCases(): void
	{
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/deadArms80.php'], [
			['stops syntax end@5:certain, scope end@5:certain; scoped yes', 5],
			['$x syntax write@10 write@11 write@12 possible, scope write@10 certain', 14],
			['stops syntax end@17:certain, scope end@17:certain; scoped yes', 17],
			['$x syntax write@19 write@23 write@26 possible, scope write@23 certain', 29],
			['stops syntax end@32:certain, scope end@32:certain; scoped yes', 32],
			['call setTimestamp: resolved, returns (0 byValue read certain write never)', 36],
			['call setTimestamp: resolved, returns (0 byValue read certain write never)', 37],
			['$x syntax write@34 write@36 possible, scope write@34 write@36 possible', 38],
			['$y syntax write@35 write@37 possible, scope write@35 write@37 possible', 38],
		]);
	}

	/**
	 * @requires PHP >= 8.0
	 */
	public function testPhpstanKnowsWithersFluentSettersAndClonesWithoutCloneMethods(): void
	{
		require_once __DIR__ . '/Fixtures/ScopeFeed/objects.php';
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/objects.php'], [
			['stops syntax end@57:certain, scope end@57:certain; scoped yes', 57],
			['call withHost: resolved, returns (0 byValue read certain write never)', 59],
			['call withHost: resolved, returns (0 byValue read certain write never)', 60],
			['discarded copyOrReceiver', 60],
			['call setHost: resolved, returns (0 byValue read certain write never)', 61],
			['call ScopeFeedObjects\\Plain: unresolved, returns ()', 62],
			['call ScopeFeedObjects\\Box: unresolved, returns ()', 65],
			['call dumpObjects: unresolved, returns ()', 68],
			['objects $copy syntax result, scope copy? parameter:url?', 68],
			['objects $same syntax result, scope parameter:mutable', 68],
			['objects $plainCopy->item syntax parameter:x? other, scope parameter:x', 68],
			['objects $boxCopy->item syntax parameter:x? other, scope parameter:x? other', 68],
		]);
	}

	public function testListedSideEffectsOfACalleeTheCallBindsDropTheModifications(): void
	{
		require_once __DIR__ . '/Fixtures/ScopeFeed/sideEffects.php';
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/sideEffects.php'], [
			['stops syntax end@27:certain, scope end@27:certain; scoped yes', 27],
			['call var_dump: resolved, returns (0 byValue read certain write never)', 38],
			['call log: resolved, returns (0 byValue read certain write never)', 39],
			[
				'call usort: resolved, returns (0 readsArgument read certain write possible back;'
				. ' 1 byValue read certain write never)',
				40,
			],
			[
				'call setStaticPropertyValue: resolved, returns (0 byValue read certain write never;'
				. ' 1 byValue read certain write never)',
				41,
			],
			['call getStaticProperties: resolved, returns ()', 42],
			['call print_r: resolved, returns (0 byValue read certain write never)', 43],
			['call dumpModifications: unresolved, returns ()', 44],
			[
				'events $dumped: unknownCode@39:possible, unknownCode@40:possible, unknownCode@41:possible,'
				. ' argument@43:possible unknown, unknownCode@43:possible',
				44,
			],
			[
				'events $logged: argument@39:possible unknown, unknownCode@39:possible, unknownCode@40:possible,'
				. ' unknownCode@41:possible, unknownCode@43:possible',
				44,
			],
			[
				'events $logger: call@39:possible unknown, unknownCode@39:possible, unknownCode@40:possible,'
				. ' unknownCode@41:possible, unknownCode@43:possible',
				44,
			],
			[
				'events $mirror: unknownCode@39:possible, unknownCode@40:possible, call@41:never sideEffects,'
				. ' unknownCode@41:possible, unknownCode@43:possible',
				44,
			],
			[
				'events $printed: argument@38:never sideEffects, unknownCode@39:possible, unknownCode@40:possible,'
				. ' unknownCode@41:possible, unknownCode@43:possible',
				44,
			],
			[
				'events $reader: unknownCode@39:possible, unknownCode@40:possible, unknownCode@41:possible,'
				. ' call@42:never sideEffects, unknownCode@43:possible',
				44,
			],
			[
				'events $stored: unknownCode@39:possible, unknownCode@40:possible, argument@41:never sideEffects,'
				. ' unknownCode@41:possible, unknownCode@43:possible',
				44,
			],
		]);
	}

	public function testRecursiveTypesPassThroughEveryTypeReadingPoint(): void
	{
		require_once __DIR__ . '/Fixtures/ScopeFeed/recursive.php';
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/recursive.php'], [
			['stops syntax end@35:certain, scope end@35:certain; scoped yes', 35],
			['call ?: resolved, returns (0 byValue read certain write never)', 51],
			[
				'call walk: resolved, returns (0 byValue read certain write never;'
				. ' 1 createsVariable read never write certain out paramOut back)',
				52,
			],
			[
				'call filter_var: resolved, returns (0 byValue read certain write never;'
				. ' 1 byValue read certain write never; 2 byValue read certain write never)',
				54,
			],
			['$x syntax write@37 write@39 write@43 possible, scope write@37 write@39 write@43 possible', 55],
			['$out syntax undefined mayWrite@52 possible, scope write@52 certain', 56],
			['call dumpObjects: unresolved, returns ()', 57],
			['objects $copy syntax clone, scope clone', 57],
		]);
	}

	public function testTheDefaultFollowsAProjectNotTreatingPhpDocTypesAsCertain(): void
	{
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/phpDocDefault.php'], [
			['stops syntax end@8:certain, scope end@8:certain; scoped yes', 8],
			['call is_string: resolved, returns (0 byValue read certain write never)', 11],
			['$x syntax write@10 write@12 possible, scope write@10 write@12 possible, phpDoc write@12 certain', 14],
		]);
	}

	public function testTheDefaultFollowsAProjectTreatingPhpDocTypesAsCertain(): void
	{
		$this->phpDocTypesAsCertain = true;
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/phpDocDefault.php'], [
			['stops syntax end@8:certain, scope end@8:certain; scoped yes', 8],
			['call is_string: resolved, returns (0 byValue read certain write never)', 11],
			['$x syntax write@10 write@12 possible, scope write@12 certain', 14],
		]);
	}

	public function testAFilesTopLevelIsCompletedByItsConsumer(): void
	{
		$stmts = (new ParserFactory())->createForHostVersion()->parse('<?php
			$x = 1;
			$f = function () { return 1; };
			function g() {}
		') ?? [];
		$facts = VariableEffects::of(new Function_(new Identifier('{main}'), ['stmts' => $stmts]));
		$feed = new ScopeFeed($this->createReflectionProvider(), self::getContainer()->getByType(Container::class));

		self::assertFalse($feed->completeFile([], $facts));
		self::assertFalse($facts->scope()->isComplete());
		self::assertTrue($feed->completeFile($stmts, $facts));
		self::assertTrue($facts->scope()->isComplete());
		self::assertTrue($facts->closures()[0]->scope()->isComplete());
	}

	protected function getRule(): Rule
	{
		$container = self::getContainer();

		return new ScopeFeedProbeRule(
			new ScopeFeed(
				$this->createReflectionProvider(),
				$container->getByType(Container::class),
				$this->phpDocTypesAsCertain,
			),
		);
	}

}
