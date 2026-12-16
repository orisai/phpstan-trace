<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Dispatch;

use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use function array_slice;
use function count;
use function strtolower;

/**
 * Whether a call may take an argument by reference, by the callee's declaration: a function by its name, a method of
 * the receiver's class, a constructor of the class `new` names.
 */
final class ArgumentPassing
{

	private ReflectionProvider $reflectionProvider;

	public function __construct(ReflectionProvider $reflectionProvider)
	{
		$this->reflectionProvider = $reflectionProvider;
	}

	/**
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param ClassReflection|null $lexicalClass the class whose code makes the call (`self`, `static`, `parent`), null
	 *     in a function or a script's top level
	 * @param callable(Expr): (ClassReflection|null) $receiverOf the class of a method call's receiver, null where it is
	 *     not known
	 * @param callable(string): void $read told the file of each declaration read
	 * @return bool true also where the callee is not known
	 */
	public function byReference(
		CallLike $call,
		int $position,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		callable $receiverOf,
		callable $read
	): bool
	{
		return $this->declared($call, $position, $effects, $lexicalClass, $receiverOf, $read) ?? true;
	}

	/**
	 * @param VariableEffects $effects the facts of the body making the call
	 * @param ClassReflection|null $lexicalClass as for byReference()
	 * @param callable(Expr): (ClassReflection|null) $receiverOf
	 * @param callable(string): void $read
	 * @return bool|null null where the callee is not known
	 */
	public function declared(
		CallLike $call,
		int $position,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		callable $receiverOf,
		callable $read
	): ?bool
	{
		$args = [];
		foreach ($call->getRawArgs() as $arg) {
			if ($arg instanceof Arg) {
				$args[] = $arg;
			}
		}

		$arg = $args[$position] ?? null;
		$variants = $arg === null ? null : $this->calleeVariants($call, $effects, $lexicalClass, $receiverOf, $read);
		if ($arg === null || $variants === null) {
			return null;
		}

		foreach ($variants as $variant) {
			$parameters = $variant->getParameters();
			$last = $parameters === [] ? null : $parameters[count($parameters) - 1];
			$variadic = $last !== null && $last->isVariadic() ? $last : null;
			if ($arg->unpack) {
				$taken = array_slice($parameters, $position);
			} elseif ($arg->name !== null) {
				$taken = [$variadic];
				foreach ($parameters as $parameter) {
					if ($parameter->getName() === $arg->name->toString()) {
						$taken = [$parameter];
					}
				}
			} else {
				$taken = [$parameters[$position] ?? $variadic];
			}

			foreach ($taken as $parameter) {
				if ($parameter !== null && !$parameter->passedByReference()->no()) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param callable(Expr): (ClassReflection|null) $receiverOf
	 * @param callable(string): void $read
	 * @return list<ParametersAcceptor>|null null where the callee is not known
	 */
	private function calleeVariants(
		CallLike $call,
		VariableEffects $effects,
		?ClassReflection $lexicalClass,
		callable $receiverOf,
		callable $read
	): ?array
	{
		if ($call instanceof FuncCall) {
			$fact = $effects->callOf($call);

			return $fact === null ? null : $this->functionVariants($fact->getFunctionCandidates(), $read);
		}

		if ($call instanceof New_) {
			if (!$call->class instanceof Name) {
				return null;
			}

			$class = $this->named($call->class, $lexicalClass);
			if (
				$class === null
				|| (strtolower(
					$call->class->toString(),
				) === 'static' && ($lexicalClass === null || !$lexicalClass->isFinal()))
			) {
				return null;
			}

			$constructor = $class->getNativeReflection()->getConstructor();
			if ($constructor === null) {
				self::readClass($class, $read);

				return [];
			}

			return $this->methodVariants($class, $constructor->getName(), $read);
		}

		if ($call instanceof StaticCall) {
			if (!$call->class instanceof Name || !$call->name instanceof Identifier) {
				return null;
			}

			$class = $this->named($call->class, $lexicalClass);
			$constructor = strtolower($call->name->toString()) === '__construct';

			return $class === null || ($constructor && strtolower($call->class->toString()) === 'static')
				? null
				: $this->methodVariants($class, $call->name->toString(), $read);
		}

		if (($call instanceof MethodCall || $call instanceof NullsafeMethodCall) && $call->name instanceof Identifier) {
			$class = $receiverOf($call->var);

			return $class === null ? null : $this->methodVariants($class, $call->name->toString(), $read);
		}

		return null;
	}

	/**
	 * @param list<string> $candidates
	 * @param callable(string): void $read
	 * @return list<ParametersAcceptor>|null
	 */
	private function functionVariants(array $candidates, callable $read): ?array
	{
		foreach ($candidates as $candidate) {
			$name = new Name($candidate);
			if (!$this->reflectionProvider->hasFunction($name, null)) {
				continue;
			}

			$function = $this->reflectionProvider->getFunction($name, null);
			$file = $function->getFileName();
			if ($file !== null) {
				$read($file);
			}

			return $function->getVariants();
		}

		return null;
	}

	/**
	 * @param callable(string): void $read
	 * @return list<ParametersAcceptor>|null
	 */
	private function methodVariants(ClassReflection $class, string $name, callable $read): ?array
	{
		if (!$class->hasNativeMethod($name)) {
			return null;
		}

		$method = $class->getNativeMethod($name);
		self::readClass($method->getDeclaringClass(), $read);

		return $method->getVariants();
	}

	/**
	 * @param callable(string): void $read
	 */
	private static function readClass(ClassReflection $class, callable $read): void
	{
		$file = $class->getFileName();
		if ($file !== null) {
			$read($file);
		}
	}

	private function named(Name $name, ?ClassReflection $lexicalClass): ?ClassReflection
	{
		$lower = strtolower($name->toString());
		if ($lower === 'self' || $lower === 'static' || $lower === 'parent') {
			if ($lexicalClass === null) {
				return null;
			}

			return $lower === 'parent' ? $lexicalClass->getParentClass() : $lexicalClass;
		}

		return $this->reflectionProvider->hasClass($name->toString())
			? $this->reflectionProvider->getClass($name->toString())
			: null;
	}

}
