<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App;

final class Concrete extends AbstractBase
{

	public const NAME = 'concrete';

	/** @var int */
	protected $written;

	public function helper(): void
	{
		$this->written = 1;
	}

	public function run(): void
	{
	}

}
