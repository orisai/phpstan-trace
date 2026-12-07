<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\TestCode;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use function realpath;
use function strtolower;

// The decision every finality site asks: is this class (or this method or constant of it) effectively final here? Final by
// keyword; or a closed project (`projectType: closed`) whose scanned files declare no subclass of the class (overriding
// the method, redeclaring the constant) and, when test doubles count, double neither. Production subclasses always
// count. Test doubles - subclasses declared in test code (TestCode) and generated doubles (createMock(), Mockery,
// Prophecy, ...) - count when $countTestDoubles is on, and always for a question asked from test code, whose own analysis
// sees its doubles as what they are. A generated double replaces every non-final method and redeclares no constant; a
// declared one replaces the methods and constants it declares.
// An abstract class is answered from its subclasses as any class is (its code runs in them). An interface is answered
// from its implementations: any one replaces every method. A trait is never a receiver (PHPStan reads its body as each
// using class's), so it is answered open (NOT_A_CLASS) and asked about through the using class.
// An answer resting on the index is tracked as a value dependency of the analysed file (ClassHierarchyValueExtension)
// when the scope can track it; a consumer without a scope records getDependency() itself.
/**
 * @phpstan-import-type Subclass from HierarchyAnswer
 */
final class Finality
{

	public const TESTS = "\0tests";

	private PackageType $packageType;

	private ClassHierarchy $hierarchy;

	private ReflectionProvider $reflectionProvider;

	private TestCode $testCode;

	private bool $countTestDoubles;

	public function __construct(
		PackageType $packageType,
		ClassHierarchy $hierarchy,
		ReflectionProvider $reflectionProvider,
		TestCode $testCode,
		bool $countTestDoubles
	)
	{
		$this->packageType = $packageType;
		$this->hierarchy = $hierarchy;
		$this->reflectionProvider = $reflectionProvider;
		$this->testCode = $testCode;
		$this->countTestDoubles = $countTestDoubles;
	}

	public function ofClass(ClassReflection $class, ?string $consumerFile = null, ?Scope $scope = null): FinalityAnswer
	{
		return $this->answer($class, null, null, $consumerFile, $scope);
	}

	public function ofMethod(
		ClassReflection $receiver,
		string $method,
		?string $consumerFile = null,
		?Scope $scope = null
	): FinalityAnswer
	{
		return $this->answer($receiver, $method, null, $consumerFile, $scope);
	}

	// Whether `static::NAME` read in the class names the class's constant: no counted subclass redeclares it.
	public function ofConstant(
		ClassReflection $class,
		string $constant,
		?string $consumerFile = null,
		?Scope $scope = null
	): FinalityAnswer
	{
		return $this->answer($class, null, $constant, $consumerFile, $scope);
	}

	// The value dependency an answer about the class asked from the file rests on; null when no index answer does.

	/**
	 * @return array{class-string<ClassHierarchyValueExtension>, string}|null
	 */
	public function dependency(ClassReflection $class, ?string $consumerFile): ?array
	{
		if (
			$this->packageType->get() !== PackageType::PROJECT
			|| $class->isFinalByKeyword()
			|| $class->isEnum()
			|| $class->isTrait()
		) {
			return null;
		}

		return [ClassHierarchyValueExtension::class, $this->key($class->getName(), $consumerFile)];
	}

	public function countsTestDoubles(): bool
	{
		return $this->countTestDoubles;
	}

