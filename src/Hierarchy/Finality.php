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

/**
 * The decision every finality site asks: is this class (or this method of it) effectively final here? Final by keyword;
 * or a closed project (`projectType: closed`) whose scanned files declare no subclass of the class (overriding the
 * method) and, when test doubles count, double neither. Production subclasses always count. Test doubles - subclasses
 * declared in test code (TestCode) and generated doubles (createMock(), Mockery, Prophecy, ...) - count when
 * $countTestDoubles is on, and always for a question asked from test code, whose own analysis sees its doubles as what
 * they are. A generated double replaces every non-final method; a declared one the methods it declares.
 *
 * An answer resting on the index is tracked as a value dependency of the analysed file (ClassHierarchyValueExtension)
 * when the scope can track it; a consumer without a scope records getDependency() itself.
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
		return $this->answer($class, null, $consumerFile, $scope);
	}

	public function ofMethod(
		ClassReflection $receiver,
		string $method,
		?string $consumerFile = null,
		?Scope $scope = null
	): FinalityAnswer
	{
		return $this->answer($receiver, $method, $consumerFile, $scope);
	}

	/**
	 * The value dependency an answer about the class asked from the file rests on; null when no index answer does.
	 *
	 * @return array{class-string<ClassHierarchyValueExtension>, string}|null
	 */
	public function dependency(ClassReflection $class, ?string $consumerFile): ?array
	{
		if ($this->packageType->get() !== PackageType::PROJECT || $class->isFinalByKeyword() || $class->isEnum()) {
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
		?string $consumerFile,
		?Scope $scope
	): FinalityAnswer
	{
		$name = $class->getName();
		if ($class->isFinalByKeyword() || $class->isEnum() || $class->isAnonymous()) {
			return new FinalityAnswer(FinalityAnswer::KEYWORD, null, $name, $method);
		}

		if ($method !== null && $class->hasNativeMethod($method)) {
			$native = $class->getNativeMethod($method);
			if ($native->isPrivate() || $native->isFinalByKeyword()->yes()) {
				return new FinalityAnswer(FinalityAnswer::KEYWORD, null, $name, $method);
			}
		}

		if ($this->packageType->get() !== PackageType::PROJECT) {
			return new FinalityAnswer(FinalityAnswer::OPEN, FinalityAnswer::LIBRARY, $name, $method);
		}

		if ($class->isInterface() || $class->isTrait() || $class->isAbstract()) {
			return new FinalityAnswer(FinalityAnswer::OPEN, FinalityAnswer::NOT_A_CLASS, $name, $method);
		}

		$withTests = $this->withTests($consumerFile);
		if ($scope instanceof DependencyTracker) {
			$scope->trackValueDependency(ClassHierarchyValueExtension::class, $this->key($name, $consumerFile));
		}

		$answer = $this->hierarchy->answer($name, $withTests);
		$file = $class->getFileName();
		$real = $file === null ? false : realpath($file);
		if (!$answer->isDeclaredOnce() || $real === false || $answer->getFiles()[0] !== $real) {
			return new FinalityAnswer(FinalityAnswer::OPEN, FinalityAnswer::NOT_SCANNED, $name, $method);
		}

		if (!$answer->isComplete()) {
			return new FinalityAnswer(FinalityAnswer::OPEN, FinalityAnswer::INCOMPLETE, $name, $method);
		}

		$extenders = $method === null ? $answer->getSubclasses() : $this->overriders($answer, $method);
		if ($extenders !== []) {
			return new FinalityAnswer(FinalityAnswer::OPEN, FinalityAnswer::EXTENDED, $name, $method);
		}

		if ($withTests) {
			if ($answer->getUnknownDoubles() !== []) {
				return new FinalityAnswer(FinalityAnswer::OPEN, FinalityAnswer::UNKNOWN_DOUBLES, $name, $method);
			}

			if ($answer->getDoubles() !== []) {
				return new FinalityAnswer(FinalityAnswer::OPEN, FinalityAnswer::DOUBLED, $name, $method);
			}

			return new FinalityAnswer(FinalityAnswer::CLOSED, null, $name, $method);
		}

		$tests = $method === null ? $answer->getTestSubclasses() : $this->testOverriders($answer, $method);
		$uncounted = $tests !== [] || $answer->getDoubles() !== [] || $answer->getUnknownDoubles() !== [];

		return new FinalityAnswer(
			$uncounted ? FinalityAnswer::CLOSED_TESTS_UNCOUNTED : FinalityAnswer::CLOSED,
			null,
			$name,
			$method,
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

	/**
	 * @return list<mixed>
	 */
	private function overriders(HierarchyAnswer $answer, string $method): array
	{
		$overriders = [];
		foreach ($answer->getOverriders($method) as $subclass) {
			if ($this->declares($subclass['methods'], $subclass['foreignTraits'], $method)) {
				$overriders[] = $subclass;
			}
		}

		return $overriders;
	}

	/**
	 * @return list<mixed>
	 */
	private function testOverriders(HierarchyAnswer $answer, string $method): array
	{
		$overriders = [];
		foreach ($answer->getTestSubclasses() as $subclass) {
			if ($this->declares($subclass['methods'], $subclass['foreignTraits'], $method)) {
				$overriders[] = $subclass;
			}
		}

		return $overriders;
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

}
