<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness86\PartialApplications;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness86\PipedApplications;

/** The PHP 8.6 constructs the core reads, parsed as PHP 8.6 on any runtime that can run PHPStan. */
final class SoundnessPhp86Test extends PHPStanTestCase
{

	use TracesFixtures;

	/**
	 * @return list<string>
	 */
	public static function getAdditionalConfigFiles(): array
	{
		return [__DIR__ . '/php86.neon'];
	}

	/**
	 * @dataProvider provideApplications
	 */
	public function testAPartialApplicationRunsWhereItIsInvokedWithTheArgumentsItFixes(
		string $method,
		string $marks
	): void
	{
		self::assertSame(['next' => $marks], $this->trace(PartialApplications::class, $method));
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function provideApplications(): iterable
	{
		yield 'created only' => ['createdOnly', 'afterCreating'];
		yield 'the first fixed' => ['theFixedArgumentComesFirst', 'second:T'];
		yield 'held as created' => ['theFixedArgumentIsHeldAsCreated', 'second:T'];
		yield 'the rest' => ['theRestFollows', 'second:T'];
		yield 'the rest after a named one' => ['theRestAfterANamedArgument', 'opaque:unbound:?:T, second:'];
		yield 'named placeholders' => ['namedPlaceholders', 'second:T'];
		yield 'called by name' => ['calledByName', 'opaque:unbound:?:T, second:@unknown'];
		yield 'unpacking' => ['calledWithUnpacking', 'opaque:unbound:?:, second:@unknown'];
		yield 'in place' => ['invokedInPlace', 'first:T'];
		yield 'twice' => ['appliedTwice', 'third:T'];
		yield 'a closure' => ['ofAClosure', 'inClosure:T'];
		yield 'an unknown callable' => ['ofAnUnknownCallable', 'opaque:unresolved:?:T'];
		yield 'handed to a call' => ['handedToACall', 'opaque:unreadable:array_map():, second:T (maybe)'];
	}

	/**
	 * @requires PHP >= 8.4
	 */
	public function testAPipeCallsAPartialApplicationWithTheArgumentsItFixes(): void
	{
		self::assertSame(['next' => 'second:T'], $this->trace(PipedApplications::class, 'piped'));
		self::assertSame(['next' => 'first:T'], $this->trace(PipedApplications::class, 'pipedToAStaticMethod'));
	}

}
