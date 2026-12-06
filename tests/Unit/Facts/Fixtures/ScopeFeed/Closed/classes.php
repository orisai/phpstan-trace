<?php declare(strict_types = 1);

namespace ScopeFeedClosed;

use DateTime;

class Moment extends DateTime
{

}

class Overridden extends DateTime
{

}

class OverridingChild extends Overridden
{

	public function add($interval): DateTime
	{
		return $this;
	}

}

class Kept extends DateTime
{

}

class KeptChild extends Kept
{

}

final class Sealed extends DateTime
{

}
