<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ScopeFeed;
use OriPhpstan\Trace\Facts\ScopePass;
use PHPStan\DependencyInjection\Container;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ScopePassProbeRule>
 */
final class ScopePassTest extends RuleTestCase
{

	public function testAWholeWalkFeedsAndCompletesTheBodyAndItsClosuresInAnyOrder(): void
	{
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/pass.php'], [
			[
				'complete yes, closure complete, $x 1 writes, digest body; dependencies, 40 nodes fed of 40 walked;'
				. ' orders agree',
				5,
			],
		]);
	}

	protected function getRule(): Rule
	{
		$container = self::getContainer();

		return new ScopePassProbeRule(
			new ScopePass(new ScopeFeed($this->createReflectionProvider(), $container->getByType(Container::class))),
		);
	}

}
