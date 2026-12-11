<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use LogicException;

final class PresenceTests
{

	public function issetOfAnElement(): void
	{
		$holder = new MagicHolder(new Traced());
		$set = isset($holder['k']);
	}

	public function emptyOfAnElement(): void
	{
		$holder = new MagicHolder(new Traced());
		$empty = empty($holder['k']);
	}

	public function coalescedElement(): void
	{
		$holder = new MagicHolder(new Traced());
		$value = $holder['k'] ?? $this->fellThrough();
	}

	public function coalesceAssignedElement(): void
	{
		$holder = new MagicHolder(new Traced());
		$holder['k'] ??= 1;
	}

	public function issetOfAProperty(): void
	{
		$holder = new MagicHolder(new Traced());
		$set = isset($holder->p);
	}

	public function emptyOfAProperty(): void
	{
		$holder = new MagicHolder(new Traced());
		$empty = empty($holder->p);
	}

	public function coalescedProperty(): void
	{
		$holder = new MagicHolder(new Traced());
		$value = $holder->p ?? $this->fellThrough();
	}

	public function unsetProperty(): void
	{
		$holder = new MagicHolder(new Traced());
		unset($holder->p);
	}

	public function issetOfTwo(): void
	{
		$holder = new MagicHolder(new Traced());
		$set = isset($holder['k'], $holder->p);
	}

	public function coalescedAfterASetTest(): void
	{
		$known = new MagicHolder(new Traced());
		if (!isset($known['a'])) {
			throw new LogicException();
		}

		$value = $known['a'] ?? $this->fellThrough();
	}

	public function coalescedAfterAnUnsetTest(): void
	{
		$known = new MagicHolder(new Traced());
		if (isset($known['a'])) {
			throw new LogicException();
		}

		$value = $known['a'] ?? $this->fellThrough();
	}

	private function fellThrough(): void
	{
		mark('fell');
	}

}
