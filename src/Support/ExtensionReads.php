<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use Closure;
use PHPStan\Analyser\ResultCache\ClassResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\ConstantResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\FileResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\FunctionResultCacheValueExtension;
use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Reflection\ClassReflection;
use function array_fill_keys;
use function array_keys;
use function array_values;
use function strtolower;

/**
 * What the extensions asked during a walk read besides the declarations PHPStan reflects, as they declare it to
 * PHPStan's DependencyTracker.
 *
 * @phpstan-type Values array<string, array{string, string, string|null}>
 */
final class ExtensionReads
{

	private ValueDependencyCollector $collector;

	/** @var array<string, true> the extensions whose values rest on declarations, or are compared by the dependent */
	private array $comparable;

	/**
	 * @param list<class-string<ResultCacheValueExtension>> $compared the extensions whose values the dependent compares itself
	 */
	public function __construct(ValueDependencyCollector $collector, array $compared = [])
	{
		$this->collector = $collector;
		$this->comparable = array_fill_keys([
			ClassResultCacheValueExtension::class,
			ConstantResultCacheValueExtension::class,
			FunctionResultCacheValueExtension::class,
			...$compared,
		], true);
	}

	/**
	 * Runs the walk and gives what the extensions declared meanwhile; what they declare in a walk within it is of that one.
	 *
	 * @template T
	 * @param callable(): T $walk
	 * @return array{T, Values}
	 */
	public function during(callable $walk): array
	{
		// Recorded as for a rule on collected data, a value is not asked for: the dependent's may not be there yet.
		$outer = $this->swap([]);
		try {
			$result = $walk();
		} finally {
			$values = $this->swap($outer);
		}

		return [$result, $values ?? []];
	}

	/**
	 * The files whose whole content the walk may rest on.
	 *
	 * @param Values $values
	 * @param list<ClassReflection> $classes the classes the walk depended on
	 * @return list<string>|null null for any file it depended on
	 */
	public function files(array $values, array $classes): ?array
	{
		$files = [];
		foreach ([$values, ...$this->describing($classes)] as $declared) {
			foreach ($declared as [$extension, $key]) {
				if ($extension === FileResultCacheValueExtension::class) {
					$files[$key] = $key;
				} elseif (!isset($this->comparable[$extension])) {
					return null;
				}
			}
		}

		return array_values($files);
	}

	/**
	 * What the extensions describing the classes declared, which PHPStan asks once per process.
	 *
	 * @param list<ClassReflection> $classes
	 * @return list<Values>
	 */
	private function describing(array $classes): array
	{
		/** @var array<string, array<string, array{string, string, string}>> $byClass */
		$byClass = Closure::bind(
			static fn (ValueDependencyCollector $collector): array => $collector->classDeclarations,
			null,
			ValueDependencyCollector::class,
		)($this->collector);
		if ($byClass === []) {
			return [];
		}

		$values = [];
		foreach ($classes as $class) {
			foreach ([$class->getName(), ...array_keys($class->getAncestors())] as $name) {
				$name = strtolower($name);
				if (isset($byClass[$name])) {
					$values[$name] = $byClass[$name];
				}
			}
		}

		return array_values($values);
	}

	/**
	 * @param Values|null $values
	 * @return Values|null
	 */
	private function swap(?array $values): ?array
	{
		return Closure::bind(
			static function (ValueDependencyCollector $collector) use ($values): ?array {
				$swapped = $collector->collectedDataRuleValues;
				$collector->collectedDataRuleValues = $values;
				// What is remembered with the walk before is declared again.
				self::$context++;

				return $swapped;
			},
			null,
			ValueDependencyCollector::class,
		)($this->collector);
	}

}
