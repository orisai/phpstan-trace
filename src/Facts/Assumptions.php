<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use LogicException;
use PhpParser\Node;
use function get_class;
use function ksort;
use function md5;
use function spl_object_id;
use function sprintf;

/**
 * What a consumer knows a call, include or eval of a body does to a variable and the core cannot: it CERTAINLY writes
 * it (on every path of the operation), POSSIBLY writes it, or does NEVER. An assumption replaces the core's own effects
 * of that operation on that variable (an include's may-write of every variable, a by-reference argument's may-write) in
 * the answers asked with it. Immutable; the answers are memoised per assumptions object, so one object asked many
 * questions computes each variable once. Held by the answers of one body; its nodes must be that body's.
 */
final class Assumptions
{

	/** @var array<int, array{Node, array<string, int>}> */
	private array $operations = [];

	/** @var array<int, array{Node, CallEffect}> */
	private array $calls = [];

	/** @var array<string, string> */
	private array $fingerprints = [];

	private ?CatchResolver $catches = null;

	private ?string $digest = null;

	private function __construct()
	{
	}

	public static function none(): self
	{
		return new self();
	}

	/**
	 * The same assumptions and another: the operation (a call, `new`, an include or an eval of the body) writes the
	 * variable certainly, possibly or never.
	 */
	public function with(Node $operation, string $name, int $tier): self
	{
		if ($tier !== Tier::CERTAIN && $tier !== Tier::POSSIBLE && $tier !== Tier::NEVER) {
			throw new LogicException(sprintf('Unknown tier %d.', $tier));
		}

		$copy = clone $this;
		$copy->digest = null;
		$id = spl_object_id($operation);
		$copy->operations[$id] ??= [$operation, []];
		$copy->operations[$id][1][$name] = $tier;

		return $copy;
	}

	/**
	 * The same assumptions and what a call (a call, `new` or a clone of the body) does to objects, for the identity
	 * facts (VariableEffects::objects()); it replaces the core's defaults for the call.
	 */
	public function withCall(Node $call, CallEffect $effect): self
	{
		$copy = clone $this;
		$copy->digest = null;
		$copy->calls[spl_object_id($call)] = [$call, $effect];

		return $copy;
	}

	/** The same assumptions and what the domain's call effects say of each call of the body (asked once per call). */
	public function withCallEffects(VariableEffects $body, CallEffects $source): self
	{
		$copy = clone $this;
		$copy->digest = null;
		$copy->fingerprints[get_class($source)] = $source->fingerprint();
		foreach ($body->calls() as $call) {
			$effect = $source->effectOf($call, $body);
			if ($effect !== null) {
				$copy->calls[spl_object_id($call->getNode())] = [$call->getNode(), $effect];
			}
		}

		return $copy;
	}

	/**
	 * The same assumptions and how surely a catch takes the classes an operation stated with CallEffect::throwing()
	 * throws (by default the core compares names; at the scope tier PHPStan's classes decide).
	 */
	public function withCatches(CatchResolver $resolver): self
	{
		$copy = clone $this;
		$copy->digest = null;
		$copy->catches = $resolver;

		return $copy;
	}

	public function catchResolver(): ?CatchResolver
	{
		return $this->catches;
	}

	public function callEffectAt(Node $call): ?CallEffect
	{
		$known = $this->calls[spl_object_id($call)] ?? null;

		return $known !== null && $known[0] === $call ? $known[1] : null;
	}

	/**
	 * @return list<Node>
	 */
	public function calls(): array
	{
		$nodes = [];
		foreach ($this->calls as [$node]) {
			$nodes[] = $node;
		}

		return $nodes;
	}

	/** How surely the operation writes the variable by assumption, null when nothing is assumed. */
	public function tierAt(Node $operation, string $name): ?int
	{
		$known = $this->operations[spl_object_id($operation)] ?? null;

		return $known !== null && $known[0] === $operation ? $known[1][$name] ?? null : null;
	}

	public function isEmpty(): bool
	{
		return $this->operations === [] && $this->calls === [] && $this->catches === null;
	}

	/**
	 * @return list<Node>
	 */
	public function operations(): array
	{
		$nodes = [];
		foreach ($this->operations as [$node]) {
			$nodes[] = $node;
		}

		return $nodes;
	}

	/**
	 * What was assumed, by the operations' positions in their file: part of the key of anything stored from answers
	 * asked with these assumptions.
	 */
	public function digest(): string
	{
		if ($this->digest !== null) {
			return $this->digest;
		}

		$parts = [];
		foreach ($this->operations as [$node, $names]) {
			ksort($names);
			foreach ($names as $name => $tier) {
				$key = sprintf(
					'%s:%d:%d:%s',
					$node->getType(),
					$node->getStartFilePos(),
					$node->getEndFilePos(),
					$name,
				);
				$parts[$key] = $tier;
			}
		}

		foreach ($this->calls as [$node, $effect]) {
			$parts[sprintf('call %s:%d:%d', $node->getType(), $node->getStartFilePos(), $node->getEndFilePos())]
				= $effect->key();
		}

		foreach ($this->fingerprints as $class => $fingerprint) {
			$parts['effects ' . $class] = $fingerprint;
		}

		if ($this->catches !== null) {
			$parts['catches ' . get_class($this->catches)] = $this->catches->fingerprint();
		}

		ksort($parts);
		$text = '';
		foreach ($parts as $key => $tier) {
			$text .= $key . '=' . $tier . "\n";
		}

		return $this->digest = md5($text);
	}

}
