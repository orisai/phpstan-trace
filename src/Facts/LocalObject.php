<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use PhpParser\Node;

/**
 * An object a body names, by where it comes from (its kind): created by the body, or from outside, standing for the
 * value whatever it is (it may be no object).
 */
final class LocalObject
{

	public const THIS = 'this';

	public const PARAMETER = 'parameter';

	public const CAPTURED = 'captured';

	public const NEW = 'new';

	public const CLONE = 'clone';

	public const COPY = 'copy';

	public const CHILD = 'child';

	public const FRESH_RESULT = 'freshResult';

	public const CLOSURE = 'closure';

	public const RESULT = 'result';

	public const CAUGHT = 'caught';

	public const ITERATED = 'iterated';

	public const OPAQUE = 'opaque';

	private const FRESH = [
		self::NEW => true,
		self::CLONE => true,
		self::COPY => true,
		self::CHILD => true,
		self::FRESH_RESULT => true,
		self::CLOSURE => true,
	];

	private string $id;

	private string $kind;

	private ?Node $node;

	private bool $summary;

	private ?string $name;

	private ?CallPayload $payload;

	/** @var list<string> */
	private array $sources;

	/**
	 * @param list<string> $sources
	 */
	public function __construct(
		string $id,
		string $kind,
		?Node $node,
		bool $summary,
		?string $name = null,
		?CallPayload $payload = null,
		array $sources = []
	)
	{
		$this->id = $id;
		$this->kind = $kind;
		$this->node = $node;
		$this->summary = $summary;
		$this->name = $name;
		$this->payload = $payload;
		$this->sources = $sources;
	}

	/** Unique within the body's facts: the kind, the site's number, `*` for a summary. */
	public function getId(): string
	{
		return $this->id;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	/**
	 * The node creating or bringing it: the `new`, clone, call, closure, catch, foreach or read.
	 *
	 * @return Node|null null for `$this` and parameters
	 */
	public function getNode(): ?Node
	{
		return $this->node;
	}

	/** Whether it stands for the objects an earlier run of its site created (in a loop): never one object. */
	public function isSummary(): bool
	{
		return $this->summary;
	}

	/** The parameter's or captured variable's name. */
	public function getName(): ?string
	{
		return $this->name;
	}

	/** What the domain said of a child a call created. */
	public function getPayload(): ?CallPayload
	{
		return $this->payload;
	}

	/** Whether the body created it (no other reference to it exists until it escapes). */
	public function isFresh(): bool
	{
		return isset(self::FRESH[$this->kind]);
	}

	/**
	 * The objects a clone or copy was made of, on any path (ids of the same facts).
	 *
	 * @return list<string>
	 */
	public function getSources(): array
	{
		return $this->sources;
	}

}
