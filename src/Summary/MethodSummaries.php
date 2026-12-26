<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Summary;

use OriPhpstan\Trace\Dispatch\CalleeDeclarations;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Includes\IncludeAnswer;
use OriPhpstan\Trace\Includes\IncludeResolvers;
use OriPhpstan\Trace\Includes\IncludeSite;
use OriPhpstan\Trace\Model\BodyModelRegistry;
use OriPhpstan\Trace\Parse\RetainingParser;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\HaltCompiler;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PHPStan\File\CouldNotReadFileException;
use PHPStan\Parser\Parser;
use PHPStan\Parser\ParserErrorsException;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ReflectionProvider;
use ReflectionMethod;
use function array_key_exists;
use function count;
use function is_array;
use function is_string;
use function ltrim;
use function realpath;
use function spl_object_id;
use function strlen;
use function strncmp;
use function strpos;
use function strtolower;
use const DIRECTORY_SEPARATOR;

/**
 * One parse per file and one summary per method body for a tracing pass, the parsed nodes kept: a node identity names
 * the same file and method for as long as the summaries live.
 */
final class MethodSummaries
{

	public const SCRIPT_NAME = '{main}';

	private Parser $parser;

	private Parser $foreignParser;

	/** @var list<string> */
	private array $analysedPaths = [];

	/** @var array<string, array<Stmt>> */
	private array $parsed = [];

	/**
	 * Per file, the methods by start line and lower-cased name, each with the lower-cased name of its class-like (null
	 * for an anonymous class) and whether that is a trait.
	 *
	 * @var array<string, array<string, list<array{string|null, bool, ClassMethod}>>>
	 */
	private array $methodNodesByLineAndName = [];

	/** @var array<string, list<array{ClassMethod, string|null}>> */
	private array $methodNodesOfFile = [];

	/** @var array<string, array<string, array{string, Function_}>> */
	private array $functionNodesByFile = [];

	/** @var array<string, Function_|null> */
	private array $scriptNodes = [];

	/** @var array<int, MethodSummary> */
	private array $summaries = [];

	/**
	 * The summarised nodes, held so that no node created later takes the identity a summary is known by.
	 *
	 * @var array<int, ClassMethod|Function_|Closure|ArrowFunction>
	 */
	private array $summarised = [];

	/** @var array<string, array<int, array<mixed>>> */
	private array $collected = [];

	private int $keptByRelease = 0;

	private ?BodyModelRegistry $models;

	/** @var array<string, array{string, ClassMethod}|null> */
	private array $modelOf = [];

	private IncludeResolvers $includes;

	private ?CalleeDeclarations $callees = null;

	/**
	 * @param list<string> $analysedPaths
	 */
	public function __construct(
		Parser $parser,
		?Parser $foreignParser = null,
		array $analysedPaths = [],
		?BodyModelRegistry $models = null,
		?IncludeResolvers $includes = null
	)
	{
		$this->parser = $parser;
		$this->models = $models;
		$this->includes = $includes ?? new IncludeResolvers();
		$this->foreignParser = $foreignParser ?? $parser;
		foreach ($analysedPaths as $path) {
			$real = realpath($path);
			$this->analysedPaths[] = $real === false ? $path : $real;
		}
	}

	/**
	 * Every method of the file, class-like by class-like, its property hooks after its methods as `methodNode()` names
	 * them.
	 *
	 * @return list<array{ClassMethod, string|null}> each method with the name of its class-like as declared, null for an
	 *     anonymous class
	 */
	public function methodNodes(string $file): array
	{
		$this->indexMethods($file);

		return $this->methodNodesOfFile[$file];
	}

