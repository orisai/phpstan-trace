<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Compose;

use OriPhpstan\Trace\Compose\ArrayLocals;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\ValueId;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;

final class GlobalBindingTest extends BaseTestCase
{

	public function testABoundVariableAndItsArrayAreKeptUnderTheGlobalsName(): void
	{
		$state = (new PathState([], new PartitionState('')))
			->withGlobal('body', 'alias', 'script', 'form')
			->withLocal('body', 'alias', ['@a' => true])
			->withLocal('body', ArrayLocals::marker('alias'), [ArrayLocals::KEPT => true])
			->withLocal('body', ArrayLocals::item('alias', 'k'), ['@b' => true]);

		self::assertSame(
			[
				'form' => ['@a' => true],
				ArrayLocals::marker('form') => [ArrayLocals::KEPT => true],
				ArrayLocals::item('form', 'k') => ['@b' => true],
			],
			$state->locals('script'),
		);
		self::assertSame(['@b' => true], $state->local('body', ArrayLocals::item('alias', 'k')));
		self::assertSame(
			[
				'alias' => ['@a' => true],
				ArrayLocals::marker('alias') => [ArrayLocals::KEPT => true],
				ArrayLocals::item('alias', 'k') => ['@b' => true],
			],
			$state->locals('body'),
		);
		self::assertSame(['script', 'form'], $state->globalOf('body', 'alias'));
		self::assertNull($state->globalOf('body', 'form'));
	}

	public function testAJoinOfAPathNotSharingTheBindingUnbindsIt(): void
	{
		$empty = new PathState([], new PartitionState(''));
		$bound = $empty->withLocal('script', 'form', ['@a' => true])
			->withLocal('script', ArrayLocals::marker('form'), [ArrayLocals::KEPT => true])
			->withGlobal('body', 'form', 'script', 'form');
		$own = $empty->withLocal('script', 'form', ['@a' => true])
			->withLocal('script', ArrayLocals::marker('form'), [ArrayLocals::KEPT => true])
			->withLocal('body', 'form', ['@b' => true]);

		$joined = $bound->joinedWith($own, '');

		self::assertNull($joined->globalOf('body', 'form'));
		self::assertSame(['@a' => true, '@b' => true], $joined->local('body', 'form'));
		self::assertSame([ArrayLocals::KEPT => true], $joined->local('body', ArrayLocals::marker('form')));
		self::assertSame(['@a' => true, ValueId::UNKNOWN => true], $joined->local('script', 'form'));
		self::assertSame($joined->locals('script'), $own->joinedWith($bound, '')->locals('script'));
	}

	public function testLeavingTheBodyDropsItsBindings(): void
	{
		$state = (new PathState([], new PartitionState('')))
			->withGlobal('body', 'form', 'script', 'form')
			->withLocal('body', 'form', ['@a' => true])
			->withoutActivation('body');

		self::assertNull($state->globalOf('body', 'form'));
		self::assertSame(['@a' => true], $state->local('script', 'form'));
		self::assertSame([], $state->local('body', 'form'));
	}

	public function testAWiderHeapKeepsTheBindings(): void
	{
		$state = (new PathState([], new PartitionState('')))
			->withGlobal('body', 'alias', 'script', 'form')
			->withLocal('body', 'alias', ['@a' => true])
			->withHeap(['@b' => ['field' => ['@c' => true]]]);

		self::assertSame(['script', 'form'], $state->globalOf('body', 'alias'));
		self::assertSame(['@a' => true], $state->local('body', 'alias'));
	}

}
