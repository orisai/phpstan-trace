<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;

/**
 * A call site of a body, as the syntax gives it: the callee, its name where written, the functions an unqualified
 * name may resolve to (the namespaced one first, then the global one PHP falls back to), the class of a static call or
 * `new`, and the arguments with their call-time syntax (`&`, `...`, a name). A first-class callable (`f(...)`) creates
 * a closure and calls nothing. Its position is the call node's (`ControlFlow::before()`/`after()`); the list of a body
 * is in the order the calls run, after their receivers and arguments.
 */
final class Call
{

	public const FUNCTION = 'function';

	public const METHOD = 'method';

	public const NULLSAFE_METHOD = 'nullsafeMethod';

	public const STATIC = 'static';

	public const NEW = 'new';

	private string $kind;

	/** @var FuncCall|MethodCall|NullsafeMethodCall|StaticCall|New_ */
	private CallLike $node;

	private ?string $name;

	/** @var list<string> */
	private array $candidates;

	private ?string $className;

	/** @var list<Arg> */
	private array $arguments;

	/**
	 * @param FuncCall|MethodCall|NullsafeMethodCall|StaticCall|New_ $node
	 * @param list<string> $candidates
	 * @param list<Arg> $arguments
	 */
	public function __construct(
		string $kind,
		CallLike $node,
		?string $name,
		array $candidates,
		?string $className,
		array $arguments
	)
	{
		$this->kind = $kind;
		$this->node = $node;
		$this->name = $name;
		$this->candidates = $candidates;
		$this->className = $className;
		$this->arguments = $arguments;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	/**
	 * @return FuncCall|MethodCall|NullsafeMethodCall|StaticCall|New_
	 */
	public function getNode(): CallLike
	{
		return $this->node;
	}

	/**
	 * The function's name (a `Name`) or the expression computing it, the method call's receiver, the class (a `Name`,
	 * an expression or an anonymous class) of a static call or `new`.
	 */
	public function getCallee(): Node
	{
		$node = $this->node;
		if ($node instanceof FuncCall) {
			return $node->name;
		}

		if ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
			return $node->var;
		}

		return $node->class;
	}

	/**
	 * The function's or method's name as the parser gives it (a qualified function name resolved by PHP-Parser's
	 * NameResolver), null when computed and for `new`.
	 */
	public function getName(): ?string
	{
		return $this->name;
	}

	/**
	 * The functions a function call's name may call, in the order PHP tries them; empty when the name is computed.
	 *
	 * @return list<string>
	 */
	public function getFunctionCandidates(): array
	{
		return $this->candidates;
	}

	/**
	 * The class of a static call or `new` as resolved (`self`, `static` and `parent` as written), null when computed
	 * or anonymous.
	 */
	public function getClassName(): ?string
	{
		return $this->className;
	}

	/**
	 * @return list<Arg>
	 */
	public function getArguments(): array
	{
		return $this->arguments;
	}

	public function isFirstClassCallable(): bool
	{
		return $this->node->isFirstClassCallable();
	}

}
