<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug;

use OriPhpstan\Trace\Compose\ConvergingState;
use OriPhpstan\Trace\Compose\DomainState;
use function array_unique;
use function array_diff;
use function array_values;
use function assert;

final class BoxState implements ConvergingState
{

	/** @var array<string, list<string>> */
	private array $open;

	/**
	 * @param array<string, list<string>> $open
	 */
	public function __construct(array $open = [])
	{
		$this->open = $open;
	}

	/**
	 * @param array<string, true> $ids
	 */
	public function withOpen(array $ids, string $reason): self
	{
		$open = $this->open;
		foreach ($ids as $id => $_) {
			$open[$id][] = $reason;
			$open[$id] = array_values(array_unique($open[$id]));
		}

		return new self($open);
	}

	/**
	 * @return array<string, list<string>>
	 */
	public function getOpen(): array
	{
		return $this->open;
	}

	public function covers(DomainState $other): bool
	{
		assert($other instanceof self);
		foreach ($other->open as $id => $reasons) {
			if (array_diff($reasons, $this->open[$id] ?? []) !== []) {
				return false;
			}
		}

		return true;
	}

	public function joinedWith(DomainState $other, string $reason): DomainState
	{
		assert($other instanceof self);
		$open = $this->open;
		foreach ($other->open as $id => $reasons) {
			$open[$id] = array_values(array_unique([...$open[$id] ?? [], ...$reasons]));
		}

		return new self($open);
	}

}
