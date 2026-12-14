<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;
use function ltrim;
use function strtolower;

/**
 * The catches decided by PHPStan's classes (ObjectType::isSuperTypeOf()); a class PHPStan does not know compares by
 * name.
 */
final class PhpstanCatchResolver implements CatchResolver
{

	private ReflectionProvider $reflectionProvider;

	public function __construct(ReflectionProvider $reflectionProvider)
	{
		$this->reflectionProvider = $reflectionProvider;
	}

	/**
	 * @return int CERTAIN when the caught class is a supertype of the thrown one; NEVER when no exception of the thrown
	 *     class can be of it (a class thrown exactly that is no interface and not abstract, or unrelated classes)
	 */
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
