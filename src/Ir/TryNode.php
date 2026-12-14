<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Ir;

/**
 * @internal
 */
final class TryNode implements Node
{

	/** @var list<Node> */
	private array $body;

	/** @var list<list<Node>> */
	private array $catches;

	/** @var list<Node>|null */
	private ?array $finally;

	/** @var list<list<string>> */
	private array $types;

	/** @var list<string|null> */
	private array $variables;

	/**
	 * @param list<Node> $body
	 * @param list<list<Node>> $catches
	 * @param list<Node>|null $finally
	 * @param list<list<string>> $types
	 * @param list<string|null> $variables
	 */
	public function __construct(array $body, array $catches, ?array $finally, array $types = [], array $variables = [])
	{
		$this->body = $body;
		$this->catches = $catches;
		$this->finally = $finally;
		$this->types = $types;
		$this->variables = $variables;
	}

	/**
	 * The variable each catch assigns the caught object to, null for a catch without one (PHP 8) or of a dynamic name.
	 *
	 * @return list<string|null>
	 */
	public function getVariables(): array
	{
		return $this->variables;
	}

	/**
	 * The classes each catch names.
	 *
	 * @return list<list<string>>
	 */
	public function getTypes(): array
	{
		return $this->types;
	}

	/**
	 * @return list<Node>
	 */
	public function getBody(): array
	{
		return $this->body;
	}

	/**
	 * @return list<list<Node>>
	 */
	public function getCatches(): array
	{
		return $this->catches;
	}

	/**
	 * @return list<Node>|null
	 */
	public function getFinally(): ?array
	{
		return $this->finally;
	}

}
