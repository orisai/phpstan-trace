<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ScopeFeed;
use PHPStan\DependencyInjection\Container;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ScopeFeedProbeRule>
 */
final class ScopeFeedTest extends RuleTestCase
{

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
				'call preg_match: resolved, returns (0 read certain write never; 1 read certain write never;'
				. ' 2 read never write certain out)',
				52,
			],
			['$m syntax undefined mayWrite@52 possible, scope write@52 certain', 53],
			['stops syntax end@56:certain, scope end@56:certain; scoped yes', 56],
			['call getimagesize: resolved, returns (0 read certain write never; 1 read never write possible)', 58],
			['$info syntax undefined mayWrite@58 possible, scope undefined mayWrite@58 possible', 59],
			['stops syntax end@62:certain, scope end@62:certain; scoped yes', 62],
			['call promised: resolved, returns (0 read never write certain out)', 64],
			['call unpromised: resolved, returns (0 read never write possible)', 65],
			['call byValue: resolved, returns (0 read certain write never)', 67],
			['$p syntax undefined mayWrite@64 possible, scope write@64 certain', 68],
			['$q syntax undefined mayWrite@65 possible, scope undefined mayWrite@65 possible', 68],
			['$r syntax write@66 mayWrite@67 possible, scope write@66 certain', 68],
			['stops syntax end@71:certain, scope end@71:certain; scoped yes', 71],
			['call method: resolved, returns (0 read never write possible)', 73],
			['call staticMethod: resolved, returns (0 read never write possible)', 74],
			['call Tests\\OriPhpstan\\Trace\\Unit\\Facts\\Fixtures\\ScopeFeed\\Holder: resolved, returns (0 read never write possible)', 75],
			['call byValue: resolved, returns (0 read certain write never)', 77],
			['$a syntax undefined mayWrite@73 possible, scope undefined mayWrite@73 possible', 78],
			['$b syntax undefined mayWrite@74 possible, scope undefined mayWrite@74 possible', 78],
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
			['call noParameters: resolved, returns (0 read certain write never)', 105],
			['$e syntax write@104 mayWrite@105 possible, scope write@104 certain', 106],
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

	protected function getRule(): Rule
	{
		$container = self::getContainer();

		return new ScopeFeedProbeRule(
			new ScopeFeed($this->createReflectionProvider(), $container->getByType(Container::class)),
		);
	}

}
