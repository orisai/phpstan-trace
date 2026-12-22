<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness85\AppendedCallable;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness85\CloneWith;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness85\ConstantClosures;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness85\NeverReturning;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness85\Pipes;

/** The PHP 8.5 constructs the core reads, parsed as PHP 8.5 on any runtime that can run PHPStan. */
final class SoundnessPhp85Test extends PHPStanTestCase
{

	use TracesFixtures;

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/php85.neon'];
	}

	/**
	 * @requires PHP >= 8.4
	 */
	public function testAPipeCallsItsCallableWithTheValue(): void
	{
		self::assertSame(['next' => 'given:T, piped:T'], $this->trace(Pipes::class, 'pipedMethod'));
		self::assertSame(['next' => 'inClosure:T'], $this->trace(Pipes::class, 'pipedClosure'));
		self::assertSame(['next' => 'recorded:T'], $this->trace(Pipes::class, 'pipedStatic'));
		self::assertSame(['next' => 'chained:T, given:T'], $this->trace(Pipes::class, 'chained'));
	}

	public function testAFirstClassCallableOfAFrameTheTraceDoesNotRunTakesItsReceiver(): void
	{
		self::assertSame(
			['next' => 'opaque:unresolved:?:N (maybe)'],
			$this->traceHandlerOf(AppendedCallable::class, 'methodOfALocal'),
		);
	}

	/** A call declared `never` exits (no catch, no finally block) or throws (a `never` return type needs PHP 8.1). */
	public function testACallThatNeverReturnsExitsOrThrows(): void
	{
		self::assertSame(
			['exit' => 'halting', 'next' => 'caught, finally, halting (maybe)'],
			$this->trace(NeverReturning::class, 'inATry'),
		);
	}

	/**
	 * A closure in a constant expression (a parameter's default) is no callable the trace created: invoking it is an
	 * opaque call handed its arguments.
	 *
	 * @requires PHP >= 8.4
	 */
	public function testAClosureInAConstantExpressionOpens(): void
	{
		self::assertSame(['next' => 'opaque:unresolved:?:T'], $this->trace(ConstantClosures::class, 'defaultClosure'));
	}

	/**
	 * @requires PHP >= 8.4
	 */
	public function testACloneWithPropertiesHoldsWhatItIsGiven(): void
	{
		self::assertSame(['next' => 'cloneHolds:T'], $this->trace(CloneWith::class, 'intoAKeptObject'));
		self::assertSame(['next' => 'escaped:T'], $this->trace(CloneWith::class, 'intoAnObjectNotKept'));
		self::assertSame(
			['next' => 'cloneHolds:@this, originalHolds:T'],
			$this->trace(CloneWith::class, 'theOriginalKeepsItsOwn'),
			'the properties given replace the copy\'s, the original keeps its own',
		);
	}

}
