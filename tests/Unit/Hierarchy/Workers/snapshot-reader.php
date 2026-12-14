<?php declare(strict_types = 1);

use OriPhpstan\Trace\Hierarchy\ClassHierarchy;
use OriPhpstan\Trace\Hierarchy\HierarchyFactsStore;
use OriPhpstan\Trace\Hierarchy\ScannedFiles;
use OriPhpstan\Trace\Support\PackageType;
use OriPhpstan\Trace\Support\ProjectInstalledVersions;
use OriPhpstan\Trace\Support\TestCode;
use Tests\OriPhpstan\Trace\Toolkit\ScanExcluders;

$directory = (string) getenv('ORISAI_TRACE_READER_DIRECTORY');
$hierarchy = new ClassHierarchy(
	new ScannedFiles([$directory . '/src'], ScanExcluders::of()),
	new HierarchyFactsStore(),
	new TestCode(
		null,
		[$directory . '/tests'],
		new PackageType('closed'),
		ProjectInstalledVersions::fromRawData([], 'none'),
		$directory,
	),
);

echo json_encode($hierarchy->stats());
