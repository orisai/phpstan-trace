<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use function array_intersect_key;
use function array_key_exists;
use function assert;
use function count;
use function serialize;
use function strncmp;

/**
 * One path through the traced code: the path variables an extension sets (a framework's request state), what each live
 * body's locals and the fields of the objects holding a traced value may hold, and the domain's state.
 */
final class PathState
{

	/** A local of a name with this prefix holds what it holds on every path joined: a join keeps the ids both hold. */
	public const MUST = "\0must:";

	/** @var array<string, string|null> */
	private array $vars;

	private DomainState $domain;

	/** @var array<string, array<string, array<string, true>>> */
	private array $locals;

	/** @var array<string, array<string, array<string, true>>> */
	private array $heap;

	private ?DomainState $recording;

	private ?string $key = null;

	private ?string $heapKey = null;

	/** @var array<string, string> */
	private array $localsKeys = [];

	/**
	 * @param array<string, string|null> $vars
	 * @param array<string, array<string, array<string, true>>> $locals
	 * @param array<string, array<string, array<string, true>>> $heap
	 */
	public function __construct(
		array $vars,
		DomainState $domain,
		array $locals = [],
		array $heap = [],
		?DomainState $recording = null
	)
	{
		$this->vars = $vars;
		$this->domain = $domain;
		$this->locals = $locals;
		$this->heap = $heap;
		$this->recording = $recording;
	}

	public function key(): string
	{
		return $this->key ??= $this->varsKey() . ($this->domain instanceof PartitionedState
			? "\0" . $this->domain->partition()
			: '');
	}

	/** The path variables alone, without the domain's partition. */
	public function varsKey(): string
	{
		return serialize($this->vars);
	}

	public function hasVar(string $name): bool
	{
		return isset($this->vars[$name]) || array_key_exists($name, $this->vars);
	}

	public function getVar(string $name): ?string
	{
		return $this->vars[$name] ?? null;
	}

	public function withVar(string $name, ?string $value): self
	{
		$vars = $this->vars;
		$vars[$name] = $value;

		return new self($vars, $this->domain, $this->locals, $this->heap, $this->recording);
	}

	public function withoutVar(string $name): self
	{
		if (!$this->hasVar($name)) {
			return $this;
		}

		$vars = $this->vars;
		unset($vars[$name]);

		return new self($vars, $this->domain, $this->locals, $this->heap, $this->recording);
	}

	public function getDomain(): DomainState
	{
		return $this->domain;
	}

	/**
	 * What a recording of the trace (dumpTrace()) keeps of the path apart from the domain's state; a recorded trace
	 * starts every path with one, a join of a path without one keeps none.
	 */
	public function getRecording(): ?DomainState
	{
		return $this->recording;
	}

	public function withRecording(DomainState $recording): self
	{
		return new self($this->vars, $this->domain, $this->locals, $this->heap, $recording);
	}

	public function withDomain(DomainState $domain): self
	{
		return new self($this->vars, $domain, $this->locals, $this->heap, $this->recording);
	}

	/**
	 * @return array<string, true>
	 */
	public function local(string $activation, string $name): array
	{
		return $this->locals[$activation][$name] ?? [];
	}

	/**
	 * @return array<string, array<string, true>>
	 */
	public function locals(string $activation): array
	{
		return $this->locals[$activation] ?? [];
	}

	/**
	 * @param array<string, true> $ids
	 */
	public function withLocal(string $activation, string $name, array $ids): self
	{
		if (($this->locals[$activation][$name] ?? []) === $ids) {
			return $this;
		}

		$locals = $this->locals;
		if ($ids === []) {
			unset($locals[$activation][$name]);
			if ($locals[$activation] === []) {
				unset($locals[$activation]);
			}
		} else {
			$locals[$activation][$name] = $ids;
		}

		return new self($this->vars, $this->domain, $locals, $this->heap, $this->recording);
	}

	public function withoutActivation(string $activation): self
	{
		if (!isset($this->locals[$activation])) {
			return $this;
		}

		$locals = $this->locals;
		unset($locals[$activation]);

		return new self($this->vars, $this->domain, $locals, $this->heap, $this->recording);
	}

