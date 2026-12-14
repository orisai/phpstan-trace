<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use DomainException;
use LogicException;
use OriPhpstan\Trace\Facts\Assumptions;
use OriPhpstan\Trace\Facts\CallEffect;
use OriPhpstan\Trace\Facts\ControlFlow;
use OriPhpstan\Trace\Facts\ScopeFeed;
use OriPhpstan\Trace\Facts\ThrownClass;
use OriPhpstan\Trace\Facts\Tier;
use OriPhpstan\Trace\Facts\VariableEffects;
use PhpParser\Node;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Node\InFunctionNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use function implode;
use function sprintf;

/**
 * Feeds each function's scope tier and reports, at its end, how the flow ends and which echoes run with its clone
 * stated as throwing NotImplementedException: at the scope tier (PHPStan's classes decide the catches) and at the
 * syntax tier (names).
 *
 * @implements Rule<Node>
 */
final class TerminatingProbeRule implements Rule
{

	/** Declared by the fixtures, which the analysis of the tests excludes. */
	private const THROWN = 'Tests\\OriPhpstan\\Trace\\Unit\\Facts\\Fixtures\\ScopeFeed\\NotImplementedException';

	private const FIXTURE = 'Tests\\OriPhpstan\\Trace\\Unit\\Facts\\Fixtures\\ScopeFeed\\Thrown\\';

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

		$function = $node->getFunction();
		$facts = VariableEffects::of($function);
		$this->feed->feed($node, $scope, $facts);
		$clone = (new NodeFinder())->findFirstInstanceOf([$function], Clone_::class);
		if ($clone === null) {
			return [];
		}

		$assumptions = Assumptions::none()
			->withCall($clone, CallEffect::unknown()->throwing(self::thrown($function->name->toString())));

		return [
			RuleErrorBuilder::message(sprintf(
				'scope %s; syntax %s',
				self::describe($function, $facts->scope()->flow(null, $assumptions)),
				self::describe($function, $facts->flow($assumptions)),
			))->identifier('tests.terminating')->build(),
		];
	}

	/**
	 * @return non-empty-list<string|ThrownClass>
	 */
	private static function thrown(string $function): array
	{
		switch ($function) {
			case 'narrowerCatch':
				return [LogicException::class];
			case 'narrowerCatchOrSubclass':
				return [ThrownClass::orSubclass(LogicException::class)];
			case 'widerCatch':
				return [DomainException::class];
			case 'widerCatchOrSubclass':
				return [ThrownClass::orSubclass(DomainException::class)];
			case 'interfacePastAFinalClass':
			case 'interfaceUnderAClass':
				return [ThrownClass::orSubclass(self::FIXTURE . 'Marker')];
			case 'unionAllCaught':
			case 'unionPartlyCaught':
				return [self::FIXTURE . 'Sealed', ThrownClass::orSubclass(self::FIXTURE . 'Base')];
			default:
				return [self::THROWN];
		}
	}

	private static function describe(Node $function, ControlFlow $flow): string
	{
		$stops = [];
		foreach ($flow->stoppingPoints() as $stop) {
			$stops[] = $stop->getKind() . '@' . $stop->getNode()->getStartLine() . ':caught '
				. self::tier($stop->getCaught()) . ':runs ' . self::tier($stop->getRuns());
		}

		$echoes = [];
		foreach ((new NodeFinder())->findInstanceOf([$function], Echo_::class) as $echo) {
			$echoes[] = $echo->getStartLine() . ' ' . self::tier($flow->runs($echo));
		}

		return implode(' ', $stops) . ', echoes ' . implode(', ', $echoes);
	}

	private static function tier(int $tier): string
	{
		return $tier === Tier::CERTAIN ? 'certain' : ($tier === Tier::POSSIBLE ? 'possible' : 'never');
	}

}
