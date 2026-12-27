<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures;

final class ComposerProduct
{

	public ?self $previous = null;

	public function __construct()
	{
		mark('productConstructed');
	}

	public function next(object $handed): self
	{
		$next = new ComposerProduct();
		$next->previous = $this;

		return $next;
	}

	public function replaces(?object &$handed): void
	{
		$handed = null;
	}

}
