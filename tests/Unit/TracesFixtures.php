<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\TraceHooks;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PHPStan\Parser\Parser;
use function assert;
use function implode;
use function realpath;
use function strlen;
use function strncmp;

/** A method of a fixture traced with TracedValueHooks: the marks every way out of it carries, by how it leaves. */
trait TracesFixtures
{

	/**
	 * @param class-string $class
	 * @return array<string, string>
	 */
	public function trace(string $class, string $method): array
	{
		return $this->traceCounting($class, $method)[0];
	}

	/**
	 * The marks by way out and how many paths entered a body.
	 *
	 * @param class-string $class
	 * @return array{array<string, string>, int}
	 */
	public function traceCounting(
		string $class,
		string $method,
		?MarkState $marks = null,
		?TraceHooks $hooks = null
	): array
	{
		$reflectionProvider = self::createReflectionProvider();
		$root = realpath(__DIR__ . '/Fixtures');
		self::assertNotFalse($root);

		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$composer = new Composer(
			$reflectionProvider,
			new MethodSummaries($parser),
			new CallResolver(),
			new VendorBoundary(static fn (string $file): bool => strncmp($file, $root, strlen($root)) === 0),
			$hooks ?? new TracedValueHooks(),
			$reflectionProvider->getClass($class),
		);

		$flow = $composer->invokeNamed($method, [new PathState([], $marks ?? new MarkState([]))]);
		$result = [];
		foreach ($flow->buckets() as $bucket) {
			$joined = null;
			foreach ($flow->states($bucket) as $state) {
				$joined = $joined === null ? $state->getDomain() : $joined->joinedWith($state->getDomain(), '');
			}

			assert($joined instanceof MarkState);
			$marks = [];
			foreach ($joined->getMarks() as $mark => $certainty) {
				$marks[] = $mark . ($certainty === 'always' ? '' : ' (maybe)');
			}

			$result[$bucket] = implode(', ', $marks);
		}

		return [$result, $composer->getBodiesEntered()];
	}

}
