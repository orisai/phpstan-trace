<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Summary;

use OriPhpstan\Trace\Facts\Selection;
use OriPhpstan\Trace\Facts\VariableEffects;
use OriPhpstan\Trace\Ir\Arm;
use OriPhpstan\Trace\Ir\Assignment;
use OriPhpstan\Trace\Ir\Branch;
use OriPhpstan\Trace\Ir\CallSite;
use OriPhpstan\Trace\Ir\Jump;
use OriPhpstan\Trace\Ir\Leaf;
use OriPhpstan\Trace\Ir\Loop;
use OriPhpstan\Trace\Ir\MagicCall;
use OriPhpstan\Trace\Ir\Node;
use OriPhpstan\Trace\Ir\Operation;
use OriPhpstan\Trace\Ir\PropertyAccess;
use OriPhpstan\Trace\Ir\TryNode;
use OriPhpstan\Trace\Ir\Unrolling;
use PhpParser\Node as AstNode;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignOp\Coalesce as AssignCoalesce;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Expr\YieldFrom;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Block;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Goto_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\InlineHTML;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use function array_merge;
use function array_pop;
use function array_reverse;
use function array_shift;
use function array_slice;
use function array_splice;
use function array_unique;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function strtolower;

/**
 * @internal
 */
final class SummaryBuilder
{

	private const PIPED_CALL = 'orisaiPipedCall';

	// isset() tests its place; empty() and `??` read it where the test holds.
	private const TEST_ONLY = 'test';

	private const TEST_AND_READ = 'read';

	// Arrays of strings and arrays PHP fills, never objects.
	private const REQUEST_SUPERGLOBALS = ['_GET', '_POST', '_COOKIE', '_FILES', '_SERVER', '_ENV', '_REQUEST'];

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	public static function build($node): MethodSummary
	{
		$stmts = $node instanceof ArrowFunction
			? [new Expression($node->expr, $node->expr->getAttributes())]
			: ($node->stmts ?? []);

		$closures = [];
		$program = self::statements($stmts, $closures, $node);

		/** @var list<MethodCall|StaticCall> $calls */
		$calls = (new NodeFinder())->find(
			$stmts,
			static fn (AstNode $candidate): bool => $candidate instanceof MethodCall || $candidate instanceof StaticCall,
		);

		$body = $node instanceof ArrowFunction ? $node->expr : new Block($stmts);

		return new MethodSummary(
			$program,
			$closures,
			$calls,
			self::yields($body),
			BodyNodes::find([$body], static fn (AstNode $candidate): bool => $candidate instanceof Goto_, true) !== [],
		);
	}

	/**
	 * @param array<Stmt> $stmts
	 * @param list<Closure|ArrowFunction> $closures
	 * @param ClassMethod|Function_|Closure|ArrowFunction $owner
	 * @return list<Node>
	 */
	private static function statements(array $stmts, array &$closures, $owner): array
	{
		$program = [];
		foreach ($stmts as $stmt) {
			foreach (self::statement($stmt, $closures, $owner) as $node) {
				$program[] = $node;
			}
		}

		return $program;
	}

