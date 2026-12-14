<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;
use function ltrim;
use function strtolower;

/**
 * The catches decided by PHPStan's classes: CERTAIN when the caught class is a supertype of the thrown one; for a class
 * thrown exactly NEVER otherwise, for one that may be a subclass NEVER only when no subclass can be of the caught class
 * (unrelated classes, a final class not implementing a caught interface), as PHPStan's ObjectType::isSuperTypeOf()
 * decides. An interface or an abstract class is never thrown exactly; a class PHPStan does not know compares by name.
 */
final class PhpstanCatchResolver implements CatchResolver
{

	private ReflectionProvider $reflectionProvider;

	public function __construct(ReflectionProvider $reflectionProvider)
	{
		$this->reflectionProvider = $reflectionProvider;
	}

	public function catches(ThrownClass $thrown, string $caught): int
	{
		$name = $thrown->getName();
		$caught = ltrim($caught, '\\');
		if (strtolower($caught) === 'throwable' || strtolower($caught) === strtolower($name)) {
			return Tier::CERTAIN;
		}

		if (!$this->reflectionProvider->hasClass($name) || !$this->reflectionProvider->hasClass($caught)) {
			return Tier::POSSIBLE;
		}

		$class = $this->reflectionProvider->getClass($name);
		$answer = (new ObjectType($this->reflectionProvider->getClass($caught)->getName()))
			->isSuperTypeOf(new ObjectType($class->getName()));
		if ($answer->yes()) {
			return Tier::CERTAIN;
		}

		if ($thrown->isExact() && !$class->isInterface() && !$class->isAbstract()) {
			return Tier::NEVER;
		}

		return $answer->no() ? Tier::NEVER : Tier::POSSIBLE;
	}

	public function fingerprint(): string
	{
		return 'phpstan';
	}

}
