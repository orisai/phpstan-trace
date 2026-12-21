<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use Closure as PhpClosure;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\ExpressionResultStorage;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\Scope;
use PHPStan\Analyser\ScopeContext;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Analyser\StatementContext;
use PHPStan\Dependency\DependencyResolver;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use Throwable;
use function array_keys;
use function sort;
use function strrpos;
use function strtolower;
use function substr;
use const SORT_STRING;

/**
 * A PHPStan walk of one body PHPStan is not analysing when it is asked about (ScopeWalks), handing its nodes and scopes
 * as PHPStan's own analysis of the file would; the one class of the core reaching PHPStan's internals for it.
 */
final class NodeScopeWalk implements ScopeWalk
{

	private NodeScopeResolver $nodeScopeResolver;

	private ScopeFactory $scopeFactory;

	private ReflectionProvider $reflectionProvider;

	private DependencyResolver $dependencyResolver;

	private Parser $parser;

	private string $file;

	/** @var array<Node\Stmt>|null */
	private ?array $stmts;

	/** @var ClassMethod|Function_|null */
	private ?Node $body;

	private ?ClassLike $classLike;

	private ?string $usingClass;

	/** @var list<ClassReflection> */
	private array $classes = [];

	/**
	 * @param array<Node\Stmt>|null $stmts
	 * @param ClassMethod|Function_|null $body
	 *
	 * @internal
	 */
	public function __construct(
		NodeScopeResolver $nodeScopeResolver,
		ScopeFactory $scopeFactory,
		ReflectionProvider $reflectionProvider,
		DependencyResolver $dependencyResolver,
		Parser $parser,
		string $file,
		?array $stmts,
		?Node $body,
		?ClassLike $classLike,
		?string $usingClass
	)
	{
		$this->nodeScopeResolver = $nodeScopeResolver;
		$this->scopeFactory = $scopeFactory;
		$this->reflectionProvider = $reflectionProvider;
		$this->dependencyResolver = $dependencyResolver;
		$this->parser = $parser;
		$this->file = $file;
		$this->stmts = $stmts;
		$this->body = $body;
		$this->classLike = $classLike;
		$this->usingClass = $usingClass;
	}

	public function walk(callable $visit): ?array
	{
		$modes = self::evaluationModes($this->nodeScopeResolver, false, null);
		try {
			return $this->walkFresh($visit);
		} finally {
			self::evaluationModes($this->nodeScopeResolver, ...$modes);
		}
	}

	/**
	 * Sets the modes of PHPStan's evaluation of a node on demand (a node answered from storage without being visited, a
	 * closure argument typed without its body walked) and returns the ones replaced.
	 *
	 * @return array{bool, Expr|null}
	 */
	private static function evaluationModes(NodeScopeResolver $resolver, bool $stored, ?Expr $consumed): array
	{
		return PhpClosure::bind(static function (NodeScopeResolver $resolver, bool $stored, ?Expr $consumed): array {
			$replaced = [$resolver->returnStoredExpressionResults, $resolver->consumeStoredExpression];
			$resolver->returnStoredExpressionResults = $stored;
			$resolver->consumeStoredExpression = $consumed;

			return $replaced;
		}, null, NodeScopeResolver::class)($resolver, $stored, $consumed);
	}

