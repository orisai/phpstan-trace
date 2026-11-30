<?php declare(strict_types = 1);

// Groups the node visits of a report (argv[1] = Gsx JSON files glob joined) into the study's categories.

$nodes = [];
foreach (array_slice($argv, 2) as $file) {
	foreach (json_decode(file_get_contents($file), true)['nodes'] as $k => $v) {
		$nodes[$k] = ($nodes[$k] ?? 0) + $v;
	}
}

$analysed = (int) $argv[1];
$groups = [
	'core: summary and file index, once per parsed body/file' => '~Trace\\\\(Summary\\\\(SummaryBuilder|MethodSummaries|ScopeAccess)|Ir\\\\(Leaf|CallableCreation)|Compose\\\\ArrayLocals|Facts\\\\VariableEffectsBuilder)~',
	'core: syntax re-derived per question inside the walk' => '~Trace\\\\(Dispatch\\\\DeclaredClasses|Compose\\\\Composer)::~',
	'domain: per-file indexes (read-ahead, registration, adds, appends, DI, senders)' => '~(Forms\\\\Index\\\\|Component\\\\Adds\\\\ComponentAddExtractor|EventAppendIndex|ContainerUsageExtractor|HandlerSenders|EventSenders|ContainerModel::fileClasses|ModelledMembers::replaced|RenderFactsAssembler)~',
	'domain: per-body / per-read syntax walks' => '~.~',
];
$sum = [];
$members = [];
foreach ($nodes as $k => $v) {
	if ($k === 'ScopeValueTyper::processStmtNodesInternal') {
		$g = 'PHPStan inference re-run by ScopeValueTyper';
	} else {
		foreach ($groups as $g => $re) {
			if (preg_match($re, $k) === 1) {
				break;
			}
		}
	}

	$sum[$g] = ($sum[$g] ?? 0) + $v;
	$members[$g][$k] = $v;
}

$total = 0;
foreach ($sum as $g => $v) {
	$total += $v;
	printf("%10d  %5.2f passes  %s (%d mechanisms)\n", $v, $v / $analysed, $g, count($members[$g]));
}

printf("%10d  %5.2f passes  TOTAL library syntax walks\n", $total, $total / $analysed);
foreach ($members as $g => $m) {
	arsort($m);
	echo "\n-- $g\n";
	foreach ($m as $k => $v) {
		printf("%10d  %s\n", $v, $k);
	}
}
