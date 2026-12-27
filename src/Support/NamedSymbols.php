<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Support;

use PhpParser\Node;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\ResultCache\ConstantResultCacheValueExtension;
use function array_shift;
use function count;
use function explode;
use function implode;
use function ltrim;
use function strtolower;

/**
 * The classes, functions and constants code names, PHPDocs included, each as its kind and its name: "class App\Foo",
 * "function foo", "constant FOO"; a name PHP looks up in the namespace first is both.
 */
final class NamedSymbols extends NodeVisitorAbstract
{

	public const Class_ = 'class';

	public const Function_ = 'function';

	public const Constant = 'constant';

	private const Literals = ['true' => true, 'false' => true, 'null' => true];

	private bool $bodies;

	private ?Name $counted = null;

	private string $namespace = '';

	/** @var array<string, string> */
	private array $uses = [];

	/** @var array<string, bool> */
	private array $symbols = [];

	private function __construct(bool $bodies)
	{
		$this->bodies = $bodies;
	}

	/**
	 * @param array<Node> $ast with its names resolved
	 * @return array<string, bool> by symbol, whether what it declares is read: the value of a constant, the members of a `@mixin`
	 */
	public static function in(array $ast): array
	{
		return self::collect($ast, true);
	}

	/**
	 * Those the declarations rest on: a body counts only where it declares something.
	 *
	 * @param array<Node> $ast with its names resolved
	 * @return array<string, bool> as in()
	 */
	public static function inDeclarations(array $ast): array
	{
		return self::collect($ast, false);
	}

	/**
	 * @return array{self::Class_|self::Function_|self::Constant, string}
	 */
	public static function split(string $symbol): array
	{
		/** @var array{self::Class_|self::Function_|self::Constant, string} $parts */
		$parts = explode(' ', $symbol, 2);

		return $parts;
	}

	/**
	 * @param array<Node> $ast
	 * @return array<string, bool>
	 */
	private static function collect(array $ast, bool $bodies): array
	{
		$visitor = new self($bodies);
		(new NodeTraverser($visitor))->traverse($ast);

		return $visitor->symbols;
	}

	public function enterNode(Node $node): ?int
	{
		$comment = $node->getDocComment();
		if ($comment !== null) {
			foreach (PhpDocNames::in($comment->getText()) as $name => $isRead) {
				$symbol = self::Class_ . ' ' . $this->qualified($name);
				$this->symbols[$symbol] = $isRead || ($this->symbols[$symbol] ?? false);
			}
		}

		if ($node instanceof Namespace_) {
			$this->uses = [];
			$this->namespace = '';
			if ($node->name !== null) {
				$this->namespace = $node->name->toString();
				$this->counted = $node->name;
			}
		} elseif ($node instanceof Use_ || $node instanceof GroupUse) {
			$prefix = $node instanceof GroupUse ? $node->prefix->toString() . '\\' : '';
			foreach ($node->uses as $use) {
				$this->uses[strtolower($use->getAlias()->toString())] = $prefix . $use->name->toString();
			}

			return NodeVisitor::DONT_TRAVERSE_CHILDREN;
		} elseif ($node instanceof FuncCall || $node instanceof ConstFetch) {
			if ($node->name instanceof Name) {
				$this->count($node instanceof FuncCall ? self::Function_ : self::Constant, $node->name);
			}
		} elseif ($node instanceof ClassConstFetch) {
			if ($node->class instanceof Name) {
				$this->count(self::Class_, $node->class);
			}
		} elseif ($node instanceof ClassMethod || $node instanceof Function_) {
			if (!$this->bodies && !self::isDeclaring($node->stmts ?? [])) {
				$signature = [...$node->attrGroups, ...$node->params];
				if ($node->returnType !== null) {
					$signature[] = $node->returnType;
				}

				(new NodeTraverser($this))->traverse($signature);

				return NodeVisitor::DONT_TRAVERSE_CHILDREN;
			}
		} elseif ($node instanceof Name) {
			if ($node !== $this->counted && !$node->isSpecialClassName()) {
				$this->symbols[self::Class_ . ' ' . $node->toString()] ??= false;
			}
		}

		return null;
	}

	/**
	 * @param array<Node> $body
	 */
	private static function isDeclaring(array $body): bool
	{
		return (new NodeFinder())->findFirst(
			$body,
			static fn (Node $node): bool => $node instanceof ClassLike || $node instanceof Function_,
		) !== null;
	}

	private function count(string $kind, Name $name): void
	{
		$this->counted = $name;
		if (
			($kind === self::Class_ && $name->isSpecialClassName())
			|| ($kind === self::Constant && isset(self::Literals[$name->toLowerString()]))
		) {
			return;
		}

		$this->symbols[$kind . ' ' . self::cased($kind, $name)] = true;
		$namespaced = $name->getAttribute('namespacedName');
		if ($namespaced instanceof Name) {
			$this->symbols[$kind . ' ' . self::cased($kind, $namespaced)] = true;
		}
	}

	/**
	 * As PHPStan's result cache names it: in lower case where PHP ignores the case, a class as written.
	 */
	private static function cased(string $kind, Name $name): string
	{
		if ($kind === self::Class_) {
			return $name->toString();
		}

		return $kind === self::Function_
			? $name->toLowerString()
			: ConstantResultCacheValueExtension::createKey($name->toString());
	}

	private function qualified(string $name): string
	{
		if ($name[0] === '\\') {
			return ltrim($name, '\\');
		}

		$parts = explode('\\', $name);
		$imported = $this->uses[strtolower($parts[0])] ?? null;
		if ($imported === null) {
			return $this->namespace === '' ? $name : $this->namespace . '\\' . $name;
		}

		array_shift($parts);

		return count($parts) === 0 ? $imported : $imported . '\\' . implode('\\', $parts);
	}

}