	/**
	 * @param list<Closure|ArrowFunction> $closures
	 * @param ClassMethod|Function_|Closure|ArrowFunction $owner
	 * @return list<Node>
	 */
	private static function statement(Stmt $stmt, array &$closures, $owner): array
	{
		if ($stmt instanceof If_) {
			$program = self::evaluated($stmt->cond, $closures);
			$arms = [new Arm($stmt->cond, self::statements($stmt->stmts, $closures, $owner))];
			foreach ($stmt->elseifs as $elseif) {
				$test = self::evaluated($elseif->cond, $closures);
				$arms[] = new Arm($elseif->cond, self::statements($elseif->stmts, $closures, $owner), false, $test);
			}

			$arms[] = new Arm(
				null,
				$stmt->else === null ? [] : self::statements($stmt->else->stmts, $closures, $owner),
			);
			$program[] = new Branch(Branch::KIND_IF, $arms);

			return $program;
		}

		if ($stmt instanceof Switch_) {
			$program = self::evaluated($stmt->cond, $closures);
			$arms = [];
			$default = null;
			$caseCount = count($stmt->cases);
			foreach ($stmt->cases as $index => $case) {
				$body = self::statements($case->stmts, $closures, $owner);
				$fallsThrough = $index < $caseCount - 1 && !self::endsArm($case->stmts);
				if ($case->cond === null) {
					$default = new Arm(null, $body, $fallsThrough);

					continue;
				}

				$arms[] = new Arm(
					new Equal($stmt->cond, $case->cond, $case->getAttributes()),
					$body,
					$fallsThrough,
					self::calls($case->cond, $closures),
				);
			}

			$arms[] = $default ?? new Arm(null, []);
			$program[] = new Branch(Branch::KIND_SWITCH, $arms);

			return $program;
		}

		if ($stmt instanceof For_) {
			$program = [];
			foreach ($stmt->init as $expr) {
				$program = array_merge($program, self::evaluated($expr, $closures));
			}

			$evaluated = [];
			foreach ($stmt->cond as $expr) {
				$evaluated = array_merge($evaluated, self::evaluated($expr, $closures));
			}

			$body = self::statements($stmt->stmts, $closures, $owner);
			$step = [];
			foreach ($stmt->loop as $expr) {
				$step = array_merge($step, self::calls($expr, $closures));
			}

			$conditions = $stmt->cond;
			$program = array_merge($program, $evaluated);
			$program[] = new Loop(
				$body,
				false,
				[],
				null,
				null,
				null,
				array_pop($conditions),
				array_merge($step, $evaluated),
			);

			return $program;
		}

		if ($stmt instanceof Foreach_) {
			$program = self::iterated(self::rootCalls($stmt->expr, $closures), $stmt->expr);
			$program[] = self::magic($stmt->expr, 'getIterator');
			$program[] = self::magic($stmt->expr, 'rewind');
			$program[] = self::magic($stmt->expr, 'valid');
			$program[] = self::maybe([
				self::magic($stmt->expr, 'current'),
				self::magic($stmt->expr, 'key'),
				self::magic($stmt->expr, 'next'),
			], []);
			if (self::yields($stmt->expr)) {
				$program[] = self::mayStop();
			}

			[$program, $split] = self::placed($program);
			$program[] = new Leaf(new Expression($stmt->expr, $stmt->expr->getAttributes()), $split);
			$program[] = new Loop(
				self::statements($stmt->stmts, $closures, $owner),
				false,
				self::variableNames([$stmt->keyVar, $stmt->valueVar]),
				$stmt->valueVar instanceof Variable
					&& is_string($stmt->valueVar->name)
					&& !$stmt->byRef
					&& !$stmt->expr instanceof Array_
					? [$stmt->valueVar->name, $stmt->expr]
					: null,
				$stmt->expr instanceof Array_ ? $stmt->expr : null,
				self::unrolled($stmt, $owner),
			);

			return $program;
		}

		if ($stmt instanceof While_) {
			$program = self::evaluated($stmt->cond, $closures);
			$step = $program;
			$program[] = new Loop(
				self::statements($stmt->stmts, $closures, $owner),
				false,
				[],
				null,
				null,
				null,
				$stmt->cond,
				$step,
			);

			return $program;
		}

		if ($stmt instanceof Do_) {
			$body = self::statements($stmt->stmts, $closures, $owner);

			return [
				new Loop($body, true, [], null, null, null, $stmt->cond, self::evaluated($stmt->cond, $closures)),
			];
		}

		if ($stmt instanceof TryCatch) {
			$catches = [];
			$types = [];
			$variables = [];
			foreach ($stmt->catches as $catch) {
				$variables[] = $catch->var !== null && is_string($catch->var->name) ? $catch->var->name : null;
				$catches[] = self::statements($catch->stmts, $closures, $owner);
				$names = [];
				foreach ($catch->types as $type) {
					$names[] = $type->toString();
				}

				$types[] = $names;
			}

			return [
				new TryNode(
					self::statements($stmt->stmts, $closures, $owner),
					$catches,
					$stmt->finally === null ? null : self::statements($stmt->finally->stmts, $closures, $owner),
					$types,
					$variables,
				),
			];
		}

		if ($stmt instanceof Block) {
			return self::statements($stmt->stmts, $closures, $owner);
		}

		if ($stmt instanceof Declare_) {
			return self::statements($stmt->stmts ?? [], $closures, $owner);
		}

		if ($stmt instanceof Break_ || $stmt instanceof Continue_) {
			$levels = $stmt->num instanceof Int_ ? $stmt->num->value : 1;

			return [new Jump($stmt instanceof Break_ ? Jump::BREAK : Jump::CONTINUE, $levels)];
		}

		if (
			$stmt instanceof Function_
			|| $stmt instanceof ClassLike
			|| $stmt instanceof Nop
			|| $stmt instanceof InlineHTML
		) {
			return [];
		}

		$program = [];
		$rooted = $stmt instanceof Expression || $stmt instanceof Return_;
		foreach (self::expressionsOf($stmt) as $expr) {
			// unset() of an element or a property does not read it: the operands, the fetches of the containers, then
			// offsetUnset() or __unset().
			if ($stmt instanceof Unset_ && ($expr instanceof Expr\ArrayDimFetch || $expr instanceof PropertyFetch)) {
				$program = array_merge($program, self::operandsOf($expr, $closures), self::fetchesOf($expr->var));
				if ($expr instanceof Expr\ArrayDimFetch) {
					$program[] = self::magic($expr->var, 'offsetUnset', [$expr->dim]);
				} elseif ($expr->name instanceof Identifier) {
					$program[] = new PropertyAccess($expr, PropertyAccess::UNSET);
				}

				continue;
			}

			$program = array_merge(
				$program,
				$rooted ? self::rootCalls($expr, $closures) : self::calls($expr, $closures),
			);
			if ($stmt instanceof Echo_) {
				$program[] = self::magic($expr, '__toString');
			}
		}

		if (self::yields($stmt)) {
			$program[] = self::mayStop();
		}

		[$program, $split] = self::placed($program);
		$program[] = new Leaf($stmt, $split);

		if ($stmt instanceof Return_) {
			$program[] = new Jump(Jump::RETURN);
		} elseif ($stmt instanceof Expression && $stmt->expr instanceof Throw_) {
			$program[] = new Jump(Jump::THROW, 1, self::thrownClass($stmt->expr));
		} elseif ($stmt instanceof Expression && $stmt->expr instanceof Exit_) {
			$program[] = new Jump(Jump::EXIT);
		}

		return $program;
	}

