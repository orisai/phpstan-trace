<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\NodeScopeResolver;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Dependency\DependencyResolver;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ReflectionProvider;

/**
 * The scope walks of bodies PHPStan is not analysing when they are asked about (a body a trace enters before or beside
 * PHPStan's analysis of its file): a PHPStan walk of a method or function of a parsed file, entered for the class
 * declaring it (a trait's method for a class using it), or of a file's top level, for a ScopePass. The walk uses
 * PHPStan internals (NodeScopeWalk, the only class doing so).
 */
final class ScopeWalks
{

	private NodeScopeResolver $nodeScopeResolver;

	private ScopeFactory $scopeFactory;

	private ReflectionProvider $reflectionProvider;

	private DependencyResolver $dependencyResolver;

	private Parser $parser;

	public function __construct(
		NodeScopeResolver $nodeScopeResolver,
		ScopeFactory $scopeFactory,
		ReflectionProvider $reflectionProvider,
		DependencyResolver $dependencyResolver,
		Parser $parser
	)
	{
		$this->nodeScopeResolver = $nodeScopeResolver;
		$this->scopeFactory = $scopeFactory;
		$this->reflectionProvider = $reflectionProvider;
		$this->dependencyResolver = $dependencyResolver;
		$this->parser = $parser;
	}

	/**
	 * A method of the class-like (a trait's: for the using class, renamed as its adaptations name it) or a function of
	 * the file. The nodes must be the ones the facts asked about were built on (VariableEffects::of()).
	 *
	 * @param ClassMethod|Function_ $body
	 */
	public function ofBody(
		string $file,
		Node $body,
		?ClassLike $classLike = null,
		?string $usingClass = null
	): NodeScopeWalk
	{
		return new NodeScopeWalk(
			$this->nodeScopeResolver,
			$this->scopeFactory,
			$this->reflectionProvider,
			$this->dependencyResolver,
			$this->parser,
			$file,
			null,
			$body,
			$classLike,
			$usingClass,
		);
	}

	/**
	 * The file's top level, as PHPStan analyses the file: the functions and classes it declares are walked too.
	 *
	 * @param array<Node\Stmt> $stmts
	 */
	public function ofFile(string $file, array $stmts): NodeScopeWalk
	{
		return new NodeScopeWalk(
			$this->nodeScopeResolver,
			$this->scopeFactory,
			$this->reflectionProvider,
			$this->dependencyResolver,
			$this->parser,
			$file,
			$stmts,
			null,
			null,
			null,
		);
	}

}
