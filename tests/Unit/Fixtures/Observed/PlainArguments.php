<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Observed;

use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;

final class PlainArguments
{

	private Traced $helper;

	public function __construct(Traced $helper)
	{
		$this->helper = $helper;
	}

	public function one(int $number): void
	{
		$this->helper->take($number);
	}

	public function three(int $number): void
	{
		$this->helper->take($number, 'text', [$number]);
	}

	public function callable(): void
	{
		$this->helper->take([$this, 'one']);
	}

}
