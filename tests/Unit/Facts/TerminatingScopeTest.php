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

	protected function getRule(): Rule
	{
		return new TerminatingProbeRule(
			new ScopeFeed($this->createReflectionProvider(), self::getContainer()->getByType(Container::class)),
		);
	}

}
