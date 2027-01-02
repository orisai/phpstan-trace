<?php declare(strict_types = 1);

namespace OriPhpstan\Trace;

use InvalidArgumentException;
use function array_key_exists;
use function array_keys;
use function array_values;
use function gettype;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function sprintf;
use function var_export;

/**
 * The options under parameters.orisai.trace, every key defaulted by the core's extension.neon.
 *
 * @internal
 */
final class TraceConfiguration
{

	private const PATH = ['parameters', 'orisai', 'trace'];

	private const KEYS = ['traceModelledBodies', 'testPaths', 'additionalTestPaths', 'countTestDoubles'];

	private bool $traceModelledBodies;

	/** @var list<string>|null */
	private ?array $testPaths;

	/** @var list<string> */
	private array $additionalTestPaths;

	private bool $countTestDoubles;

	/**
	 * @param array<mixed> $config
	 */
	public function __construct(array $config)
	{
		foreach (array_keys($config) as $key) {
			if ($key === 'packageType') {
				throw new InvalidArgumentException(sprintf(
					"The item '%s' is removed, set PHPStan's 'parameters\u{a0}›\u{a0}projectType' instead: closed for a project, open for a library.",
					self::path($key),
				));
			}

			if (!in_array($key, self::KEYS, true)) {
				throw new InvalidArgumentException(sprintf("Unexpected item '%s'.", self::path((string) $key)));
			}
		}

		foreach (self::KEYS as $key) {
			if (!array_key_exists($key, $config)) {
				throw new InvalidArgumentException(sprintf("The mandatory item '%s' is missing.", self::path($key)));
			}
		}

		$traceModelledBodies = $config['traceModelledBodies'];
		if (!is_bool($traceModelledBodies)) {
			throw self::expected('traceModelledBodies', 'bool', $traceModelledBodies);
		}

		$countTestDoubles = $config['countTestDoubles'];
		if (!is_bool($countTestDoubles)) {
			throw self::expected('countTestDoubles', 'bool', $countTestDoubles);
		}

		$this->traceModelledBodies = $traceModelledBodies;
		$this->countTestDoubles = $countTestDoubles;
		$this->testPaths = $config['testPaths'] === null
			? null
			: self::paths('testPaths', 'list or null', $config['testPaths']);
		$this->additionalTestPaths = self::paths('additionalTestPaths', 'list', $config['additionalTestPaths']);
	}

	public function traceModelledBodies(): bool
	{
		return $this->traceModelledBodies;
	}

	/**
	 * @return list<string>|null
	 */
	public function testPaths(): ?array
	{
		return $this->testPaths;
	}

	/**
	 * @return list<string>
	 */
	public function additionalTestPaths(): array
	{
		return $this->additionalTestPaths;
	}

	/** Experimental: whether test doubles count as subclasses of a closed project (Hierarchy\Finality). */
	public function countTestDoubles(): bool
	{
		return $this->countTestDoubles;
	}

	/**
	 * @param mixed $value
	 * @return list<string>
	 */
	private static function paths(string $key, string $type, $value): array
	{
		if (!is_array($value) || array_values($value) !== $value) {
			throw self::expected($key, $type, $value);
		}

		$paths = [];
		foreach ($value as $index => $path) {
			if (!is_string($path)) {
				throw self::expected($key . "\u{a0}›\u{a0}" . $index, 'string', $path);
			}

			$paths[] = $path;
		}

		return $paths;
	}

	private static function path(string $key): string
	{
		return implode("\u{a0}›\u{a0}", [...self::PATH, $key]);
	}

	/**
	 * @param mixed $value
	 */
	private static function expected(string $key, string $type, $value): InvalidArgumentException
	{
		$given = is_bool($value) || is_int($value) || is_string($value) || $value === null
			? var_export($value, true)
			: gettype($value);

		return new InvalidArgumentException(
			sprintf("The item '%s' expects to be %s, %s given.", self::path($key), $type, $given),
		);
	}

}
