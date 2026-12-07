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

abstract class AbstractOverridden extends DateTime
{

}

class AbstractOverridingChild extends AbstractOverridden
{

	public function add($interval): DateTime
	{
		return $this;
	}

}

abstract class AbstractKept extends DateTime
{

}

class AbstractKeptChild extends AbstractKept
{

}
