<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts\Fixtures\Catches;

use LogicException;
use RuntimeException;

interface Marker
{

}

interface Other
{

}

class Base extends LogicException
{

}

class Child extends Base implements Marker
{

}

final class Sealed extends RuntimeException
{

}

final class SealedMarked extends RuntimeException implements Marker
{

}

abstract class Abstracted extends LogicException
{

}

class Concrete extends Abstracted
{

}
