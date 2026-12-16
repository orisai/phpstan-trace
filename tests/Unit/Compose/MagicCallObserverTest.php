<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Compose;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\Frame;
use OriPhpstan\Trace\Compose\PathObserver;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\ValueId;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Parser\Parser;
use PHPStan\Testing\PHPStanTestCase;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Observed\MagicReceivers;
use Tests\OriPhpstan\Trace\Unit\MarkState;
use Tests\OriPhpstan\Trace\Unit\TracedValueHooks;
use function array_keys;
use function assert;
use function implode;
use function realpath;
use function sort;
use function strlen;
use function strncmp;

/** An observer sees a magic call reached on every path, also where the receiver's class is not known. */
final class MagicCallObserverTest extends PHPStanTestCase
{

	public function testAMagicCallOnAReceiverOfAnUnknownClassIsReached(): void
	{
		$reflectionProvider = self::createReflectionProvider();
		$root = realpath(__DIR__ . '/../Fixtures');
		self::assertNotFalse($root);

		$parser = self::getContainer()->getService('currentPhpVersionRichParser');
		assert($parser instanceof Parser);
		$composer = new Composer(
			$reflectionProvider,
			new MethodSummaries($parser),
			new CallResolver(),
			new VendorBoundary(static fn (string $file): bool => strncmp($file, $root, strlen($root)) === 0),
			new TracedValueHooks(),
			$reflectionProvider->getClass(MagicReceivers::class),
		);
		$observer = new class implements PathObserver {

			/** @var list<string> */
			public array $reached = [];

			public function reached($node, Frame $frame, PathState $state): void
			{
				if (
					!$node instanceof MethodCall
					|| !$node->name instanceof Identifier
					|| $node->name->toString() !== 'offsetGet'
				) {
					return;
				}

				$held = [];
				foreach (array_keys($state->local($frame->activation(), 'held')) as $id) {
					$held[] = ValueId::isAllocation($id) ? 'new' : $id;
				}

				sort($held);
				$this->reached[] = implode(',', $held);
			}

			public function left(Frame $frame, PathState $state, bool $returning): void
			{
				// Only the calls reached are read.
			}

		};
		$composer->observe($observer);
		$composer->invokeNamed('carried', [new PathState([], new MarkState([]))]);

		$reached = $observer->reached;
		sort($reached);
		self::assertSame([ValueId::UNKNOWN . ',new', 'new'], $reached);
	}

}