	private function answer(
		ClassReflection $class,
		?string $method,
		?string $constant,
		?string $consumerFile,
		?Scope $scope
	): FinalityAnswer
	{
		$name = $class->getName();
		$interface = $class->isInterface();
		if ($class->isFinalByKeyword() || $class->isEnum() || $class->isAnonymous()) {
			return new FinalityAnswer(FinalityAnswer::KEYWORD, null, $name, $method, $constant, $interface);
		}

		if ($method !== null && $class->hasNativeMethod($method)) {
			$native = $class->getNativeMethod($method);
			if ($native->isPrivate() || $native->isFinalByKeyword()->yes()) {
				return new FinalityAnswer(FinalityAnswer::KEYWORD, null, $name, $method, $constant, $interface);
			}
		}

		if ($constant !== null && $class->hasConstant($constant)) {
			$reflection = $class->getConstant($constant);
			if ($reflection->isPrivate() || $reflection->isFinal()) {
				return new FinalityAnswer(FinalityAnswer::KEYWORD, null, $name, $method, $constant, $interface);
			}
		}

		if ($this->packageType->get() !== PackageType::PROJECT) {
			return new FinalityAnswer(
				FinalityAnswer::OPEN,
				FinalityAnswer::LIBRARY,
				$name,
				$method,
				$constant,
				$interface,
			);
		}

		if ($class->isTrait()) {
			return new FinalityAnswer(
				FinalityAnswer::OPEN,
				FinalityAnswer::NOT_A_CLASS,
				$name,
				$method,
				$constant,
				$interface,
			);
		}

		$withTests = $this->withTests($consumerFile);
		if ($scope instanceof DependencyTracker) {
			$scope->trackValueDependency(ClassHierarchyValueExtension::class, $this->key($name, $consumerFile));
		}

		$answer = $this->hierarchy->answer($name, $withTests);
		$file = $class->getFileName();
		$real = $file === null ? false : realpath($file);
		if (!$answer->isDeclaredOnce() || $real === false || $answer->getFiles()[0] !== $real) {
			return new FinalityAnswer(
				FinalityAnswer::OPEN,
				FinalityAnswer::NOT_SCANNED,
				$name,
				$method,
				$constant,
				$interface,
			);
		}

		if (!$answer->isComplete()) {
			return new FinalityAnswer(
				FinalityAnswer::OPEN,
				FinalityAnswer::INCOMPLETE,
				$name,
				$method,
				$constant,
				$interface,
			);
		}

		if ($this->replacing($answer->getSubclasses(), $interface, $method, $constant) !== []) {
			return new FinalityAnswer(
				FinalityAnswer::OPEN,
				FinalityAnswer::EXTENDED,
				$name,
				$method,
				$constant,
				$interface,
			);
		}

		// A generated double redeclares no constant.
		$doubles = $constant === null;
		if ($withTests) {
			if ($doubles && $answer->getUnknownDoubles() !== []) {
				return new FinalityAnswer(
					FinalityAnswer::OPEN,
					FinalityAnswer::UNKNOWN_DOUBLES,
					$name,
					$method,
					$constant,
					$interface,
				);
			}

			if ($doubles && $answer->getDoubles() !== []) {
				return new FinalityAnswer(
					FinalityAnswer::OPEN,
					FinalityAnswer::DOUBLED,
					$name,
					$method,
					$constant,
					$interface,
				);
			}

			return new FinalityAnswer(FinalityAnswer::CLOSED, null, $name, $method, $constant, $interface);
		}

		$uncounted = $this->replacing($answer->getTestSubclasses(), $interface, $method, $constant) !== []
			|| ($doubles && ($answer->getDoubles() !== [] || $answer->getUnknownDoubles() !== []));

		return new FinalityAnswer(
			$uncounted ? FinalityAnswer::CLOSED_TESTS_UNCOUNTED : FinalityAnswer::CLOSED,
			null,
			$name,
			$method,
			$constant,
			$interface,
		);
	}

	private function withTests(?string $consumerFile): bool
	{
		return $this->countTestDoubles || ($consumerFile !== null && $this->testCode->isTest($consumerFile));
	}

	private function key(string $class, ?string $consumerFile): string
	{
		return strtolower($class) . ($this->withTests($consumerFile) ? self::TESTS : '');
	}

	// The subclasses replacing what is asked: for a class, any; for a method of an interface, any implementation (it
	// may inherit the method from a class outside the interface's hierarchy); otherwise those declaring the member.

	/**
	 * @param list<Subclass> $subclasses
	 * @return list<Subclass>
	 */
	private function replacing(array $subclasses, bool $interface, ?string $method, ?string $constant): array
	{
		$replacing = [];
		foreach ($subclasses as $subclass) {
			if ($constant !== null) {
				$replaces = $this->declaresConstant($subclass['constants'], $subclass['foreignTraits'], $constant);
			} elseif ($method === null || $interface) {
				$replaces = $subclass['kind'] !== DeclarationScanner::INTERFACE_;
			} else {
				$replaces = $this->declares($subclass['methods'], $subclass['foreignTraits'], $method);
			}

			if ($replaces) {
				$replacing[] = $subclass;
			}
		}

		return $replacing;
	}

	/**
	 * @param list<string> $methods
	 * @param list<string> $foreignTraits
	 */
	private function declares(array $methods, array $foreignTraits, string $method): bool
	{
		$lower = strtolower($method);
		foreach ($methods as $declared) {
			if ($declared === $lower) {
				return true;
			}
		}

		foreach ($foreignTraits as $trait) {
			if (!$this->reflectionProvider->hasClass($trait)) {
				return true;
			}

			$reflection = $this->reflectionProvider->getClass($trait);
			if (!$reflection->isTrait() || $reflection->getNativeReflection()->hasMethod($method)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $constants
	 * @param list<string> $foreignTraits
	 */
	private function declaresConstant(array $constants, array $foreignTraits, string $constant): bool
	{
		foreach ($constants as $declared) {
			if ($declared === $constant) {
				return true;
			}
		}

		foreach ($foreignTraits as $trait) {
			if (!$this->reflectionProvider->hasClass($trait)) {
				return true;
			}

			$reflection = $this->reflectionProvider->getClass($trait);
			if (!$reflection->isTrait() || $reflection->getNativeReflection()->hasConstant($constant)) {
				return true;
			}
		}

		return false;
	}

}
