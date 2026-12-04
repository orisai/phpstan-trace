<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Support;

use OriPhpstan\Trace\Support\PackageType;
use Tests\OriPhpstan\Trace\Toolkit\BaseTestCase;

final class PackageTypeTest extends BaseTestCase
{

	public function testAClosedProjectIsAProjectAndAnOpenOneALibrary(): void
	{
		self::assertSame(PackageType::PROJECT, (new PackageType('closed'))->get());
		self::assertSame(PackageType::LIBRARY, (new PackageType('open'))->get());
	}

}
