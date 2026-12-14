<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Compose\DomainState;
use OriPhpstan\Trace\Compose\PartitionedState;
use function implode;

/** Marks keeping paths of different marks apart. */
final class PartitionedMarkState extends MarkState implements PartitionedState
{

	public function partition(): string
	{
		$parts = [];
		foreach ($this->getMarks() as $mark => $certainty) {
			$parts[] = $mark . ':' . $certainty;
		}

		return implode(',', $parts);
	}

	public function joinedApart(DomainState $other, string $reason): DomainState
	{
		return $this->joinedWith($other, $reason);
	}

}
