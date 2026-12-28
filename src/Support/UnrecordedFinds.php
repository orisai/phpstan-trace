<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use Closure;
use PHPStan\Analyser\ValueDependencyCollector;

/**
 * Looks symbols up without the analysed file, or the rule on collected data, depending on those found: only what is
 * absent is an answer. What is absent and what the declarations resolved meanwhile found is recorded as ever.
 *
 * @internal
 */
final class UnrecordedFinds
{

	private ValueDependencyCollector $collector;

	public function __construct(ValueDependencyCollector $collector)
	{
		$this->collector = $collector;
	}

	/**
	 * @template T
	 * @param callable(): T $lookUp
	 * @return T
	 */
	public function during(callable $lookUp)
	{
		[$found, $values] = $this->recorded();
		try {
			return $lookUp();
		} finally {
			$this->forget($found, $values);
		}
	}

	/**
	 * @return array{array<ValueDependencyCollector::KIND_*, array<string, string>>, array<string, array{string, string, string|null}>|null}
	 */
	private function recorded(): array
	{
		return Closure::bind(
			static fn (ValueDependencyCollector $collector): array => [
				$collector->analysisFoundSymbols,
				$collector->collectedDataRuleValues,
			],
			null,
			ValueDependencyCollector::class,
		)($this->collector);
	}

	/**
	 * @param array<ValueDependencyCollector::KIND_*, array<string, string>> $found
	 * @param array<string, array{string, string, string|null}>|null $values
	 */
	private function forget(array $found, ?array $values): void
	{
		Closure::bind(
			static function (ValueDependencyCollector $collector) use ($found, $values): void {
				$forgotten = $collector->analysisFoundSymbols !== $found;
				$collector->analysisFoundSymbols = $found;
				$recorded = $collector->collectedDataRuleValues;
				foreach ($values === null || $recorded === $values ? [] : $recorded ?? [] as $id => $value) {
					// The value of a symbol found is asked for later.
					if ($value[2] === null && !isset($values[$id])) {
						unset($collector->collectedDataRuleValues[$id]);
						$forgotten = true;
					}
				}

				if ($forgotten) {
					// A symbol looked up again is recorded again.
					self::$context++;
				}
			},
			null,
			ValueDependencyCollector::class,
		)($this->collector);
	}

}
