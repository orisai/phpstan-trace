<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ScopeFeed;
use PHPStan\DependencyInjection\Container;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<TraitContextsProbeRule>
 */
final class TraitContextsTest extends RuleTestCase
{

	public function testATraitMethodJoinsEveryUsingClassAndKeepsEachClassApart(): void
	{
		require_once __DIR__ . '/Fixtures/ScopeFeed/Traits/UsersA.php';
		require_once __DIR__ . '/Fixtures/ScopeFeed/Traits/UsersB.php';
		$joined = '$x write@10 possible mayWrite@11 possible';
		$digest = 'digest 5bc42c87be43386c3a0290b98db8413c';
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/Traits/UsersA.php'], [
			[
				'in TraitContextsA\\Returning: the same facts, complete in TraitContextsA\\Returning, $x write@10 certain,'
				. ' in its context write@10 certain, digest 27d4d1d8f86818896e90b86afd3ba2dd;'
				. ' contexts: TraitContextsA\\Returning write@10 certain',
				8,
			],
			[
				'in TraitContextsA\\Ending: the same facts, complete in TraitContextsA\\Returning TraitContextsA\\Ending, '
				. $joined . ', in its context write@11 certain, ' . $digest . ';'
				. ' contexts: TraitContextsA\\Returning write@10 certain, TraitContextsA\\Ending write@11 certain',
				8,
			],
		]);
		$this->analyse([__DIR__ . '/Fixtures/ScopeFeed/Traits/UsersB.php'], [
			[
				'in TraitContextsB\\Ending: the same facts, complete in TraitContextsB\\Ending, $x write@11 certain,'
				. ' in its context write@11 certain, digest ff34af482183f65af108008f91758242;'
				. ' contexts: TraitContextsB\\Ending write@11 certain',
				8,
			],
			[
				'in TraitContextsB\\Returning: the same facts, complete in TraitContextsB\\Ending TraitContextsB\\Returning, '
				. $joined . ', in its context write@10 certain, ' . $digest . ';'
				. ' contexts: TraitContextsB\\Ending write@11 certain, TraitContextsB\\Returning write@10 certain',
				8,
			],
		]);
	}

	protected function getRule(): Rule
	{
		return new TraitContextsProbeRule(
			new ScopeFeed($this->createReflectionProvider(), self::getContainer()->getByType(Container::class)),
		);
	}

}