	/**
	 * @param array<AstNode|null> $targets
	 * @return list<string>
	 */
	private static function variableNames(array $targets): array
	{
		$names = [];
		foreach ($targets as $target) {
			if ($target instanceof Variable && is_string($target->name)) {
				$names[] = $target->name;
			} elseif ($target instanceof List_ || $target instanceof Array_) {
				$items = [];
				foreach ($target->items as $item) {
					$items[] = $item === null ? null : $item->value;
				}

				$names = array_merge($names, self::variableNames($items));
			}
		}

		return $names;
	}

	// A condition or a loop header: its calls, then the expression itself as a statement a domain reads, as it is
	// evaluated before the code it decides.

	/**
	 * @param list<Closure|ArrowFunction> $closures
	 * @return list<Node>
	 */
	private static function evaluated(Expr $expr, array &$closures): array
	{
		$program = self::rootCalls($expr, $closures);
		if (self::yields($expr)) {
			$program[] = self::mayStop();
		}

		[$program, $split] = self::placed($program);
		$program[] = new Leaf(new Expression($expr, $expr->getAttributes()), $split);

		return $program;
	}

	// The calls of a statement's own expression: an assignment it is completes at the leaf.

	/**
	 * @param list<Closure|ArrowFunction> $closures
	 * @return list<Node>
	 */
	private static function rootCalls(Expr $expr, array &$closures): array
	{
		$program = self::calls($expr, $closures);
		$last = $program[count($program) - 1] ?? null;
		if ($last instanceof Assignment && $last->getAssignment() === $expr) {
			array_pop($program);
		}

		return $program;
	}

	// A statement's clones, includes and nested assignments stay positions of its program where a later position or an
	// arm would otherwise see them done too early or on a path that does not run them; otherwise the leaf, which comes
	// right after them, completes them itself.

	/**
	 * @param list<Node> $program
	 * @return array{list<Node>, bool}
	 */
	private static function placed(array $program): array
	{
		$placed = false;
		foreach ($program as $node) {
			if ($node instanceof Operation || $node instanceof Assignment) {
				$placed = true;

				continue;
			}

			if ($placed || ($node instanceof Branch && self::holdsPlaced($node->getArms()))) {
				return [self::inSplitLeaf($program), true];
			}
		}

		if (!$placed) {
			return [$program, false];
		}

		$kept = [];
		foreach ($program as $node) {
			if (!$node instanceof Operation && !$node instanceof Assignment) {
				$kept[] = $node;
			}
		}

		return [$kept, false];
	}

	// The calls of a split statement, those in its arms included.

	/**
	 * @param list<Node> $program
	 * @return list<Node>
	 */
	private static function inSplitLeaf(array $program): array
	{
		foreach ($program as $index => $node) {
			if ($node instanceof CallSite) {
				$program[$index] = new CallSite($node->getCall(), $node->isIterated(), true);
			} elseif ($node instanceof Branch) {
				$arms = [];
				foreach ($node->getArms() as $arm) {
					$arms[] = new Arm(
						$arm->getCondition(),
						self::inSplitLeaf($arm->getBody()),
						$arm->fallsThrough(),
						self::inSplitLeaf($arm->getTest()),
						$arm->getAssumed(),
					);
				}

				$program[$index] = new Branch($node->getKind(), $arms);
			}
		}

		return $program;
	}