	public function localsKey(string $activation): string
	{
		return $this->localsKeys[$activation] ??= (isset($this->locals[$activation])
			? serialize($this->locals[$activation])
			: '') . ($this->heap === [] ? '' : "\0" . ($this->heapKey ??= serialize($this->heap)));
	}

	/**
	 * @return array<string, true>
	 */
	public function field(string $object, string $name): array
	{
		return $this->heap[$object][$name] ?? [];
	}

	/**
	 * @return array<string, array<string, true>>
	 */
	public function fields(string $object): array
	{
		return $this->heap[$object] ?? [];
	}

	/**
	 * @return array<string, array<string, array<string, true>>>
	 */
	public function getHeap(): array
	{
		return $this->heap;
	}

	/**
	 * The field may hold what it held and what is stored into it.
	 *
	 * @param array<string, true> $ids
	 */
	public function withField(string $object, string $name, array $ids): self
	{
		$held = $this->heap[$object][$name] ?? [];
		$joined = $held + $ids;
		if (count($joined) === count($held)) {
			return $this;
		}

		$heap = $this->heap;
		$heap[$object][$name] = $joined;

		return new self($this->vars, $this->domain, $this->locals, $heap, $this->recording);
	}

	/**
	 * The field holds exactly what is stored into it: the store replaced what it held (Values::assignment() decides when
	 * it may).
	 *
	 * @param array<string, true> $ids
	 */
	public function withFieldReplaced(string $object, string $name, array $ids): self
	{
		if (($this->heap[$object][$name] ?? []) === $ids) {
			return $this;
		}

		$heap = $this->heap;
		if ($ids === []) {
			unset($heap[$object][$name]);
			if ($heap[$object] === []) {
				unset($heap[$object]);
			}
		} else {
			$heap[$object][$name] = $ids;
		}

		return new self($this->vars, $this->domain, $this->locals, $heap, $this->recording);
	}

	/**
	 * @param array<string, array<string, array<string, true>>> $heap
	 */
	public function withHeap(array $heap): self
	{
		return new self(
			$this->vars,
			$this->domain,
			$this->locals,
			self::unionLocals($this->heap, $heap),
			$this->recording,
		);
	}

	public function joinedWith(self $other, string $reason): self
	{
		return new self(
			$this->vars,
			$this->domain->joinedWith($other->domain, $reason),
			self::unionLocals($this->locals, $other->locals),
			self::unionLocals($this->heap, $other->heap),
			$this->recording === null || $other->recording === null
				? null
				: $this->recording->joinedWith($other->recording, $reason),
		);
	}

	/** Two paths of different partitions joined past the bound (PartitionedState::joinedApart()). */
	public function joinedApart(self $other, string $reason): self
	{
		$domain = $this->domain;
		assert($domain instanceof PartitionedState);

		return new self(
			$this->vars,
			$domain->joinedApart($other->domain, $reason),
			self::unionLocals($this->locals, $other->locals),
			self::unionLocals($this->heap, $other->heap),
			$this->recording === null || $other->recording === null
				? null
				: $this->recording->joinedWith($other->recording, $reason),
		);
	}

	/**
	 * @param array<string, array<string, array<string, true>>> $left
	 * @param array<string, array<string, array<string, true>>> $right
	 * @return array<string, array<string, array<string, true>>>
	 */
	public static function unionLocals(array $left, array $right): array
	{
		if ($left === $right) {
			return $left;
		}

		foreach ($left as $activation => $names) {
			foreach ($names as $name => $ids) {
				if (strncmp($name, self::MUST, 6) !== 0) {
					continue;
				}

				$both = array_intersect_key($ids, $right[$activation][$name] ?? []);
				if ($both === []) {
					unset($left[$activation][$name]);
				} else {
					$left[$activation][$name] = $both;
				}
			}
		}

		foreach ($right as $activation => $names) {
			foreach ($names as $name => $ids) {
				if (strncmp($name, self::MUST, 6) !== 0) {
					$left[$activation][$name] = ($left[$activation][$name] ?? []) + $ids;
				}
			}

			if (($left[$activation] ?? null) === []) {
				unset($left[$activation]);
			}
		}

		return $left;
	}

}
