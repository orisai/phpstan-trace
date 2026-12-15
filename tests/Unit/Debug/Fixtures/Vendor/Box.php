<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor;

final class Box
{

	private string $text = '';

	public function fill(): void
	{
	}

	public function skip(): void
	{
	}

	public function label(string $text): void
	{
		$this->text = $text;
	}

}