	/**
	 * @param callable(Node, Scope): void $visit
	 * @return list<string>|null
	 */
	private function walkFresh(callable $visit): ?array
	{
		$this->classes = [];
		try {
			$scope = $this->scopeFactory->create(ScopeContext::create($this->file));
			if ($this->body === null) {
				$dependencies = $this->nodeScopeResolver->processFileNodes($this->stmts ?? [], $scope, $visit);
			} else {
				$body = $this->body;
				$class = $this->classLike !== null ? self::nameOf($this->classLike) : null;
				if ($this->classLike !== null && $class === null) {
					return null;
				}

				$namespaced = $class ?? ($body instanceof Function_ ? self::nameOf($body) : null);
				$separator = $namespaced === null ? false : strrpos($namespaced, '\\');
				if ($namespaced !== null && $separator !== false) {
					$scope = $scope->enterNamespace(substr($namespaced, 0, $separator));
				}

				if ($class !== null) {
					$scope = $this->usingClass !== null
						? $scope->enterClass($this->reflectionProvider->getClass($this->usingClass))
						->enterTrait($this->reflectionProvider->getClass($class))
						: $scope->enterClass($this->reflectionProvider->getClass($class));
				}

				if ($this->usingClass !== null && $body instanceof ClassMethod && $class !== null) {
					$body = $this->asUsed($body, $class, $this->usingClass);
				}

				$walkScope = $scope->toWalkScope();
				$storage = new ExpressionResultStorage();
				$walkScope->pushExpressionResultStorage($storage);
				$gatherers = $this->nodeScopeResolver->suspendNodeGatherers();
				try {
					$dependencies = $this->nodeScopeResolver->processStmtNodesInternal(
						$this->classLike ?? $body,
						[$body],
						$walkScope,
						$storage,
						$visit,
						StatementContext::createTopLevel(),
					)->getDependencies();
				} finally {
					$this->nodeScopeResolver->restoreNodeGatherers($gatherers);
					$walkScope->popExpressionResultStorage();
				}
			}

			$resolved = $this->dependencyResolver->resolveFileDependencies($dependencies, []);
		} catch (Throwable $e) {
			return null;
		}

		$this->classes = $resolved->getClassReflections();
		$files = [];
		foreach ([...$resolved->getFileDependencies(), ...$resolved->getUsedTraitFileDependencies()] as $dependency) {
			if ($dependency !== $this->file) {
				$files[$dependency] = true;
			}
		}

		$files = array_keys($files);
		sort($files, SORT_STRING);

		return $files;
	}

	/**
	 * The classes the last walk depended on, as PHPStan's result cache resolves them (for a caller recording values
	 * extensions declare through PHPStan's DependencyTracker).
	 *
	 * @return list<ClassReflection>
	 */
	public function dependedOnClasses(): array
	{
		return $this->classes;
	}

	/**
	 * @param ClassLike|Function_ $node
	 */
	private static function nameOf(Node $node): ?string
	{
		if (isset($node->namespacedName)) {
			return $node->namespacedName->toString();
		}

		return $node instanceof Function_ ? $node->name->toString() : null;
	}

	/** The last alias of the method in a `use` of the trait names it, as PHPStan's TraitUseHandler does. */
	private function asUsed(ClassMethod $method, string $traitName, string $usingClass): ClassMethod
	{
		$file = $this->reflectionProvider->getClass($usingClass)->getFileName();
		if ($file === null) {
			return $method;
		}

		$lower = strtolower($method->name->toString());
		$newName = null;
		$newModifier = null;
		foreach ((new NodeFinder())->findInstanceOf($this->parser->parseFile($file), ClassLike::class) as $classLike) {
			if (self::nameOf($classLike) !== $usingClass) {
				continue;
			}

			foreach ($classLike->getTraitUses() as $traitUse) {
				$usesTrait = false;
				foreach ($traitUse->traits as $trait) {
					$usesTrait = $usesTrait || $trait->toString() === $traitName;
				}

				if (!$usesTrait) {
					continue;
				}

				foreach ($traitUse->adaptations as $adaptation) {
					if (
						!$adaptation instanceof Stmt\TraitUseAdaptation\Alias
						|| strtolower($adaptation->method->toString()) !== $lower
						|| ($adaptation->trait !== null && $adaptation->trait->toString() !== $traitName)
					) {
						continue;
					}

					$newModifier = $adaptation->newModifier ?? $newModifier;
					$newName = $adaptation->newName ?? $newName;
				}
			}
		}

		if ($newName === null && $newModifier === null) {
			return $method;
		}

		$used = clone $method;
		if ($newModifier !== null) {
			$used->flags = $used->flags & ~Modifiers::VISIBILITY_MASK | $newModifier;
		}

		if ($newName !== null) {
			$used->setAttribute('originalTraitMethodName', $lower);
			$used->name = $newName;
		}

		return $used;
	}

}
