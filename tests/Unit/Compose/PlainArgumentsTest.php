<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Compose;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Observed\PlainArguments;
use Tests\OriPhpstan\Trace\Unit\MarkState;
use Tests\OriPhpstan\Trace\Unit\TracedValueHooks;
use function assert;

/** The callee of a call is looked up for the arguments that may be callables only. */
final class PlainArgumentsTest extends PHPStanTestCase
{

	public function testAnArgumentThatIsNoCallableAsksForNoCallee(): void
	{
		$one = $this->receiverAsks('one');

		self::assertSame($one, $this->receiverAsks('three'));
		self::assertGreaterThan($one, $this->receiverAsks('callable'));
	}

	private function receiverAsks(string $method): int
	{
		$reflectionProvider = self::createReflectionProvider();
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$hooks = new TracedValueHooks();
		$composer = new Composer(
			$reflectionProvider,
			new MethodSummaries($parser),
			new CallResolver(),
			new VendorBoundary(static fn (string $file): bool => true),
			$hooks,
			$reflectionProvider->getClass(PlainArguments::class),
		);
		$composer->invokeNamed($method, [new PathState([], new MarkState([]))]);

		return $hooks->receiverAsks;
	}

}
