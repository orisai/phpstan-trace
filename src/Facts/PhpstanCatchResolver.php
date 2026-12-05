<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;
use function ltrim;
use function strtolower;

// The catches decided by PHPStan's classes, as PHPStan decides a catch: the caught class a supertype of the thrown one
// (CERTAIN), unrelated classes or a final class not implementing a caught interface (NEVER); a class PHPStan does not
// know compares by name.
final class PhpstanCatchResolver implements CatchResolver
{

	private ReflectionProvider $reflectionProvider;

	public function __construct(ReflectionProvider $reflectionProvider)
	{
		$this->reflectionProvider = $reflectionProvider;
	}

	public function catches(string $thrown, string $caught): int
	{
		$thrown = ltrim($thrown, '\\');
		$caught = ltrim($caught, '\\');
		if (strtolower($caught) === 'throwable' || strtolower($caught) === strtolower($thrown)) {
			return Tier::CERTAIN;
		}

		if (!$this->reflectionProvider->hasClass($thrown) || !$this->reflectionProvider->hasClass($caught)) {
			return Tier::POSSIBLE;
		}

		$answer = (new ObjectType($this->reflectionProvider->getClass($caught)->getName()))
			->isSuperTypeOf(new ObjectType($this->reflectionProvider->getClass($thrown)->getName()));
		if ($answer->yes()) {
			return Tier::CERTAIN;
		}

		return $answer->no() ? Tier::NEVER : Tier::POSSIBLE;
	}

	public function fingerprint(): string
	{
		return 'phpstan';
	}

}
