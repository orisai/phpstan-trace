<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ScopeFeed;
use PHPStan\DependencyInjection\Container;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<TerminatingProbeRule>
 */
final class TerminatingScopeTest extends RuleTestCase
{

	public function testTheScopeTierDecidesTheCatchesByPhpstansClasses(): void
	{
		require_once __DIR__ . '/Fixtures/ScopeFeed/terminating.php';
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/terminating.php'], [
			[
				'scope end@13:caught never:runs certain throw@18:caught certain:runs possible, echoes 20 possible, 22 possible,'
				. ' 25 certain; syntax end@13:caught never:runs possible throw@18:caught possible:runs possible, echoes 20'
				. ' possible, 22 possible, 25 possible',
				13,
			],
			[
				'scope end@28:caught never:runs possible throw@31:caught never:runs possible, echoes 33 possible, 36'
				. ' possible; syntax end@28:caught never:runs possible throw@31:caught possible:runs possible, echoes 33'
				. ' possible, 36 possible',
				28,
			],
		]);
	}

	public function testAClassThrownExactlyOrWithItsSubclassesReachesTheCatchesPhpstansClassesDecide(): void
	{
		require_once __DIR__ . '/Fixtures/ScopeFeed/thrownClasses.php';
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/thrownClasses.php'], [
			[
				'scope end@24:caught never:runs possible throw@27:caught never:runs possible, echoes 29 possible;'
				. ' syntax end@24:caught never:runs possible throw@27:caught possible:runs possible, echoes 29 possible',
				24,
			],
			[
				'scope end@33:caught never:runs possible throw@36:caught possible:runs possible, echoes 38 possible;'
				. ' syntax end@33:caught never:runs possible throw@36:caught possible:runs possible, echoes 38 possible',
				33,
			],
			[
				'scope end@42:caught never:runs certain throw@45:caught certain:runs possible, echoes 47 certain;'
				. ' syntax end@42:caught never:runs possible throw@45:caught possible:runs possible, echoes 47 possible',
				42,
			],
			[
				'scope end@51:caught never:runs certain throw@54:caught certain:runs possible, echoes 56 certain;'
				. ' syntax end@51:caught never:runs possible throw@54:caught possible:runs possible, echoes 56 possible',
				51,
			],
			[
				'scope end@60:caught never:runs possible throw@63:caught never:runs possible, echoes 65 possible;'
				. ' syntax end@60:caught never:runs possible throw@63:caught possible:runs possible, echoes 65 possible',
				60,
			],
			[
				'scope end@69:caught never:runs possible throw@72:caught possible:runs possible, echoes 74 possible;'
				. ' syntax end@69:caught never:runs possible throw@72:caught possible:runs possible, echoes 74 possible',
				69,
			],
			[
				'scope end@78:caught never:runs certain throw@81:caught certain:runs possible, echoes 83 possible, 85 possible;'
				. ' syntax end@78:caught never:runs possible throw@81:caught possible:runs possible, echoes 83 possible, 85 possible',
				78,
			],
			[
				'scope end@89:caught never:runs possible throw@92:caught possible:runs possible, echoes 94 possible;'
				. ' syntax end@89:caught never:runs possible throw@92:caught possible:runs possible, echoes 94 possible',
				89,
			],
		]);
	}

	protected function getRule(): Rule
	{
		return new TerminatingProbeRule(
			new ScopeFeed($this->createReflectionProvider(), self::getContainer()->getByType(Container::class)),
		);
	}

}
