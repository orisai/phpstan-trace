<?php declare(strict_types = 1);

// Summarises the Gsx JSON dumps (argv[1..]) of one run.

$calls = [];
$nodes = [];
$bodies = [];
$built = [];
foreach (array_slice($argv, 1) as $file) {
	$data = json_decode(file_get_contents($file), true);
	foreach ($data['calls'] as $k => $v) {
		$calls[$k] = ($calls[$k] ?? 0) + $v;
	}

	foreach ($data['nodes'] as $k => $v) {
		$nodes[$k] = ($nodes[$k] ?? 0) + $v;
	}

	foreach ($data['bodies'] as $domain => $map) {
		foreach ($map as $key => [$walks, $paths, $size]) {
			$entry = $bodies[$domain][$key] ?? [0, 0, $size];
			$bodies[$domain][$key] = [$entry[0] + $walks, $entry[1] + $paths, $size];
		}
	}

	foreach ($data['built'] as $k => $v) {
		$built[$k] = ($built[$k] ?? 0) + $v;
	}
}

$vendor = static fn (string $key): bool => strpos($key, '/vendor/') !== false || strpos($key, '/lib/vendor') !== false
	|| strpos($key, '/models/') !== false;

echo "== core body walks per domain (body() calls / path entries / distinct bodies / node-visits = sum walks*size)\n";
$all = [];
$totals = [0, 0, 0];
foreach ($bodies as $domain => $map) {
	$w = $p = $nv = $fw = $fp = $fnv = 0;
	$fd = 0;
	foreach ($map as $key => [$walks, $paths, $size]) {
		$w += $walks;
		$p += $paths;
		$nv += $walks * $size;
		if (!$vendor($key)) {
			$fw += $walks;
			$fp += $paths;
			$fnv += $walks * $size;
			$fd++;
		}

		$all[$key][$domain] = $walks;
	}

	printf("%-28s walks %7d  paths %7d  bodies %5d  nodes %9d | first-party: walks %6d paths %6d bodies %5d nodes %8d\n", $domain, $w, $p, count($map), $nv, $fw, $fp, $fd, $fnv);
	$totals[0] += $w;
	$totals[1] += $p;
	$totals[2] += $nv;
}

printf("%-28s walks %7d  paths %7d  bodies %5d  nodes %9d\n", 'ALL', $totals[0], $totals[1], count($all), $totals[2]);

echo "\n== distinct bodies by number of domains walking them (first-party / all)\n";
$byCount = [];
foreach ($all as $key => $domains) {
	$c = count($domains);
	$byCount[$c][$vendor($key) ? 'vendor' : 'first'] = ($byCount[$c][$vendor($key) ? 'vendor' : 'first'] ?? 0) + 1;
	$byCount[$c]['walks'] = ($byCount[$c]['walks'] ?? 0) + array_sum($domains);
}

ksort($byCount);
foreach ($byCount as $c => $v) {
	printf("%d domains: first-party %5d vendor %5d walks %7d\n", $c, $v['first'] ?? 0, $v['vendor'] ?? 0, $v['walks']);
}

echo "\n== walks per distinct body (all domains): distribution\n";
$per = [];
foreach ($all as $key => $domains) {
	$per[] = array_sum($domains);
}

sort($per);
$n = count($per);
printf("bodies %d, walks %d, mean %.1f, median %d, p90 %d, max %d\n", $n, array_sum($per), array_sum($per) / max(1, $n), $per[intdiv($n, 2)] ?? 0, $per[(int) ($n * 0.9)] ?? 0, end($per));

echo "\n== summaries built: " . array_sum($built) . " builds of " . count($built) . " distinct (class:line:name) keys\n";

echo "\n== node visits by library syntax walks (caller => nodes)\n";
arsort($nodes);
$sum = 0;
foreach ($nodes as $k => $v) {
	$sum += $v;
	printf("%10d  %s\n", $v, $k);
}

printf("%10d  TOTAL\n", $sum);

echo "\n== calls\n";
ksort($calls);
foreach ($calls as $k => $v) {
	if (strncmp($k, 'finder:', 7) === 0 || strncmp($k, 'traverser:', 10) === 0 || strncmp($k, 'SyntaxMemo::compute:', 20) === 0) {
		continue;
	}

	printf("%8d  %s\n", $v, $k);
}

$memo = [];
foreach ($calls as $k => $v) {
	if (strncmp($k, 'SyntaxMemo::compute:', 20) === 0) {
		$memo[substr($k, 20)] = $v;
	}
}

echo "\n== SyntaxMemo computes by key\n";
foreach ($memo as $k => $v) {
	printf("%8d  %s\n", $v, $k);
}

echo "\n== finder/traverser calls by caller (top 40)\n";
$f = [];
foreach ($calls as $k => $v) {
	if (strncmp($k, 'finder:', 7) === 0 || strncmp($k, 'traverser:', 10) === 0) {
		$f[$k] = $v;
	}
}

arsort($f);
foreach (array_slice($f, 0, 40, true) as $k => $v) {
	printf("%8d  %s\n", $v, $k);
}
