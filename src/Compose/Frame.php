<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use OriPhpstan\Trace\Summary\MethodSummaries;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Reflection\ClassReflection;
use function count;
use function implode;
use function md5;
use function spl_object_id;
use function substr;

/**
 * The body being composed: for which class, in which class's source, under which name for messages - and, for a body
 * entered through a call, the caller's frame and the call.
 */
final class Frame
{

	private ClassReflection $entryClass;

	private ClassReflection $lexicalClass;

	private string $methodName;

	private string $file;

	private string $key;

	/** @var ClassMethod|Function_|Closure|ArrowFunction */
	private $node;

	private ?self $caller;

	private ?CallLike $call;

	private string $callSite;

	private ?string $label;

	private bool $foreign;

	private string $standing;

	private ?string $activation = null;

	private ?string $context = null;

	private ?string $declarationKey = null;

	private ?self $creation = null;

	private bool $inPlace = false;

	private ?CallLike $handedTo = null;

	/** @var array<string, Expr> */
	private array $boundLocals = [];

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	public function __construct(
		ClassReflection $entryClass,
		ClassReflection $lexicalClass,
		string $methodName,
		string $file,
		string $key,
		$node,
		?self $caller = null,
		?CallLike $call = null,
		?string $label = null,
		bool $foreign = false,
		?self $enclosing = null,
		?string $standing = null
	)
	{
		$this->standing = $standing ?? ($enclosing !== null && $enclosing->getFile() === $file ? $enclosing->standing : $file);
		$this->label = $label;
		$this->foreign = $foreign;
		$this->node = $node;
		$this->caller = $caller;
		$this->call = $caller === null ? null : $call;
		$this->callSite = $caller === null || $call === null
			? ($enclosing === null ? '' : $enclosing->getCallSite() . '>' . $enclosing->getKey())
			: $caller->getCallSite() . '>' . $caller->getKey() . ':' . spl_object_id($call);
		$this->entryClass = $entryClass;
		$this->lexicalClass = $lexicalClass;
		$this->methodName = $methodName;
		$this->file = $file;
		$this->key = $key;
	}

	public function getEntryClass(): ClassReflection
	{
		return $this->entryClass;
	}

	public function getLexicalClass(): ClassReflection
	{
		return $this->lexicalClass;
	}

	public function getMethodName(): string
	{
		return $this->methodName;
	}

	public function getFile(): string
	{
		return $this->file;
	}

	/**
	 * The file whose code the body stands for, which decides whether it is first-party code: a model's frame stands for
	 * the modelled body, a closure for its enclosing body.
	 */
	public function getStandingFile(): string
	{
		return $this->standing;
	}

	/**
	 * The key of a method's or a function's frame: two bodies of one line are two.
	 *
	 * @param ClassMethod|Function_ $node
	 */
	public static function bodyKey(string $file, FunctionLike $node): string
	{
		return $file . ':' . $node->getStartLine() . ':' . $node->getStartFilePos();
	}

	/** The body's identity (`bodyKey()`, or a closure's), for locals and recursion. */
	public function getKey(): string
	{
		return $this->key;
	}

	/**
	 * @return ClassMethod|Function_|Closure|ArrowFunction
	 */
	public function getNode()
	{
		return $this->node;
	}

	/**
	 * @return self|null null for a body entered from outside or a closure
	 */
	public function getCaller(): ?self
	{
		return $this->caller;
	}

	/**
	 * @return CallLike|null null for a body entered from outside or a closure
	 */
	public function getCall(): ?CallLike
	{
		return $this->call;
	}

	/**
	 * The chain of calls this body was entered through.
	 *
	 * @return string empty for a body entered from outside
	 */
	public function getCallSite(): string
	{
		return $this->callSite;
	}

	/**
	 * The value the call passes to a parameter, with the frame it is read in: the argument in the caller, or the
	 * parameter's default here.
	 *
	 * @return array{Expr, Frame}|null null when nothing binds it: the body was entered from outside, the arguments
	 *     cannot be matched, or the parameter takes its argument by reference and $byReference is false
	 */
	public function boundParameter(string $name, bool $byReference = false): ?array
	{
		$params = $this->node->params;
		foreach ($params as $position => $param) {
			if (!$param->var instanceof Expr\Variable || $param->var->name !== $name) {
				continue;
			}

			if (
				$this->caller === null
				|| $this->call === null
				|| $param->variadic
				|| (
					$param->byRef
					&& !$byReference
				)
			) {
				return null;
			}

			$positional = true;
			$index = 0;
			foreach ($this->call->getRawArgs() as $arg) {
				if (!$arg instanceof Arg || $arg->unpack) {
					return null;
				}

				if ($arg->name !== null) {
					$positional = false;
					if ($arg->name->toString() === $name) {
						return [$arg->value, $this->caller];
					}

					continue;
				}

				if ($positional && $index === $position) {
					return [$arg->value, $this->caller];
				}

				$index++;
			}

			return $param->default === null ? null : [$param->default, $this];
		}

		return null;
	}

