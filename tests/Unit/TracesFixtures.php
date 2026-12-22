<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\Flow;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\TraceHooks;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Ir\CallableCreation;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\NodeFinder;
use PHPStan\Parser\Parser;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;
use function assert;
use function count;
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
	 * The top level of a fixture script traced as a script: the marks every way out of it carries.
	 *
	 * @return array<string, string>
	 */
	public function traceScript(string $file): array
	{
		$reflectionProvider = self::createReflectionProvider();
		$root = realpath(__DIR__ . '/Fixtures');
		self::assertNotFalse($root);

		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$summaries = new MethodSummaries($parser);
		$composer = new Composer(
			$reflectionProvider,
			$summaries,
			new CallResolver(),
			new VendorBoundary(static fn (string $path): bool => strncmp($path, $root, strlen($root)) === 0),
			new TracedValueHooks(),
			$reflectionProvider->getClass(Traced::class),
		);
		$node = $summaries->scriptNode($file);
		self::assertNotNull($node);

		return self::marksOf($composer->invokeScript($node, $file, 'script', [new PathState([], new MarkState([]))]));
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

		return [self::marksOf($flow), $composer->getBodiesEntered()];
	}

	/**
	 * An event whose one handler is the last closure (or callable array) of the method, the trace not running the method.
	 *
	 * @param class-string $class
	 * @param string|null $firing the method firing the event; null: the driver fires it
	 * @param array<string, array<string, true>> $held what a domain knows the variables of the method to hold
	 * @return array<string, string>
	 */
	public function traceHandlerOf(string $class, string $method, ?string $firing = null, array $held = []): array
	{
		$reflectionProvider = self::createReflectionProvider();
		$root = realpath(__DIR__ . '/Fixtures');
		self::assertNotFalse($root);

		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$summaries = new MethodSummaries($parser);
		$reflection = $reflectionProvider->getClass($class);
		$native = $reflection->getNativeReflection()->getMethod($method);
		$file = $native->getFileName();
		self::assertIsString($file);
		$node = $summaries->methodNode($file, (int) $native->getStartLine(), $method, $class);
		self::assertNotNull($node);
		$callables = (new NodeFinder())->find(
			$node->stmts ?? [],
			static fn (Node $candidate): bool => $candidate instanceof Closure
				|| $candidate instanceof ArrowFunction
				|| ($candidate instanceof MethodCall && $candidate->isFirstClassCallable())
				|| ($candidate instanceof Array_ && CallableCreation::methodArray($candidate) !== null),
		);
		$callable = $callables[count($callables) - 1] ?? null;
		assert($callable instanceof Expr);
		$handler = [$callable, new Frame($reflection, $reflection, $method, $file, $method, $node), $held];

		$composer = new Composer(
			$reflectionProvider,
			$summaries,
			new CallResolver(),
			new VendorBoundary(static fn (string $path): bool => strncmp($path, $root, strlen($root)) === 0),
			new TracedValueHooks([], static fn (): array => [$handler]),
			$reflection,
		);

		$states = [new PathState([], new MarkState([]))];

		return self::marksOf(
			$firing === null
				? $composer->fireEvent('onChange', [], $states)
				: $composer->invokeNamed($firing, $states),
		);
	}

	/**
	 * @return array<string, string>
	 */
	private static function marksOf(Flow $flow): array
	{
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

		return $result;
	}

}
