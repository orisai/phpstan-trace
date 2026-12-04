<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\HeldObjects;
use OriPhpstan\Trace\Facts\Place;
use OriPhpstan\Trace\Facts\ReachingWrites;
use OriPhpstan\Trace\Facts\ScopeFeed;
use OriPhpstan\Trace\Facts\StoppingPoint;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\PrettyPrinter\Standard;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\InFunctionNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function implode;
use function is_string;
use function rtrim;
use function sort;
use function sprintf;

/**
 * Feeds each function's scope tier from PHPStan's walk and reports, at the function's end, what the scope tier answers
 * against the syntax tier: each call fed, the reaching writes of each echoed variable, the stopping points.
 *
 * @implements Rule<Node>
 */
final class ScopeFeedProbeRule implements Rule
{

	private ScopeFeed $feed;

	private ?VariableEffects $facts = null;

	public function __construct(ScopeFeed $feed)
	{
		$this->feed = $feed;
	}

	public function getNodeType(): string
	{
		return Node::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if ($node instanceof InFunctionNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			$this->facts = VariableEffects::of($node->getOriginalNode());

			return [];
		}

		if (!$node instanceof FunctionReturnStatementsNode) { // @phpstan-ignore phpstanApi.instanceofAssumption
			if ($this->facts !== null) {
				$this->feed->feed($node, $scope, $this->facts);
			}

			return [];
		}

		$facts = VariableEffects::of($node->getFunction());
		$scoped = $facts->scope();
		$this->feed->feed($node, $scope, $facts);
		$errors = [];
		foreach ($facts->calls() as $call) {
			$fed = $scoped->callAt($call->getNode());
			if ($fed === null) {
				continue;
			}

			$arguments = [];
			foreach ($fed->getArguments() as $position => $argument) {
				$arguments[] = sprintf(
					'%d %s read %s write %s%s%s',
					$position,
					$argument->getPassing() ?? '?',
					self::tier($argument->getRead()),
					self::tier($argument->getWrite()),
					$argument->hasOutType() ? ' out ' . $argument->getOutTypeSource() : '',
					$argument->isWrittenBack() ? ' back' : '',
				);
			}

			$errors[] = RuleErrorBuilder::message(sprintf(
				'call %s: %s, %s (%s)',
				$call->getName() ?? $call->getClassName() ?? '?',
				$fed->isResolved() ? 'resolved' : 'unresolved',
				$fed->neverReturns() ? 'never returns' : 'returns',
				implode('; ', $arguments),
			))->identifier('probe.call')->line($call->getNode()->getStartLine())->build();
		}

		foreach ($node->getFunction()->stmts as $stmt) {
			if (!$stmt instanceof Echo_) {
				continue;
			}

			foreach ($stmt->exprs as $expr) {
				if (!$expr instanceof Variable || !is_string($expr->name)) {
					continue;
				}

				$scopeTier = self::reaching($scoped->flow()->reachingWrites($expr, $expr->name));
				$phpDoc = self::reaching($scoped->flow(true)->reachingWrites($expr, $expr->name));
				$errors[] = RuleErrorBuilder::message(sprintf(
					'$%s syntax %s, scope %s%s',
					$expr->name,
					self::reaching($facts->flow()->reachingWrites($expr, $expr->name)),
					$scopeTier,
					$phpDoc !== $scopeTier ? ', phpDoc ' . $phpDoc : '',
				))->identifier('probe.reaching')->line($expr->getStartLine())->build();
			}
		}

		foreach ($node->getFunction()->stmts as $stmt) {
			if (
				!$stmt instanceof Expression
				|| !$stmt->expr instanceof FuncCall
				|| !$stmt->expr->name instanceof Name
				|| $stmt->expr->name->toString() !== 'dumpModifications'
			) {
				continue;
			}

			foreach ($stmt->expr->getArgs() as $arg) {
				if (!$arg->value instanceof Variable || !is_string($arg->value->name)) {
					continue;
				}

				$events = [];
				foreach ($scoped->objects()->identitiesAt($arg->value->name, $stmt->expr)->objects() as $object) {
					foreach ($scoped->objects()->eventsOf($object) as $event) {
						if ($event->getNode()->getStartLine() < $stmt->getStartLine()) {
							$events[] = rtrim(sprintf(
								'%s@%d:%s %s',
								$event->getKind(),
								$event->getNode()->getStartLine(),
								self::tier($event->getModification()),
								$event->getReason()->getDetail(),
							));
						}
					}
				}

				$errors[] = RuleErrorBuilder::message(sprintf(
					'events $%s: %s',
					$arg->value->name,
					implode(', ', $events),
				))->identifier('probe.objects')->line($stmt->getStartLine())->build();
			}
		}

		foreach ($node->getFunction()->stmts as $stmt) {
			if (
				!$stmt instanceof Expression
				|| !$stmt->expr instanceof FuncCall
				|| !$stmt->expr->name instanceof Name
				|| $stmt->expr->name->toString() !== 'dumpObjects'
			) {
				continue;
			}

			foreach ($stmt->expr->getArgs() as $arg) {
				$place = $arg->value instanceof Variable && is_string($arg->value->name)
					? $arg->value->name
					: Place::of($arg->value);
				$errors[] = RuleErrorBuilder::message(sprintf(
					'objects %s syntax %s, scope %s',
					(new Standard())->prettyPrintExpr($arg->value),
					self::held($facts->objects()->identitiesAt($place, $stmt->expr)),
					self::held($scoped->objects()->identitiesAt($place, $stmt->expr)),
				))->identifier('probe.objects')->line($stmt->getStartLine())->build();
			}

			foreach ($scoped->objects()->discardedCopies() as $discarded) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'discarded %s',
					$discarded->getReason()->getDetail(),
				))->identifier('probe.objects')->line($discarded->getNode()->getStartLine())->build();
			}
		}

		$errors[] = RuleErrorBuilder::message(sprintf(
			'stops syntax %s, scope %s; scoped %s%s',
			self::stops($facts->flow()),
			self::stops($scoped->flow()),
			$scoped->isScoped() ? 'yes' : 'no',
			$scoped->isComplete() ? '' : '; incomplete',
		))->identifier('probe.stops')->line($node->getFunction()->getStartLine())->build();
		$this->facts = null;

		return $errors;
	}

	private static function held(HeldObjects $held): string
	{
		$names = [];
		foreach ($held->objects() as $object) {
			$names[] = $object->getKind() . ($object->getName() !== null ? ':' . $object->getName() : '')
				. ($held->tierOf($object) === Tier::CERTAIN ? '' : '?');
		}

		sort($names);

		return implode(' ', $names) . ($held->mayHoldOther() ? ' other' : '');
	}

	private static function reaching(ReachingWrites $reaching): string
	{
		$parts = [];
		$tier = Tier::CERTAIN;
		foreach ($reaching->getWrites() as $write) {
			$tier = $write->getTier();
			$effect = $write->getEffect();
			$parts[] = $effect === null ? 'undefined' : $effect->getKind() . '@' . $effect->getPoint()->getLine();
		}

		return implode(' ', $parts) . ' ' . self::tier($tier);
	}

	private static function stops(ControlFlow $flow): string
	{
		$parts = [];
		foreach ($flow->stoppingPoints() as $stop) {
			$parts[] = $stop->getKind() . '@' . $stop->getNode()->getStartLine() . ':' . self::tier($stop->getRuns())
				. ($stop->getKind() === StoppingPoint::NEVER_CALL ? '' : '');
		}

		return implode(' ', $parts);
	}

	private static function tier(int $tier): string
	{
		return $tier === Tier::CERTAIN ? 'certain' : ($tier === Tier::POSSIBLE ? 'possible' : 'never');
	}

}
