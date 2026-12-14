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
 * The decision every finality site asks: is this class (or this method or constant of it) effectively final here? Final by
 * keyword; or a closed project (`projectType: closed`) whose scanned files declare no subclass of the class (overriding
 * the method, redeclaring the constant) and, when test doubles count, double neither. Production subclasses always
 * count. Test doubles - subclasses declared in test code (TestCode) and generated doubles (createMock(), Mockery,
 * Prophecy, ...) - count when $countTestDoubles is on, and always for a question asked from test code, whose own analysis
 * sees its doubles as what they are. A generated double replaces every non-final method and redeclares no constant; a
 * declared one replaces the methods and constants it declares.
 * The index is read in every project type: evidence of a subclass (EXTENDED, DOUBLED, UNKNOWN_DOUBLES) answers the same
 * in an open project; only its absence differs, final in a closed project, open for LIBRARY in an open one, which the
 * dependents read as written.
 * An abstract class is answered from its subclasses as any class is (its code runs in them). An interface is answered
 * from its implementations: any one replaces every method. A trait is never a receiver (PHPStan reads its body as each
 * using class's), so it is answered open (NOT_A_CLASS) and asked about through the using class.
 * An answer resting on the index is tracked as a value dependency of the analysed file (ClassHierarchyValueExtension)
 * when the scope can track it; a consumer without a scope records getDependency() itself.
 *
 * @phpstan-import-type Subclass from HierarchyAnswer
 */
final class Finality
{

	public const TESTS = "\0tests";

	public const WRITES = "\0writes";

	public const ALIASES = "\0aliases";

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

	/**
	 * The class a name stands for in the scanned code: the original of a literal class_alias() (ClassHierarchy), so an
	 * alias and its original are answered as one class whichever declaration PHPStan reflects for the alias. The
	 * resolution's dependency (aliasDependency()) is tracked on the scope.
	 */
	public function canonicalName(string $class, ?Scope $scope = null): string
	{
		$this->trackAliases($class, $scope);

		return $this->hierarchy->canonicalName($class);
	}

	/**
	 * The value dependency of resolving the name (canonicalName(), canonicalClass()): it moves when an alias for or of the
	 * name appears or goes, in any scanned file.
	 *
	 * @return array{class-string<ClassHierarchyValueExtension>, string}
	 */
	public function aliasDependency(string $class): array
	{
		return [ClassHierarchyValueExtension::class, strtolower($class) . self::ALIASES];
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

	/** Whether `static::NAME` read in the class names the class's constant: no counted subclass redeclares it. */
	public function ofConstant(
		ClassReflection $class,
		string $constant,
		?string $consumerFile = null,
		?Scope $scope = null
	): FinalityAnswer
	{
		return $this->answer($class, null, $constant, $consumerFile, $scope);
	}

	/**
	 * What the index knows of the class's subclasses, asked from the file (its test code counted as for the other
	 * answers), in either project type: their declarations, the concrete ones, their constructors, their doubles; null
	 * where the index does not answer (a final class, an enum, a trait, a class not declared once in the scanned set). The
	 * answer's dependency (dependency()) is tracked on the scope; the properties the subclasses write are not covered by
	 * it, ask writersOf().
	 */
	public function hierarchyOf(
		ClassReflection $class,
		?string $consumerFile = null,
		?Scope $scope = null
	): ?HierarchyAnswer
	{
		return $this->index($class, $consumerFile, $scope, false);
	}

	/**
	 * The counted subclasses that may write the property (HierarchyAnswer::getWriters()); null as for hierarchyOf(). The
	 * dependency tracked on the scope is dependency(…, true), as for accessorsOf().
	 *
	 * @return list<Subclass>|null
	 */
	public function writersOf(
		ClassReflection $class,
		string $property,
		?string $consumerFile = null,
		?Scope $scope = null
	): ?array
	{
		$answer = $this->index($class, $consumerFile, $scope, true);

		return $answer === null ? null : $answer->getWriters($property);
	}

	/**
	 * The counted subclasses whose code accesses the property at all, read or written (HierarchyAnswer::getAccessors()):
	 * one may change what the property holds without writing it. Null as for hierarchyOf(); the dependency tracked on the
	 * scope is dependency(…, true), so a body edit moves only that one.
	 *
	 * @return list<Subclass>|null
	 */
	public function accessorsOf(
		ClassReflection $class,
		string $property,
		?string $consumerFile = null,
		?Scope $scope = null
	): ?array
	{
		$answer = $this->index($class, $consumerFile, $scope, true);

		return $answer === null ? null : $answer->getAccessors($property);
	}

	/**
	 * The value dependency an answer about the class asked from the file rests on (with $writes, one reading the
	 * properties the subclasses write); null when no index answer does.
	 *
	 * @return array{class-string<ClassHierarchyValueExtension>, string}|null
	 */
	public function dependency(ClassReflection $class, ?string $consumerFile, bool $writes = false): ?array
	{
		$asked = $class;
		$class = $this->resolved($class);
		if ($class->isFinalByKeyword() || $class->isEnum() || $class->isTrait()) {
			return null;
		}

		return [
			ClassHierarchyValueExtension::class,
			$this->key($asked->getName(), $consumerFile) . ($writes ? self::WRITES : ''),
		];
	}

	/**
	 * Whether the absence of evidence answers final (`projectType: closed`); in an open project only evidence of a subclass
	 * answers.
	 */
	public function isClosedProject(): bool
	{
		return $this->packageType->get() === PackageType::PROJECT;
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
		$asked = $class->getName();
		$class = $this->resolved($class);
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
			$scope->trackValueDependency(ClassHierarchyValueExtension::class, $this->key($asked, $consumerFile));
		}

		$answer = $this->hierarchy->answer($asked, $withTests);
		if (!$this->declaredAt($answer, $class)) {
			return new FinalityAnswer(
				FinalityAnswer::OPEN,
				FinalityAnswer::NOT_SCANNED,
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

			return $this->unextended(FinalityAnswer::CLOSED, $name, $method, $constant, $interface);
		}

		$uncounted = $this->replacing($answer->getTestSubclasses(), $interface, $method, $constant) !== []
			|| ($doubles && ($answer->getDoubles() !== [] || $answer->getUnknownDoubles() !== []));

		return $this->unextended(
			$uncounted ? FinalityAnswer::CLOSED_TESTS_UNCOUNTED : FinalityAnswer::CLOSED,
			$name,
			$method,
			$constant,
			$interface,
		);
	}

	/**
	 * No evidence of a subclass: final in a closed project, read as written (LIBRARY) in an open one.
	 *
	 * @param FinalityAnswer::CLOSED|FinalityAnswer::CLOSED_TESTS_UNCOUNTED $kind
	 */
	private function unextended(
		string $kind,
		string $name,
		?string $method,
		?string $constant,
		bool $interface
	): FinalityAnswer
	{
		return $this->isClosedProject()
			? new FinalityAnswer($kind, null, $name, $method, $constant, $interface)
			: new FinalityAnswer(FinalityAnswer::OPEN, FinalityAnswer::LIBRARY, $name, $method, $constant, $interface);
	}

	private function index(ClassReflection $class, ?string $consumerFile, ?Scope $scope, bool $writes): ?HierarchyAnswer
	{
		$dependency = $class->isAnonymous() ? null : $this->dependency($class, $consumerFile, $writes);
		if ($dependency === null) {
			return null;
		}

		if ($scope instanceof DependencyTracker) {
			$scope->trackValueDependency($dependency[0], $dependency[1]);
		}

		$answer = $this->hierarchy->answer($class->getName(), $this->withTests($consumerFile));

		return $this->declaredAt($answer, $this->resolved($class)) ? $answer : null;
	}

	/**
	 * The named class-likes the file declares in code that may run (ClassHierarchy::declaredIn()), null where the index
	 * did not read the file. A file's own content decides it.
	 *
	 * @return list<string>|null
	 */
	public function declaredIn(string $file): ?array
	{
		return $this->hierarchy->declaredIn($file);
	}

	/**
	 * The reflection of the class an alias stands for (canonicalName()); PHPStan may reflect a declaration of the alias's
	 * name that never runs (`if (false) { class Old extends New {} }` beside `class_alias(New::class, Old::class)`).
	 */
	public function canonicalClass(ClassReflection $class, ?Scope $scope = null): ClassReflection
	{
		if ($class->isAnonymous()) {
			return $class;
		}

		$this->trackAliases($class->getName(), $scope);

		return $this->resolved($class);
	}

	private function trackAliases(string $class, ?Scope $scope): void
	{
		if ($scope instanceof DependencyTracker) {
			$dependency = $this->aliasDependency($class);
			$scope->trackValueDependency($dependency[0], $dependency[1]);
		}
	}

	/** An answer's own dependency is on the asked name, whose digest moves with the original's and with the alias. */
	private function resolved(ClassReflection $class): ClassReflection
	{
		if ($class->isAnonymous()) {
			return $class;
		}

		$name = $this->hierarchy->canonicalName($class->getName());

		return strtolower($name) !== strtolower($class->getName()) && $this->reflectionProvider->hasClass($name)
			? $this->reflectionProvider->getClass($name)
			: $class;
	}

	private function declaredAt(HierarchyAnswer $answer, ClassReflection $class): bool
	{
		$file = $class->getFileName();
		$real = $file === null ? false : realpath($file);

		return $answer->isDeclaredOnce() && $real !== false && $answer->getFiles()[0] === $real;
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
	 * The subclasses replacing what is asked: for a class, any; for a method of an interface, any implementation (it
	 * may inherit the method from a class outside the interface's hierarchy); otherwise those declaring the member.
	 *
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
	 * @param array<string, mixed> $methods
	 * @param list<string> $foreignTraits
	 */
	private function declares(array $methods, array $foreignTraits, string $method): bool
	{
		if (isset($methods[strtolower($method)])) {
			return true;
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
	 * @param array<string, mixed> $constants
	 * @param list<string> $foreignTraits
	 */
	private function declaresConstant(array $constants, array $foreignTraits, string $constant): bool
	{
		if (isset($constants[$constant])) {
			return true;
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
