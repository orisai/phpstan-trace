<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor;

final class Box
{

	/** @var list<callable(): void> */
	public array $onFill = [];

	/** @var list<string> */
	public array $items = [];

	private string $text = '';

	public function fill(): self
	{
		return $this;
	}

	public function skip(): void
	{
	}

	public function label(string $text): void
	{
		$this->text = $text;
	}

	public function leak(bool $twice): void
	{
		if ($twice) {
			unreadVendorFunction($this);
		}
	}

	/**
	 * @return list<string>
	 */
	public function list(): array
	{
		return $this->items;
	}

	/**
	 * @param list<mixed> $arguments
	 */
	public function __call(string $name, array $arguments): void
	{
	}

	/**
	 * @return mixed
	 */
	public function __get(string $name)
	{
		return $this->text;
	}

	public function shelve(): void
	{
	}

}
