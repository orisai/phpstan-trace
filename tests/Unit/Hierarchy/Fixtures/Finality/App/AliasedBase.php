<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App;

class AliasedBase
{

	public function helper(): void
	{
	}

}

class_alias(AliasedBase::class, AliasName::class);
