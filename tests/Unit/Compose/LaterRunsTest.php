<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Compose;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\PathObserver;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Observed\LaterRuns;
use Tests\OriPhpstan\Trace\Unit\MarkState;
use Tests\OriPhpstan\Trace\Unit\TracedValueHooks;
use function assert;
use function realpath;
use function strlen;
use function strncmp;
use function substr;

/** How many bodies the callables a path keeps for later run at its end, besides the arm at the hand-over. */
final class LaterRunsTest extends PHPStanTestCase
{

	public function testACallableReachingOnlyWhatItIsHandedIsNotKept(): void
	{
		$atTheHandOver = $this->bodies('onlyWhatItIsHanded');

		self::assertSame(['{closure}()' => 2], $atTheHandOver, 'itself and the one it hands on');
		self::assertSame(['row()' => 1], $this->bodies('finalMethod'));
		self::assertSame(['row()' => 1], $this->bodies('firstClassMethod'));
	}

	public function testACallableThatMayReachMoreIsKept(): void
	{
		foreach (['writingACapture', 'ownObject', 'creating', 'callingAFunction', 'variableVariable'] as $method) {
			self::assertSame(['{closure}()' => 2], $this->bodies($method), $method);
		}

		self::assertSame(['overridable()' => 2], $this->bodies('overridableMethod'));
		self::assertSame(3, $this->bodies('finalMethodUsingTheObject')['usingTheObject()']);
	}

	public function testItRunsAgainOnlyWhereTheFirstRunChangedThePath(): void
	{
		self::assertSame(['{closure}()' => 3], $this->bodies('callingACapture'));
	}

	/**
	 * @return array<string, int> by method: the paths leaving its body
	 */
	private function bodies(string $method): array
	{
		$reflectionProvider = self::createReflectionProvider();
		$root = realpath(__DIR__ . '/../Fixtures');
		self::assertNotFalse($root);

		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$composer = new Composer(
			$reflectionProvider,
			new MethodSummaries($parser),
			new CallResolver(),
			new VendorBoundary(static fn (string $file): bool => strncmp($file, $root, strlen($root)) === 0),
			new TracedValueHooks(),
			$reflectionProvider->getClass(LaterRuns::class),
		);
		$observer = new class implements PathObserver {

			/** @var array<string, int> */
			public array $left = [];

			public function reached($node, Frame $frame, PathState $state): void
			{
				// Only the bodies left are counted.
			}

			public function left(Frame $frame, PathState $state, bool $returning): void
			{
				$this->left[$frame->label()] = ($this->left[$frame->label()] ?? 0) + 1;
			}

		};
		$composer->observe($observer);
		$composer->invokeNamed($method, [new PathState([], new MarkState([]))]);

		$bodies = [];
		foreach ($observer->left as $label => $count) {
			$name = substr($label, strlen(LaterRuns::class . '::'));
			if ($name !== $method . '()') {
				$bodies[$name] = $count;
			}
		}

		return $bodies;
	}

}
