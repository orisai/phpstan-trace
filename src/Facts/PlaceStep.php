<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * One step of a place from its base outwards: an offset (`[k]`), an append (`[]`), a property (`->p`, `?->p`) or a
 * static property (`::$p`). The key is the step's constant name or offset; a step without one names it at run time.
 */
final class PlaceStep
{

	public const OFFSET = 'offset';

	public const APPEND = 'append';

	public const PROPERTY = 'property';

	public const NULLSAFE_PROPERTY = 'nullsafeProperty';

	public const STATIC_PROPERTY = 'staticProperty';

	private string $kind;

	/** @var string|int|null */
	private $key;

	private ?Expr $dynamic;

	private Node $node;

	/**
	 * @param string|int|null $key
	 */
	public function __construct(string $kind, $key, ?Expr $dynamic, Node $node)
	{
		$this->kind = $kind;
		$this->key = $key;
		$this->dynamic = $dynamic;
		$this->node = $node;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	/**
	 * @return string|int|null
	 */
	public function getKey()
	{
		return $this->key;
	}

	public function isDynamic(): bool
	{
		return $this->dynamic !== null;
	}

	public function getDynamic(): ?Expr
	{
		return $this->dynamic;
	}

	public function getNode(): Node
	{
		return $this->node;
	}

}
