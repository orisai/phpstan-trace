<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy;

use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use PHPUnit\Framework\TestCase;
use Tests\OriPhpstan\Trace\Toolkit\FileSystem;
use Tests\OriPhpstan\Trace\Toolkit\TempDirectory;

final class HierarchyFactsStoreTest extends TestCase
{

	public function testTheFactsAreNotHeldAfterTheyWereWritten(): void
	{
		$directory = TempDirectory::path('hierarchy-facts');
		try {
			$store = new HierarchyFactsStore($directory);
			$facts = $store->factsOf(__FILE__);
			self::assertSame(1, $store->tokenisedFiles());

			$store->flush();
			self::assertSame($facts, $store->factsOf(__FILE__));
			self::assertSame(1, $store->tokenisedFiles(), 'read from the store');

			$store->flush();
			FileSystem::delete($directory);
			self::assertSame($facts, $store->factsOf(__FILE__));
			self::assertSame(2, $store->tokenisedFiles(), 'nothing is held besides the store');
		} finally {
			FileSystem::delete($directory);
		}
	}

}
