<?php
// For each body: the walks of all domains vs the largest single domain's walks (a merged walk's lower bound).
$all = [];
foreach (array_slice($argv, 1) as $f) {
	foreach (json_decode(file_get_contents($f), true)['bodies'] as $d => $m) {
		foreach ($m as $k => [$w, $p, $s]) { $all[$k][$d] = [$w, $p, $s]; }
	}
}
$sum = $max = $nsum = $nmax = $psum = $pmax = 0; $multi = 0; $multiSum = 0; $multiMax = 0;
foreach ($all as $k => $ds) {
	$ws = array_column($ds, 0); $ps = array_column($ds, 1); $s = array_values($ds)[0][2];
	$sum += array_sum($ws); $max += max($ws); $psum += array_sum($ps); $pmax += max($ps);
	$nsum += array_sum($ws) * $s; $nmax += max($ws) * $s;
	if (count($ds) > 1) { $multi++; $multiSum += array_sum($ws); $multiMax += max($ws); }
}
printf("bodies %d; walks all %d, max-domain %d (saving %.1f%%); paths all %d, max-domain %d (%.1f%%); node-visits all %d, max-domain %d (%.1f%%)\n", count($all), $sum, $max, 100*($sum-$max)/$sum, $psum, $pmax, 100*($psum-$pmax)/$psum, $nsum, $nmax, 100*($nsum-$nmax)/$nsum);
printf("multi-domain bodies %d: walks %d -> %d\n", $multi, $multiSum, $multiMax);
// distinct (body) count: one walk per body per domain
$distinctPerDomain = 0; foreach ($all as $ds) { $distinctPerDomain += count($ds); }
printf("body-domain pairs %d; distinct bodies %d\n", $distinctPerDomain, count($all));