	private function indexMethods(string $file): void
	{
		if (array_key_exists($file, $this->methodNodesOfFile)) {
			return;
		}

		$byName = [];
		$all = [];
		foreach ((new NodeFinder())->findInstanceOf($this->parse($file), ClassLike::class) as $classLike) {
			$declared = isset($classLike->namespacedName) ? $classLike->namespacedName->toString() : null;
			$owner = $declared === null ? null : strtolower($declared);
			$trait = $classLike instanceof Trait_;
			$hooked = $classLike->getProperties();
			foreach ($classLike->getMethods() as $method) {
				$byName[$method->getStartLine() . ':' . $method->name->toLowerString()][] = [$owner, $trait, $method];
				$all[] = [$method, $declared];
				foreach ($method->params as $param) {
					$hooked[] = $param;
				}
			}

			foreach ($hooked as $property) {
				if ($property->hooks === []) {
					continue;
				}

				$names = [];
				if ($property instanceof Property) {
					foreach ($property->props as $item) {
						$names[] = $item->name->toString();
					}
				} elseif ($property->var instanceof Variable && is_string($property->var->name)) {
					$names[] = $property->var->name;
				}

				foreach ($names as $name) {
					foreach ($property->hooks as $hook) {
						$method = self::hookMethod($name, $hook);
						$byName[$hook->getStartLine() . ':' . $method->name->toLowerString()][] = [$owner, $trait, $method];
						$all[] = [$method, $declared];
					}
				}
			}
		}

		$this->methodNodesByLineAndName[$file] = $byName;
		$this->methodNodesOfFile[$file] = $all;
	}

	/**
	 * A property hook as the method reflection names it (`$name::get`, `$name::set`): a short `get` returns its
	 * expression, a short `set` stores it into the property, and a `set` declaring no parameter takes `$value`.
	 */
	private static function hookMethod(string $property, PropertyHook $hook): ClassMethod
	{
		$kind = $hook->name->toLowerString();
		$body = $hook->body;
		if ($body instanceof Expr) {
			$body = $kind === 'get'
				? [new Return_($body, $body->getAttributes())]
				: [new Expression(
					new Assign(new PropertyFetch(new Variable('this'), $property), $body, $body->getAttributes()),
					$body->getAttributes(),
				)];
		}

		$params = $hook->params;
		if ($kind === 'set' && $params === []) {
			$params = [new Param(new Variable('value'))];
		}

		return new ClassMethod(
			'$' . $property . '::' . $kind,
			['params' => $params, 'stmts' => $body, 'byRef' => $hook->byRef],
			$hook->getAttributes(),
		);
	}

	/** What the declarations of callees say, read once for every trace over these summaries. */
	public function callees(ReflectionProvider $reflectionProvider): CalleeDeclarations
	{
		if ($this->callees === null || !$this->callees->reads($reflectionProvider)) {
			$this->callees = new CalleeDeclarations($reflectionProvider);
		}

		return $this->callees;
	}

	/** What an include site may reach of the including scope (IncludeResolver). */
	public function includeAnswer(IncludeSite $site): IncludeAnswer
	{
		return $this->includes->answer($site);
	}

	/**
	 * The model replacing the body of the method (BodyModels): the file and the model's method, null where the trace
	 * enters the body.
	 *
	 * @return array{string, ClassMethod}|null
	 */
	public function modelOf(ReflectionMethod $target): ?array
	{
		if ($this->models === null) {
			return null;
		}

		$declaring = $target->getDeclaringClass();
		$key = strtolower($declaring->getName() . '::' . $target->getName());
		if (array_key_exists($key, $this->modelOf)) {
			return $this->modelOf[$key];
		}

		$model = $this->modelIn($declaring->getName(), $target->getName(), false);
		for ($ancestor = $declaring->getParentClass(); $model === null && $ancestor !== false; $ancestor = $ancestor->getParentClass()) {
			$model = $this->modelIn($ancestor->getName(), $target->getName(), true);
		}

		return $this->modelOf[$key] = $model;
	}

	/**
	 * @return array{string, ClassMethod}|null
	 */
	private function modelIn(string $className, string $methodName, bool $override): ?array
	{
		$file = $this->models === null ? null : $this->models->fileOf($className);
		if ($file === null) {
			return null;
		}

		$this->indexMethods($file);
		foreach ($this->methodNodesByLineAndName[$file] as $methods) {
			foreach ($methods as [, , $node]) {
				if (
					$node->name->toLowerString() === strtolower($methodName)
					&& $node->stmts !== null
					&& (!$override || strpos(
						(string) $node->getDocComment(),
						'@orisai-trace-model-overrides',
					) !== false)
				) {
					return [$file, $node];
				}
			}
		}

		return null;
	}

