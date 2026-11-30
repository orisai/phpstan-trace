<?php declare(strict_types = 1);

namespace ScopeFeedPass;

function pass(bool $c): void
{
	$x = 1;
	if (true) {
		$x = 2;
	}

	$f = function () use ($c): void {
		if (false) {
			$y = 1;
		}
	};
	echo $x;
}
