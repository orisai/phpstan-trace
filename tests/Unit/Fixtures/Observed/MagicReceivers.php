<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Observed;

use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\MagicHolder;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness\Traced;

final class MagicReceivers
{

	public function carried(bool $again, MagicHolder $other): void
	{
		$held = new MagicHolder(new Traced());
		while ($again) {
			$held['x'];
			$held = $other;
		}
	}

}
