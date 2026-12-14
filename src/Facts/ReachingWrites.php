<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

use function count;

/**
 * The writes of a variable that may be the last before a point, in the order of the body's effects (the undefined entry
 * first); partial when something the body does not name may change the variable.
 */
final class ReachingWrites
{

	/** @var list<ReachingWrite> */
	private array $writes;

	/** @var list<Reason> */
	private array $partial;

	/**
	 * @param list<ReachingWrite> $writes
	 * @param list<Reason> $partial
	 */
	public function __construct(array $writes, array $partial)
	{
		$this->writes = $writes;
		$this->partial = $partial;
	}

	/**
	 * @return list<ReachingWrite>
	 */
	public function getWrites(): array
	{
		return $this->writes;
	}

	/**
	 * @return list<VariableEffect>
	 */
	public function getEffects(): array
	{
		$effects = [];
		foreach ($this->writes as $write) {
			$effect = $write->getEffect();
			if ($effect !== null) {
				$effects[] = $effect;
			}
		}

		return $effects;
	}

	/**
	 * @return int NEVER when the variable is defined on every path, CERTAIN when on none, POSSIBLE otherwise (unset()
	 *     undefines)
	 */
	public function getUndefined(): int
	{
		$undefined = Tier::NEVER;
		foreach ($this->writes as $write) {
			$effect = $write->getEffect();
			if (
				$write->isUndefined()
				|| ($effect !== null && $effect->getKind() === VariableEffect::UNSET && $effect->getName() !== null)
			) {
				$undefined = count($this->writes) === 1 && $this->partial === [] ? Tier::CERTAIN : Tier::POSSIBLE;
			}
		}

		return $undefined;
	}

	/**
	 * @return list<Reason> why other writes may reach too: a reference bound to the variable (`=&`, `global`, `static`,
	 *     a by-reference parameter, `foreach` by reference, a closure's `use (&$x)`) or a `goto`
	 */
	public function getPartial(): array
	{
		return $this->partial;
	}

}
