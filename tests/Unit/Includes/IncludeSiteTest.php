<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Includes;

use OriPhpstan\Trace\Includes\IncludeSite;
use PhpParser\Node\Expr\Include_;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;

final class IncludeSiteTest extends BaseTestCase
{

	public function testASiteTellsItsKindAndWhereItRuns(): void
	{
		$site = new IncludeSite('/app/a.php', 3, 40, Include_::TYPE_REQUIRE_ONCE, true);
		self::assertSame(Include_::TYPE_REQUIRE_ONCE, $site->getType());
		self::assertTrue($site->isOnce());
		self::assertTrue($site->isTopLevel());

		$site = new IncludeSite('/app/a.php', 3, 40, Include_::TYPE_INCLUDE, false);
		self::assertFalse($site->isOnce());
		self::assertFalse($site->isTopLevel());
	}

}