	/**
	 * @param list<Arm> $arms
	 */
	private static function holdsPlaced(array $arms): bool
	{
		foreach ($arms as $arm) {
			foreach ([$arm->getTest(), $arm->getBody()] as $program) {
				foreach ($program as $node) {
					if (
						$node instanceof Operation
						|| $node instanceof Assignment
						|| ($node instanceof Branch && self::holdsPlaced($node->getArms()))
					) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * @param array<Stmt> $stmts
	 */
	private static function endsArm(array $stmts): bool
	{
		$last = $stmts[count($stmts) - 1] ?? null;

		return $last instanceof Break_
			|| $last instanceof Continue_
			|| $last instanceof Return_
			|| ($last instanceof Expression && ($last->expr instanceof Throw_ || $last->expr instanceof Exit_));
	}

	/**
	 * @return array<Expr>
	 */
	private static function expressionsOf(Stmt $stmt): array
	{
		if ($stmt instanceof Expression) {
			if ($stmt->expr instanceof Throw_) {
				return [$stmt->expr->expr];
			}

			if ($stmt->expr instanceof Exit_) {
				return $stmt->expr->expr === null ? [] : [$stmt->expr->expr];
			}

			return [$stmt->expr];
		}

		if ($stmt instanceof Return_) {
			return $stmt->expr === null ? [] : [$stmt->expr];
		}

		if ($stmt instanceof Echo_) {
			return $stmt->exprs;
		}

		if ($stmt instanceof Unset_) {
			return $stmt->vars;
		}

		if ($stmt instanceof Static_) {
			$exprs = [];
			foreach ($stmt->vars as $var) {
				if ($var->default !== null) {
					$exprs[] = $var->default;
				}
			}

			return $exprs;
		}

		return [];
	}

	// The calls of an expression in evaluation order; an operand that may not be evaluated is a branch of its own.

	/**
	 * @param list<Closure|ArrowFunction> $closures
	 * @return list<Node>
	 */
	private static function calls(?AstNode $expr, array &$closures): array
	{
		if ($expr === null) {
			return [];
		}

		if ($expr instanceof Closure || $expr instanceof ArrowFunction) {
			$closures[] = $expr;

			return [];
		}

		if ($expr instanceof Throw_) {
			$program = self::calls($expr->expr, $closures);
			$program[] = new Jump(Jump::THROW, 1, self::thrownClass($expr));

			return $program;
		}

		if ($expr instanceof Exit_) {
			$program = self::calls($expr->expr, $closures);
			$program[] = new Jump(Jump::EXIT);

			return $program;
		}

		if ($expr instanceof Clone_ || $expr instanceof Include_) {
			$program = self::calls($expr->expr, $closures);
			$program[] = new Operation($expr);

			return $program;
		}

		if ($expr instanceof New_ && $expr->class instanceof ClassLike) {
			$program = self::callsOfList($expr->args, $closures);
			$program[] = new CallSite($expr);

			return $program;
		}

		if ($expr instanceof Ternary) {
			$program = self::calls($expr->cond, $closures);
			$program[] = self::maybe(
				$expr->if === null ? [] : self::calls($expr->if, $closures),
				self::calls($expr->else, $closures),
				$expr->cond,
			);

			return $program;
		}

		if ($expr instanceof Coalesce) {
			$program = self::tested($expr->left, self::TEST_AND_READ, $closures);
			$program[] = self::maybe(self::calls($expr->right, $closures), [], self::fellThrough($expr->left), true);

			return $program;
		}

		if (
			$expr instanceof BooleanAnd
			|| $expr instanceof BooleanOr
			|| $expr instanceof LogicalAnd
			|| $expr instanceof LogicalOr
		) {
			$program = self::calls($expr->left, $closures);
			$program[] = self::maybe(
				self::calls($expr->right, $closures),
				[],
				$expr->left,
				$expr instanceof BooleanAnd || $expr instanceof LogicalAnd,
			);

			return $program;
		}

		// `$place ??= v`: the place tested as `??` tests it, then where it fell through the value, the fetches of its
		// containers for writing and the write.
		if ($expr instanceof AssignCoalesce) {
			$program = self::tested($expr->var, self::TEST_AND_READ, $closures);
			$assigned = self::calls($expr->expr, $closures);
			$var = $expr->var;
			if ($var instanceof PropertyFetch && $var->name instanceof Identifier) {
				$assigned = array_merge($assigned, self::fetchesOf($var->var));
				$assigned[] = new PropertyAccess($var, PropertyAccess::WRITE, $expr->expr);
			} elseif ($var instanceof Expr\ArrayDimFetch) {
				$assigned = array_merge($assigned, self::fetchesOf($var->var));
				$assigned[] = self::magic($var->var, 'offsetSet', [$var->dim, $expr->expr]);
			}

			$program[] = self::maybe($assigned, [], self::fellThrough($var), true);
			$program[] = new Assignment($expr);

			return $program;
		}

		if ($expr instanceof Expr\Empty_) {
			return self::tested($expr->expr, self::TEST_AND_READ, $closures);
		}

		if ($expr instanceof Match_) {
			$program = self::calls($expr->cond, $closures);
			$arms = [];
			$default = null;
			foreach ($expr->arms as $arm) {
				$body = self::calls($arm->body, $closures);

				if ($arm->conds === null) {
					$default = new Arm(null, $body);

					continue;
				}

				foreach ($arm->conds as $cond) {
					$arms[] = new Arm(
						new Identical($expr->cond, $cond, $cond->getAttributes()),
						$body,
						false,
						self::calls($cond, $closures),
					);
				}
			}

			$arms[] = $default ?? new Arm(null, [new Jump(Jump::THROW)]);
			$program[] = new Branch(Branch::KIND_MATCH, $arms);

			return $program;
		}

		// PHP evaluates a written container's operands, then the value, then fetches the container for writing.
		if (
			($expr instanceof Assign || $expr instanceof AssignOp)
			&& $expr->var instanceof PropertyFetch
			&& $expr->var->name instanceof Identifier
		) {
			[$program, $fetches] = self::written($expr->var->var, $closures);
			$program = array_merge($program, self::calls($expr->expr, $closures), $fetches);
			if ($expr instanceof AssignOp) {
				$program[] = new PropertyAccess($expr->var, PropertyAccess::READ);
			}

			$program[] = new PropertyAccess(
				$expr->var,
				PropertyAccess::WRITE,
				$expr instanceof Assign ? $expr->expr : null,
			);
			$program[] = new Assignment($expr);

			return $program;
		}

		if ($expr instanceof YieldFrom) {
			return self::iterated(self::calls($expr->expr, $closures), $expr->expr);
		}

		if (
			$expr instanceof FuncCall
			&& $expr->name instanceof Name
			&& in_array(
				strtolower($expr->name->toString()),
				['iterator_to_array', 'iterator_count', 'iterator_apply'],
				true,
			)
			&& !$expr->isPartialFunctionApplication()
			&& isset($expr->getArgs()[0])
		) {
			$iterated = $expr->getArgs()[0]->value;
			$program = self::iterated(self::calls($iterated, $closures), $iterated);
			foreach (array_slice($expr->getArgs(), 1) as $arg) {
				$program = array_merge($program, self::calls($arg->value, $closures));
			}

			$program[] = new CallSite($expr);

			return $program;
		}

		if ($expr instanceof Pipe) {
			$program = array_merge(self::calls($expr->left, $closures), self::calls($expr->right, $closures));
			$program[] = new CallSite(self::piped($expr));

			return $program;
		}

		if (($expr instanceof Assign || $expr instanceof AssignOp) && $expr->var instanceof Expr\ArrayDimFetch) {
			[$program, $fetches] = self::written($expr->var->var, $closures);
			$program = array_merge(
				$program,
				self::calls($expr->var->dim, $closures),
				self::calls($expr->expr, $closures),
				$fetches,
			);
			if ($expr instanceof AssignOp) {
				$program[] = self::magic($expr->var->var, 'offsetGet', [$expr->var->dim]);
				if ($expr instanceof Expr\AssignOp\Concat) {
					$program[] = self::magic($expr->expr, '__toString');
				}
			}

			$program[] = self::magic(
				$expr->var->var,
				'offsetSet',
				[$expr->var->dim, $expr instanceof Assign ? $expr->expr : null],
			);
			$program[] = new Assignment($expr);

			return $program;
		}

		// A list is assigned after its value is evaluated, its targets one by one.
		if ($expr instanceof Assign && ($expr->var instanceof List_ || $expr->var instanceof Array_)) {
			$program = array_merge(self::calls($expr->expr, $closures), self::listed($expr->var, $closures));
			$program[] = new Assignment($expr);

			return $program;
		}

		if ($expr instanceof Expr\Isset_) {
			return self::issetOf($expr->vars, $closures);
		}

		if ($expr instanceof NullsafeMethodCall || (($expr instanceof MethodCall) && self::shortCircuits($expr->var))) {
			$guarded = self::calls($expr->name, $closures);
			$guarded = array_merge($guarded, self::callsOfList($expr->args, $closures));
			if (!$expr->isPartialFunctionApplication()) {
				$guarded[] = new CallSite($expr);
			}

			$program = self::calls($expr->var, $closures);
			$program[] = new Branch(Branch::KIND_EXPRESSION, [
				new Arm(
					$expr instanceof NullsafeMethodCall
						? new NotIdentical($expr->var, new ConstFetch(new Name('null')), $expr->getAttributes())
						: null,
					$guarded,
				),
				new Arm(null, []),
			]);

			return $program;
		}

		// Each part of an interpolated string is converted before the next one is evaluated.
		if ($expr instanceof AstNode\Scalar\InterpolatedString) {
			$program = [];
			foreach ($expr->parts as $part) {
				if ($part instanceof Expr) {
					$program = array_merge($program, self::calls($part, $closures));
					$program[] = self::magic($part, '__toString');
				}
			}

			return $program;
		}

		$program = [];
		foreach ($expr->getSubNodeNames() as $name) {
			// @phpstan-ignore property.dynamicName
			$sub = $expr->$name;
			if ($sub instanceof AstNode) {
				$program = array_merge($program, self::calls($sub, $closures));
			} elseif (is_array($sub)) {
				$program = array_merge($program, self::callsOfList($sub, $closures));
			}
		}

		if (
			(
				($expr instanceof MethodCall || $expr instanceof StaticCall || $expr instanceof FuncCall)
				&& !$expr->isPartialFunctionApplication()
			)
			|| $expr instanceof New_
		) {
			if (
				$expr instanceof FuncCall
				&& $expr->name instanceof Name
				&& $expr->name->toLowerString() === 'clone'
				&& !$expr->isFirstClassCallable()
			) {
				$program[] = new Operation($expr);
			}

			$program[] = new CallSite($expr);
		} elseif (
			($expr instanceof PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch)
			&& $expr->name instanceof Identifier
		) {
			$program[] = new PropertyAccess($expr, PropertyAccess::READ);
		} elseif ($expr instanceof Expr\ArrayDimFetch) {
			$program[] = self::magic($expr->var, 'offsetGet', [$expr->dim]);
		} elseif ($expr instanceof Expr\Cast\String_ || $expr instanceof Expr\Print_) {
			$program[] = self::magic($expr->expr, '__toString');
		} elseif ($expr instanceof Expr\BinaryOp\Concat) {
			$program[] = self::magic($expr->left, '__toString');
			$program[] = self::magic($expr->right, '__toString');
		} elseif ($expr instanceof Expr\AssignOp\Concat) {
			$program[] = self::magic($expr->expr, '__toString');
		}

		if ($expr instanceof Assign || $expr instanceof AssignRef || $expr instanceof AssignOp) {
			$program[] = new Assignment($expr);
		}

		if (
			$expr instanceof FuncCall
			&& $expr->name instanceof Name
			&& in_array(strtolower($expr->name->toString()), ['count', 'sizeof'], true)
			&& !$expr->isPartialFunctionApplication()
			&& isset($expr->getArgs()[0])
		) {
			array_splice($program, count($program) - 1, 0, [self::magic($expr->getArgs()[0]->value, 'count')]);
		}

		return $program;
	}

	// A container written through (`$c->a['k'] = …`): the program evaluating its operands, which runs before the assigned
	// value, and the fetches of the containers on the way, which PHP makes after it, outermost first.

	/**
	 * @param list<Closure|ArrowFunction> $closures
	 * @return array{list<Node>, list<Node>}
	 */
	private static function written(Expr $container, array &$closures): array
	{
		return [self::operandsOf($container, $closures), self::fetchesOf($container)];
	}

	// The base of a place and the operands of its fetches (keys, dynamic property names), left to right.

	/**
	 * @param list<Closure|ArrowFunction> $closures
	 * @return list<Node>
	 */
	private static function operandsOf(Expr $place, array &$closures): array
	{
		if ($place instanceof Expr\ArrayDimFetch) {
			return array_merge(self::operandsOf($place->var, $closures), self::calls($place->dim, $closures));
		}

		if ($place instanceof PropertyFetch || $place instanceof Expr\NullsafePropertyFetch) {
			return array_merge(
				self::operandsOf($place->var, $closures),
				$place->name instanceof Identifier ? [] : self::calls($place->name, $closures),
			);
		}

		return self::calls($place, $closures);
	}

	// The fetches of the containers of a written place, outermost first.

	/**
	 * @return list<Node>
	 */
	private static function fetchesOf(Expr $container): array
	{
		if ($container instanceof Expr\ArrayDimFetch) {
			$fetches = self::fetchesOf($container->var);
			$fetches[] = self::magic($container->var, 'offsetGet', [$container->dim]);

			return $fetches;
		}

		if ($container instanceof PropertyFetch) {
			$fetches = self::fetchesOf($container->var);
			if ($container->name instanceof Identifier) {
				$fetches[] = new PropertyAccess($container, PropertyAccess::READ);
			}

			return $fetches;
		}

		return [];
	}

	// isset() of several places: each tested in turn, a later one only where the earlier ones are set.

	/**
	 * @param array<Expr> $vars
	 * @param list<Closure|ArrowFunction> $closures
	 * @return list<Node>
	 */
	private static function issetOf(array $vars, array &$closures): array
	{
		$var = array_shift($vars);
		if ($var === null) {
			return [];
		}

		$program = self::tested($var, self::TEST_ONLY, $closures);
		if ($vars !== []) {
			$program[] = self::maybe(
				self::issetOf($vars, $closures),
				[],
				new Expr\Isset_([$var], $var->getAttributes()),
			);
		}

		return $program;
	}

	// A place isset(), empty() or `??` tests: its base and the operands of its fetches evaluated first, then from the
	// outermost container on each container's test of the element (offsetExists(), a property's isset test) and, where
	// it holds, the read of the element (offsetGet(), `__get()`), which is the next container; the place itself is read
	// only to be used (TEST_AND_READ).

	/**
	 * @param self::TEST_* $mode
	 * @param list<Closure|ArrowFunction> $closures
	 * @return list<Node>
	 */
	private static function tested(Expr $place, string $mode, array &$closures): array
	{
		$levels = [];
		for (
			$level = $place;
			$level instanceof Expr\ArrayDimFetch
			|| $level instanceof PropertyFetch
			|| $level instanceof Expr\NullsafePropertyFetch;
			$level = $level->var
		) {
			$levels[] = $level;
		}

		if ($levels === []) {
			return self::calls($place, $closures);
		}

		return array_merge(self::operandsOf($place, $closures), self::presence(array_reverse($levels), 0, $mode));
	}

	/**
	 * @param non-empty-list<Expr\ArrayDimFetch|PropertyFetch|Expr\NullsafePropertyFetch> $levels
	 * @param self::TEST_* $mode
	 * @return list<Node>
	 */
	private static function presence(array $levels, int $index, string $mode): array
	{
		$level = $levels[$index];
		$last = $index === count($levels) - 1;
		$object = self::mayBeObject($level->var);
		$program = [];
		$read = [];
		if ($object && $level instanceof Expr\ArrayDimFetch) {
			$program[] = self::magic($level->var, 'offsetExists', [$level->dim]);
			$read[] = self::magic($level->var, 'offsetGet', [$level->dim]);
		} elseif ($object && $level->name instanceof Identifier) {
			$program[] = new PropertyAccess($level, PropertyAccess::ISSET);
			$read[] = new PropertyAccess($level, PropertyAccess::READ_SET);
		}

		if ($last && $mode === self::TEST_ONLY) {
			return $program;
		}

		if (!$last) {
			$read = array_merge($read, self::presence($levels, $index + 1, $mode));
		}

		if ($read !== []) {
			$program[] = self::maybe($read, [], new Expr\Isset_([$level], $level->getAttributes()));
		}

		return $program;
	}

	// Whether a container may be an object, whose element or property access PHP runs a method for: not an array
	// literal, a scalar, a request superglobal or an element of one.
	private static function mayBeObject(Expr $container): bool
	{
		if ($container instanceof Array_ || $container instanceof AstNode\Scalar) {
			return false;
		}

		while ($container instanceof Expr\ArrayDimFetch) {
			$container = $container->var;
		}

		return !$container instanceof Variable
			|| !is_string($container->name)
			|| !in_array($container->name, self::REQUEST_SUPERGLOBALS, true);
	}

	// The outcome the right operand of `??` and the write of `??=` run on: the place not set, or, where its container
	// may be an object, set by its test but read as null (offsetExists() true, offsetGet() null).
	private static function fellThrough(Expr $place): Expr
	{
		$attributes = $place->getAttributes();
		$unset = new Expr\BooleanNot(new Expr\Isset_([$place], $attributes), $attributes);
		if (
			!($place instanceof Expr\ArrayDimFetch
				|| $place instanceof PropertyFetch
				|| $place instanceof Expr\NullsafePropertyFetch)
			|| !self::mayBeObject($place->var)
		) {
			return $unset;
		}

		return new BooleanOr(
			$unset,
			new Identical($place, new ConstFetch(new Name('null'), $attributes), $attributes),
			$attributes,
		);
	}

	// The targets of a list assignment in their order: each one's key, operands, fetches and write.

	/**
	 * @param List_|Array_ $list
	 * @param list<Closure|ArrowFunction> $closures
	 * @return list<Node>
	 */
	private static function listed(Expr $list, array &$closures): array
	{
		$program = [];
		foreach ($list->items as $item) {
			if ($item === null) {
				continue;
			}

			$program = array_merge($program, self::calls($item->key, $closures));
			$target = $item->value;
			if ($target instanceof List_ || $target instanceof Array_) {
				$program = array_merge($program, self::listed($target, $closures));
			} elseif ($target instanceof Expr\ArrayDimFetch) {
				[$operands, $fetches] = self::written($target->var, $closures);
				$program = array_merge($program, $operands, self::calls($target->dim, $closures), $fetches);
				$program[] = self::magic($target->var, 'offsetSet', [$target->dim, null]);
			} elseif ($target instanceof PropertyFetch && $target->name instanceof Identifier) {
				[$operands, $fetches] = self::written($target->var, $closures);
				$program = array_merge($program, $operands, $fetches);
				$program[] = new PropertyAccess($target, PropertyAccess::WRITE);
			} else {
				$program = array_merge($program, self::calls($target, $closures));
			}
		}

		return $program;
	}

	// A method PHP calls on the value by itself, run when its class declares it.

	/**
	 * @param array<Expr|null> $arguments
	 */
	private static function magic(Expr $receiver, string $method, array $arguments = []): MagicCall
	{
		$args = [];
		foreach ($arguments as $argument) {
			$args[] = new Arg($argument ?? new ConstFetch(new Name('null')), false, false, $receiver->getAttributes());
		}

		return new MagicCall(new MethodCall($receiver, new Identifier($method), $args, $receiver->getAttributes()));
	}

	// `$value |> $callable` calls the callable with the value: a first-class callable as the call it names, anything
	// else as an invocation of the value.

	/**
	 * @return MethodCall|StaticCall|FuncCall
	 */
	public static function piped(Pipe $pipe): Expr
	{
		$piped = $pipe->getAttribute(self::PIPED_CALL);
		if ($piped instanceof MethodCall || $piped instanceof StaticCall || $piped instanceof FuncCall) {
			return $piped;
		}

		$args = [new Arg($pipe->left, false, false, $pipe->left->getAttributes())];
		$right = $pipe->right;
		$attributes = $pipe->getAttributes();
		if ($right instanceof MethodCall && $right->isPartialFunctionApplication()) {
			$piped = new MethodCall($right->var, $right->name, $args, $attributes);
		} elseif ($right instanceof StaticCall && $right->isPartialFunctionApplication()) {
			$piped = new StaticCall($right->class, $right->name, $args, $attributes);
		} elseif ($right instanceof FuncCall && $right->isPartialFunctionApplication()) {
			$piped = new FuncCall($right->name, $args, $attributes);
		} else {
			$piped = new FuncCall($right, $args, $attributes);
		}

		$pipe->setAttribute(self::PIPED_CALL, $piped);

		return $piped;
	}

	// The class a `throw new Class(…)` throws.
	private static function thrownClass(Throw_ $throw): ?string
	{
		return $throw->expr instanceof New_ && $throw->expr->class instanceof Name
			&& !in_array(strtolower($throw->expr->class->toString()), ['self', 'static', 'parent'], true)
			? $throw->expr->class->toString()
			: null;
	}

	// A generator suspended at a yield may never be resumed: the statement holding the yield may be where it stops.
	private static function mayStop(): Branch
	{
		return self::maybe([new Jump(Jump::RETURN)], []);
	}

	private static function yields(AstNode $node): bool
	{
		return BodyNodes::find(
			[$node],
			static fn (AstNode $candidate): bool => $candidate instanceof Yield_ || $candidate instanceof YieldFrom,
			true,
		) !== [];
	}

	// The call a program evaluating an iterated expression ends with is iterated there.

	/**
	 * @param list<Node> $program
	 * @return list<Node>
	 */
	private static function iterated(array $program, Expr $expr): array
	{
		foreach ($program as $index => $node) {
			if ($node instanceof CallSite && $node->getCall() === $expr) {
				$program[$index] = new CallSite($node->getCall(), true);
			}
		}

		return $program;
	}

	// A chain a nullsafe operator may cut short before it reaches the call.
	private static function shortCircuits(Expr $expr): bool
	{
		while (
			$expr instanceof MethodCall
			|| $expr instanceof PropertyFetch
			|| $expr instanceof Expr\ArrayDimFetch
		) {
			$expr = $expr->var;
		}

		return $expr instanceof NullsafeMethodCall || $expr instanceof Expr\NullsafePropertyFetch;
	}

	/**
	 * @param array<mixed> $items
	 * @param list<Closure|ArrowFunction> $closures
	 * @return list<Node>
	 */
	private static function callsOfList(array $items, array &$closures): array
	{
		$program = [];
		foreach ($items as $item) {
			if ($item instanceof AstNode) {
				$program = array_merge($program, self::calls($item, $closures));
			}
		}

		return $program;
	}

	// Two arms either of which may run; with a condition, the first on the outcome given and the second on the other.

	/**
	 * @param list<Node> $taken
	 * @param list<Node> $skipped
	 */
	private static function maybe(array $taken, array $skipped, ?Expr $condition = null, bool $takenOn = true): Branch
	{
		return new Branch(Branch::KIND_EXPRESSION, [
			new Arm(null, $taken, false, [], $condition === null ? [] : [[$condition, $takenOn]]),
			new Arm(null, $skipped, false, [], $condition === null ? [] : [[$condition, !$takenOn]]),
		]);
	}


	// A foreach running its body once per item, one after another (Ir\Unrolling): only where the body leaves early
	// nowhere (no break, continue, return, throw, goto or yield of its own) and writes no variable the loop assigns, the
	// value variable is plain or destructured under literal keys, and the iterated array is a literal of a few items
	// with literal keys or any other expression, whose items the hooks may know; null otherwise.

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $owner
	 */
	private static function unrolled(Foreach_ $stmt, $owner): ?Unrolling
	{
		$key = $stmt->keyVar;
		if ($stmt->byRef || ($key !== null && (!$key instanceof Variable || !is_string($key->name)))) {
			return null;
		}

		$values = self::destructured($stmt->valueVar, []);
		if ($values === null) {
			return null;
		}

		$items = null;
		if ($stmt->expr instanceof Array_) {
			$items = Unrolling::literalItems($stmt->expr);
			if ($items !== null && count($items) > Unrolling::MAX_ITEMS) {
				return null;
			}
		}

		$keyName = $key === null ? null : $key->name;
		$names = [];
		foreach ($values as [$name]) {
			$names[] = $name;
		}

		if ($keyName !== null) {
			$names[] = $keyName;
		}

		if (count(array_unique($names)) !== count($names)) {
			return null;
		}

		$leaves = BodyNodes::find(
			$stmt->stmts,
			static fn (AstNode $inner): bool => $inner instanceof Break_
				|| $inner instanceof Continue_
				|| $inner instanceof Return_
				|| $inner instanceof Throw_
				|| $inner instanceof Goto_
				|| $inner instanceof Yield_
				|| $inner instanceof YieldFrom,
			true,
		);

		// Whether the body writes a loop variable is asked of a loop over any other expression only once the hooks know
		// its items (Composer::unrolled()).
		return $leaves === [] && ($items === null || !Selection::writesAnyAsForeachUnrolling(
			VariableEffects::of($owner),
			$stmt->stmts,
			$names,
		))
			? new Unrolling($values, $keyName, $items, $stmt->expr, $stmt->stmts)
			: null;
	}

	// The variables a foreach value target assigns, each with the keys a destructuring takes it at; null where a key is
	// computed or negative, an item is by reference or a target is no plain variable.

	/**
	 * @param list<int|string> $path
	 * @return list<array{string, list<int|string>}>|null
	 */
	private static function destructured(Expr $target, array $path): ?array
	{
		if ($target instanceof Variable) {
			return is_string($target->name) ? [[$target->name, $path]] : null;
		}

		if (!$target instanceof List_ && !$target instanceof Array_) {
			return null;
		}

		$values = [];
		$position = 0;
		foreach ($target->items as $item) {
			if ($item === null) {
				$position++;

				continue;
			}

			if ($item->byRef || $item->unpack) {
				return null;
			}

			if ($item->key === null) {
				$step = $position;
				$position++;
			} elseif ($item->key instanceof Int_ && $item->key->value >= 0) {
				$step = $item->key->value;
			} elseif ($item->key instanceof String_) {
				$step = (string) (int) $item->key->value === $item->key->value
					? (int) $item->key->value
					: $item->key->value;
				if (is_int($step) && $step < 0) {
					return null;
				}
			} else {
				return null;
			}

			$inner = self::destructured($item->value, [...$path, $step]);
			if ($inner === null) {
				return null;
			}

			$values = array_merge($values, $inner);
		}

		return $values;
	}

}
