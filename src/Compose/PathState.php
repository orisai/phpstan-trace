<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Compose;

use function array_intersect_key;
use function array_key_exists;
use function assert;
use function count;
use function serialize;
use function strlen;
use function strncmp;
use function substr;

/**
 * One path through the traced code: the path variables an extension sets (a framework's request state), what each live
 * body's locals and the fields of the objects holding a traced value may hold, and the domain's state.
 */
final class PathState
{

	/** A local of a name with this prefix holds what it holds on every path joined: a join keeps the ids both hold. */
	public const MUST = "\0must:";

	/** The links of an activation's locals to the globals: under this prefix and the activation, a must-name per variable. */
	private const LINKS = "\0global>";

	private const AT = "\0at:";

	private const AS = "\0as:";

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
		[$activation, $name] = $this->linked($activation, $name) ?? [$activation, $name];

		return $this->locals[$activation][$name] ?? [];
	}

	/**
	 * The locals of an activation, a variable bound to a global with what the global holds.
	 *
	 * @return array<string, array<string, true>>
	 */
	public function locals(string $activation): array
	{
		$locals = $this->locals[$activation] ?? [];
		foreach ($this->locals[self::LINKS . $activation] ?? [] as $link => $target) {
			[$global, $name] = self::target($target);
			foreach (self::localsOf($this->locals[$global] ?? [], $name) as $local => $ids) {
				$locals[self::renamed($local, $name, substr($link, strlen(self::MUST)))] = $ids;
			}
		}

		return $locals;
	}

	/**
	 * The activation and the name of the global a variable of the activation is bound to, null for one not bound.
	 *
	 * @return array{string, string}|null
	 */
	public function globalOf(string $activation, string $variable): ?array
	{
		$target = $this->locals[self::LINKS . $activation][self::MUST . $variable] ?? null;

		return $target === null ? null : self::target($target);
	}

	/** The variable bound to a global, read and written there until it is unbound. */
	public function withGlobal(string $activation, string $variable, string $global, string $name): self
	{
		return $this->withOwnLocal(
			self::LINKS . $activation,
			self::MUST . $variable,
			[self::AT . $global => true, self::AS . $name => true],
		);
	}

	public function withoutGlobal(string $activation, string $variable): self
	{
		return $this->withOwnLocal(self::LINKS . $activation, self::MUST . $variable, []);
	}

	/**
	 * @param array<string, true> $ids
	 */
	public function withLocal(string $activation, string $name, array $ids): self
	{
		[$activation, $name] = $this->linked($activation, $name) ?? [$activation, $name];

		return $this->withOwnLocal($activation, $name, $ids);
	}

	/**
	 * @param array<string, true> $ids
	 */
	private function withOwnLocal(string $activation, string $name, array $ids): self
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
		if (!isset($this->locals[$activation]) && !isset($this->locals[self::LINKS . $activation])) {
			return $this;
		}

		$locals = $this->locals;
		unset($locals[$activation], $locals[self::LINKS . $activation]);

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
			self::unionLocals(
				self::unlinkedApart($this->locals, $other->locals),
				self::unlinkedApart($other->locals, $this->locals),
			),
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
			self::unionLocals(
				self::unlinkedApart($this->locals, $other->locals),
				self::unlinkedApart($other->locals, $this->locals),
			),
			self::unionLocals($this->heap, $other->heap),
			$this->recording === null || $other->recording === null
				? null
				: $this->recording->joinedWith($other->recording, $reason),
		);
	}

	/**
	 * Where a local of the activation is kept when its variable is bound to a global: the global's activation and name.
	 *
	 * @return array{string, string}|null
	 */
	private function linked(string $activation, string $local): ?array
	{
		if (!isset($this->locals[self::LINKS . $activation])) {
			return null;
		}

		$variable = strncmp($local, "\0", 1) === 0 ? ArrayLocals::variableOf($local) : $local;
		$target = $variable === null ? null : $this->globalOf($activation, $variable);

		return $target === null ? null : [$target[0], self::renamed($local, $variable, $target[1])];
	}

	/**
	 * @param array<string, true> $target
	 * @return array{string, string}
	 */
	private static function target(array $target): array
	{
		$global = '';
		$name = '';
		foreach ($target as $part => $_) {
			if (strncmp($part, self::AT, strlen(self::AT)) === 0) {
				$global = substr($part, strlen(self::AT));
			} else {
				$name = substr($part, strlen(self::AS));
			}
		}

		return [$global, $name];
	}

	/**
	 * The locals keeping a variable: its value, and its array's marker and items.
	 *
	 * @param array<string, array<string, true>> $locals
	 * @return array<string, array<string, true>>
	 */
	private static function localsOf(array $locals, string $variable): array
	{
		$of = [];
		foreach ($locals as $local => $ids) {
			if ($local === $variable || ArrayLocals::variableOf($local) === $variable) {
				$of[$local] = $ids;
			}
		}

		return $of;
	}

	/** A local keeping one variable renamed to the one keeping another. */
	private static function renamed(string $local, string $from, string $to): string
	{
		if ($local === $from) {
			return $to;
		}

		return $local === ArrayLocals::marker($from)
			? ArrayLocals::marker($to)
			: ArrayLocals::item($to, ArrayLocals::itemKey($local, $from));
	}

	/**
	 * The locals of a path whose bindings to a global the other path joined does not share: the variable takes what the
	 * global holds and is no longer bound, and the global may be changed later through it.
	 *
	 * @param array<string, array<string, array<string, true>>> $locals
	 * @param array<string, array<string, array<string, true>>> $other
	 * @return array<string, array<string, array<string, true>>>
	 */
	private static function unlinkedApart(array $locals, array $other): array
	{
		foreach ($locals as $links => $variables) {
			if (strncmp($links, self::LINKS, strlen(self::LINKS)) !== 0) {
				continue;
			}

			$activation = substr($links, strlen(self::LINKS));
			foreach ($variables as $link => $target) {
				if (($other[$links][$link] ?? null) === $target) {
					continue;
				}

				$variable = substr($link, strlen(self::MUST));
				[$global, $name] = self::target($target);
				foreach (self::localsOf($locals[$global] ?? [], $name) as $local => $ids) {
					$locals[$activation][self::renamed($local, $name, $variable)] = $ids;
				}

				$locals[$global][$name] = ($locals[$global][$name] ?? []) + [ValueId::UNKNOWN => true];
				unset($locals[$links][$link]);
			}

			if ($locals[$links] === []) {
				unset($locals[$links]);
			}
		}

		return $locals;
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