	/**
	 * The method of that name starting on that line that the class declares or takes from a trait.
	 *
	 * @return ClassMethod|null never a method of another named class; null also when the line holds several methods of
	 *     that name a trait or an anonymous class declares
	 */
	public function methodNode(string $file, int $startLine, string $name, string $class): ?ClassMethod
	{
		$this->indexMethods($file);

		$class = strtolower(ltrim($class, '\\'));
		$found = null;
		$candidates = 0;
		foreach ($this->methodNodesByLineAndName[$file][$startLine . ':' . strtolower(
			$name,
		)] ?? [] as [$owner, $trait, $method]) {
			if ($owner === $class) {
				return $method;
			}

			if ($owner === null || $trait) {
				$found = $method;
				$candidates++;
			}
		}

		return $candidates === 1 ? $found : null;
	}

	/**
	 * The functions the file declares outside classes, a conditional declaration included, by lower-cased fully
	 * qualified name with the name as declared; the first declaration of a name wins.
	 *
	 * @return array<string, array{string, Function_}>
	 */
	public function functionNodes(string $file): array
	{
		if (array_key_exists($file, $this->functionNodesByFile)) {
			return $this->functionNodesByFile[$file];
		}

		$index = [];
		foreach ($this->parse($file) as $stmt) {
			$namespace = $stmt instanceof Namespace_ && $stmt->name !== null ? $stmt->name->toString() . '\\' : '';
			self::collectFunctions([$stmt], $namespace, $index);
		}

		return $this->functionNodesByFile[$file] = $index;
	}

	public function functionNode(string $file, string $name): ?Function_
	{
		return $this->functionNodes($file)[strtolower(ltrim($name, '\\'))][1] ?? null;
	}

	/**
	 * The file and the node of a declaration's body as written, a trait method's in the trait's file.
	 *
	 * @param FunctionReflection|ExtendedMethodReflection $declaration
	 * @return array{string, Function_|ClassMethod}|null null for a declaration without a body or with no file
	 */
	public function bodyOf($declaration): ?array
	{
		if ($declaration instanceof FunctionReflection) {
			$file = $declaration->getFileName();
			$node = $file === null ? null : $this->functionNode($file, $declaration->getName());

			return $file === null || $node === null ? null : [$file, $node];
		}

		$native = $declaration->getDeclaringClass()->getNativeReflection();
		if (!$native->hasMethod($declaration->getName())) {
			return null; // @codeCoverageIgnore a class declares the methods its reflection names
		}

		$method = $native->getMethod($declaration->getName());
		$file = $method->getFileName();
		$startLine = $method->getStartLine();
		if ($file === false || $startLine === false) {
			return null;
		}

		$class = $method->getDeclaringClass()->getName();
		$node = $this->methodNode($file, $startLine, $method->getName(), $class)
			?? $this->methodNode($file, $startLine, CallResolver::bodyName($method), $class);

		return $node === null || $node->stmts === null ? null : [$file, $node];
	}

	/**
	 * The statements a file runs when it is executed, outside its declarations, as one function-like body; null for
	 * a file that only declares.
	 */
	public function scriptNode(string $file): ?Function_
	{
		if (array_key_exists($file, $this->scriptNodes)) {
			return $this->scriptNodes[$file];
		}

		$stmts = [];
		self::topLevel($this->parse($file), $stmts);
		$runs = false;
		foreach ($stmts as $stmt) {
			$runs = $runs || !$stmt instanceof Function_;
		}

		return $this->scriptNodes[$file] = $runs
			? new Function_(new Identifier(self::SCRIPT_NAME), ['stmts' => $stmts], ['startLine' => 0])
			: null;
	}