	/**
	 * The same body with locals bound to the expressions an unrolled run of a loop gives them (Loop::getUnrolled()).
	 *
	 * @param array<string, Expr|null> $locals null binds a local to nothing
	 */
	public function withBoundLocals(array $locals): self
	{
		$frame = clone $this;
		foreach ($locals as $name => $expr) {
			if ($expr === null) {
				unset($frame->boundLocals[$name]);
			} else {
				$frame->boundLocals[$name] = $expr;
			}
		}

		return $frame;
	}

	/**
	 * The expression an unrolled run of a loop binds the local to.
	 *
	 * @return Expr|null null where none does
	 */
	public function boundLocal(string $name): ?Expr
	{
		return $this->boundLocals[$name] ?? null;
	}

	/**
	 * A closure's body as run from the frame creating it.
	 *
	 * @param bool $inPlace whether it runs while the statement running it does, not later
	 * @param CallLike|null $handedTo the call the closure is only handed to, which may run it
	 */
	public function runFrom(self $creation, bool $inPlace, ?CallLike $handedTo): self
	{
		$frame = clone $this;
		$frame->creation = $creation;
		$frame->inPlace = $inPlace;
		$frame->handedTo = $handedTo;

		return $frame;
	}

	/**
	 * @return self|null the frame a closure was created in, null for any other body and a closure the driver runs
	 */
	public function getCreation(): ?self
	{
		return $this->creation;
	}

	/**
	 * Whether a closure's body certainly runs where the frame creating it stands, not later; known only in an observed
	 * trace (Composer::observe()).
	 */
	public function isInPlace(): bool
	{
		return $this->inPlace;
	}

	/**
	 * @return CallLike|null the call a closure is handed to where the body runs as an arm of it, null for a body run by an
	 *     invocation
	 */
	public function getHandedTo(): ?CallLike
	{
		return $this->handedTo;
	}

	/** The calls entering the body, up to the depth out, each by its start and end (ValueId::allocation()). */
	public function allocationContext(int $depth): string
	{
		if ($this->context !== null) {
			return $this->context;
		}

		$parts = [];
		$current = $this;
		while (count($parts) < $depth && $current->caller !== null && $current->call !== null) {
			$parts[] = $current->caller->file . ':' . $current->call->getStartFilePos() . '-'
				. $current->call->getEndFilePos();
			$current = $current->caller;
		}

		return $this->context = $parts === [] ? '' : '#' . substr(md5(implode('#', $parts)), 0, 12);
	}

	/** Whether the body runs on another object than the traced one. */
	public function isForeign(): bool
	{
		return $this->foreign;
	}

	/** The frame of the script whose top level the trace runs this frame from, its locals the globals; null outside one. */
	public function globalScope(): ?self
	{
		$root = $this;
		while ($root->caller !== null) {
			$root = $root->caller;
		}

		return $root->node instanceof Function_ && $root->node->name->toString() === MethodSummaries::SCRIPT_NAME
			? $root
			: null;
	}

	/** The body as it runs on the path: its identity under the chain of calls entering it, which keys its locals. */
	public function activation(): string
	{
		return $this->activation ??= $this->callSite . '>' . $this->key;
	}

	/** The body with the classes its declarations are read for, whichever path reaches it. */
	public function declarationKey(): string
	{
		return $this->declarationKey ??= spl_object_id($this->node)
			. ($this->isFree() ? '' : "\0" . $this->entryClass->getName() . "\0" . $this->lexicalClass->getName());
	}

	/** Whether the body is a function or a script's top level: no class, and no $this. */
	public function isFree(): bool
	{
		return $this->label !== null;
	}

	public function label(): string
	{
		return $this->label ?? $this->lexicalClass->getName() . '::' . $this->methodName . '()';
	}

}
