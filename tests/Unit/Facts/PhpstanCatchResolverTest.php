<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use DomainException;
use LogicException;
use OriPhpstan\Trace\Facts\PhpstanCatchResolver;
use OriPhpstan\Trace\Facts\ThrownClass;
use OriPhpstan\Trace\Facts\Tier;
use PHPStan\Testing\PHPStanTestCase;
use RuntimeException;
use Throwable;

final class PhpstanCatchResolverTest extends PHPStanTestCase
{

	/** Declared by the fixture, which the analysis of the tests excludes. */
	private const FIXTURE = 'Tests\\OriPhpstan\\Trace\\Unit\\Facts\\Fixtures\\Catches\\';

	/**
	 * @return iterable<string, array{string, string, int, int}>
	 */
	public static function provideCatches(): iterable
	{
		yield 'the class itself' => [LogicException::class, LogicException::class, Tier::CERTAIN, Tier::CERTAIN];
		yield 'a wider catch' => [DomainException::class, LogicException::class, Tier::CERTAIN, Tier::CERTAIN];
		yield 'a narrower catch' => [LogicException::class, DomainException::class, Tier::NEVER, Tier::POSSIBLE];
		yield 'a user subclass caught' => [self::FIXTURE . 'Base', self::FIXTURE . 'Child', Tier::NEVER, Tier::POSSIBLE];
		yield 'unrelated classes' => [LogicException::class, RuntimeException::class, Tier::NEVER, Tier::NEVER];
		yield 'Throwable' => [self::FIXTURE . 'Sealed', Throwable::class, Tier::CERTAIN, Tier::CERTAIN];
		yield 'an interface the class implements' => [self::FIXTURE . 'Child', self::FIXTURE . 'Marker', Tier::CERTAIN, Tier::CERTAIN];
		yield 'an interface a subclass may implement' => [self::FIXTURE . 'Base', self::FIXTURE . 'Marker', Tier::NEVER, Tier::POSSIBLE];
		yield 'an interface a final class does not implement' => [self::FIXTURE . 'Sealed', self::FIXTURE . 'Marker', Tier::NEVER, Tier::NEVER];
		yield 'an interface thrown, a class caught: another hierarchy may implement it' => [
			self::FIXTURE . 'Marker',
			RuntimeException::class,
			Tier::POSSIBLE,
			Tier::POSSIBLE,
		];

		yield 'an interface thrown, a final class implementing it caught' => [
			self::FIXTURE . 'Marker',
			self::FIXTURE . 'SealedMarked',
			Tier::POSSIBLE,
			Tier::POSSIBLE,
		];

		yield 'an interface thrown, a final class not implementing it caught' => [
			self::FIXTURE . 'Marker',
			self::FIXTURE . 'Sealed',
			Tier::NEVER,
			Tier::NEVER,
		];

		yield 'an interface thrown, another interface caught' => [self::FIXTURE . 'Marker', self::FIXTURE . 'Other', Tier::POSSIBLE, Tier::POSSIBLE];
		yield 'an abstract class is never exact' => [self::FIXTURE . 'Abstracted', self::FIXTURE . 'Concrete', Tier::POSSIBLE, Tier::POSSIBLE];
		yield 'a class PHPStan does not know' => ['Unknown\\Thrown', LogicException::class, Tier::POSSIBLE, Tier::POSSIBLE];
		yield 'an unknown class by its name' => ['\\Unknown\\Thrown', 'Unknown\\Thrown', Tier::CERTAIN, Tier::CERTAIN];
	}

	/**
	 * @dataProvider provideCatches
	 */
	public function testACatchTakesAClassThrownExactlyOrWithItsSubclasses(
		string $thrown,
		string $caught,
		int $exactly,
		int $orSubclass
	): void
	{
		require_once __DIR__ . '/Fixtures/Catches/classes.php';
		$resolver = new PhpstanCatchResolver($this->createReflectionProvider());

		self::assertSame($exactly, $resolver->catches(ThrownClass::exactly($thrown), $caught), 'exactly');
		self::assertSame($orSubclass, $resolver->catches(ThrownClass::orSubclass($thrown), $caught), 'or a subclass');
	}

}