	/**
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 */
	public function of($node): MethodSummary
	{
		$id = spl_object_id($node);
		if (isset($this->summaries[$id])) {
			return $this->summaries[$id];
		}

		$this->summarised[$id] = $node;

		return $this->summaries[$id] = SummaryBuilder::build($node);
	}

	/**
	 * What a collector collects from a body, collected once per body.
	 *
	 * @template T of array<mixed>
	 * @param BodyCollector<T> $collector
	 * @param ClassMethod|Function_|Closure|ArrowFunction $node
	 * @return T
	 */
	public function collected(BodyCollector $collector, $node): array
	{
		// @phpstan-ignore return.type (an id caches only what its collector collects)
		return $this->collected[$collector->id()][spl_object_id($node)] ??= $collector->collect($this->of($node));
	}

	/**
	 * Forgets the bodies and summaries read so far, all at once, as each is keyed by its node's identity, which another
	 * node may take once the first is freed; the shared parse keeps a file of the analysed paths within its limits.
	 */
	public function release(): void
	{
		foreach ($this->parsed as $file => $stmts) {
			if ($this->isAnalysed($file)) {
				unset($this->parsed[$file]);
			}
		}

		$this->methodNodesByLineAndName = [];
		$this->methodNodesOfFile = [];
		$this->modelOf = [];
		$this->functionNodesByFile = [];
		$this->scriptNodes = [];
		$this->summaries = [];
		$this->summarised = [];
		$this->collected = [];
		$this->keptByRelease = count($this->parsed);
		if ($this->parser instanceof RetainingParser) {
			$this->parser->release();
		}
	}

	public function filesReadSinceRelease(): int
	{
		return count($this->parsed) - $this->keptByRelease;
	}

	/**
	 * @return array<Stmt>
	 */
	private function parse(string $file): array
	{
		if (array_key_exists($file, $this->parsed)) {
			return $this->parsed[$file];
		}

		try {
			return $this->parsed[$file] = ($this->isAnalysed($file) ? $this->parser : $this->foreignParser)
				->parseFile($file);
		} catch (ParserErrorsException | CouldNotReadFileException $e) {
			return $this->parsed[$file] = [];
		}
	}

	private function isAnalysed(string $file): bool
	{
		if ($this->foreignParser === $this->parser) {
			return true;
		}

		$real = realpath($file);
		$file = $real === false ? $file : $real;
		foreach ($this->analysedPaths as $base) {
			if ($file === $base || strncmp($file, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) === 0) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<mixed> $nodes
	 * @param array<string, array{string, Function_}> $index
	 */
	private static function collectFunctions(array $nodes, string $namespace, array &$index): void
	{
		foreach ($nodes as $node) {
			if (
				!$node instanceof Node
				|| $node instanceof ClassLike
				|| $node instanceof Closure
				|| $node instanceof ArrowFunction
			) {
				continue;
			}

			if ($node instanceof Function_) {
				$name = $namespace . $node->name->toString();
				$index[strtolower($name)] ??= [$name, $node];

				continue;
			}

			foreach ($node->getSubNodeNames() as $subName) {
				// @phpstan-ignore property.dynamicName
				$sub = $node->$subName;
				if ($sub instanceof Node) {
					self::collectFunctions([$sub], $namespace, $index);
				} elseif (is_array($sub)) {
					self::collectFunctions($sub, $namespace, $index);
				}
			}
		}
	}

	/**
	 * @param array<Stmt> $stmts
	 * @param list<Stmt> $into
	 */
	private static function topLevel(array $stmts, array &$into): void
	{
		foreach ($stmts as $stmt) {
			if ($stmt instanceof Namespace_) {
				self::topLevel($stmt->stmts, $into);

				continue;
			}

			if ($stmt instanceof Declare_) {
				self::topLevel($stmt->stmts ?? [], $into);

				continue;
			}

			if (
				$stmt instanceof ClassLike
				|| $stmt instanceof Use_
				|| $stmt instanceof GroupUse
				|| $stmt instanceof Nop
				|| $stmt instanceof HaltCompiler
			) {
				continue;
			}

			$into[] = $stmt;
		}
	}

}
