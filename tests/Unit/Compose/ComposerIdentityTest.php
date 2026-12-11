<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Compose;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\TraceRecorder;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Ir\Node;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\ComposerBase;
use Tests\OriPhpstan\Trace\Unit\MarkState;
use Tests\OriPhpstan\Trace\Unit\TracedValueHooks;
use function assert;
use function dirname;
use function gc_collect_cycles;
use function realpath;
use function spl_object_id;
use function strlen;
use function strncmp;

final class ComposerIdentityTest extends PHPStanTestCase
{

	public function testTheCallMadeForTheDriverKeepsItsIdentityForTheTrace(): void
	{
		$composer = self::composer();
		$class = $composer->getEntryClass();
		$recorder = new class implements TraceRecorder {

			/** @var list<int> */
			public array $calls = [];

			public function entered(Frame $frame, ?string $model): void
			{
				$call = $frame->getCall();
				if ($call !== null) {
					$this->calls[] = spl_object_id($call);
				}
			}

			public function recursionCut(string $callee, ?CallLike $call): void
			{
				// Only the entered calls are recorded.
			}

			public function block(Node $node, ?int $arm, bool $entering, Frame $frame, PathState $state): PathState
			{
				return $state;
			}

		};
		$composer->record($recorder);

		$composer->invokeWith(
			$class->getNativeReflection()->getMethod('exits'),
			[],
			[new PathState([], new MarkState([]))],
		);
		gc_collect_cycles();
		self::assertCount(1, $recorder->calls);
		$id = $recorder->calls[0];

		$taken = 0;
		$probes = [];
		for ($i = 0; $i < 100; $i++) {
			$probe = new MethodCall(new Variable('this'), new Identifier('probe'));
			$probes[] = $probe;
			if (spl_object_id($probe) === $id) {
				$taken++;
			}
		}

		self::assertCount(100, $probes);
		self::assertSame(0, $taken);
	}

	// Within one trace a body asked whether it assigns a local once stays alive, so none created later takes its identity
	// and its answer.
	public function testABodyAskedAboutAnAssignedLocalKeepsItsIdentityForTheTrace(): void
	{
		$composer = self::composer();
		$class = $composer->getEntryClass();
		$body = new ClassMethod(new Identifier('body'), [
			'stmts' => [new Expression(new Assign(new Variable('x'), new Closure()))],
		]);
		$id = spl_object_id($body);
		$frame = new Frame($class, $class, 'body', '', 'body', $body);
		self::assertTrue((fn (): bool => $this->isAssignedOnce($frame, 'x'))->call($composer));
		unset($body, $frame);
		gc_collect_cycles();

		$name = new Identifier('probe');
		$taken = 0;
		$probes = [];
		for ($i = 0; $i < 1_000; $i++) {
			$probe = new ClassMethod($name);
			$probes[] = $probe;
			if (spl_object_id($probe) === $id) {
				$taken++;
			}
		}

		self::assertCount(1_000, $probes);
		self::assertSame(0, $taken);
	}

	private static function composer(): Composer
	{
		$reflectionProvider = self::createReflectionProvider();
		$root = realpath(dirname(__DIR__) . '/Fixtures');
		self::assertNotFalse($root);
		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);

		return new Composer(
			$reflectionProvider,
			new MethodSummaries($parser),
			new CallResolver(),
			new VendorBoundary(static fn (string $file): bool => strncmp($file, $root, strlen($root)) === 0),
			new TracedValueHooks(),
			$reflectionProvider->getClass(ComposerBase::class),
		);
	}

}
