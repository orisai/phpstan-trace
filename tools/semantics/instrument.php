<?php declare(strict_types = 1);

// Instruments a scratch copy of phpstan-nette (argv[1], extracted by git archive, with a copied vendor whose
// orisai/phpstan-trace/src is this repository's) for the counts of docs/internals/general-semantics.md section 4.
// Then: phpstan-nette's tools/profiling/generate.php <app> <lib> 30 50 15 30 300, a config including the app's
// phpstan.neon with orisai.trace.buildWorkers: 1, and tools/profiling/run.sh with GSX_OUT=<prefix> and
// --autoload-file=tools/semantics/gsx/autoload.php; report.php, groups.php <analysed nodes> and merge-bound.php read
// the <prefix>.<pid>.json dumps, count-nodes.php <phpstan.phar> <dirs> gives the analysed nodes. Never on a working tree.

$lib = rtrim($argv[1], '/');
$trace = $lib . '/vendor/orisai/phpstan-trace/src';
$nette = $lib . '/src';

function edit(string $file, callable $change): void
{
	$code = file_get_contents($file);
	$new = $change($code);
	if ($new === $code) {
		fwrite(STDERR, "unchanged: $file\n");
		exit(1);
	}

	file_put_contents($file, $new);
}

function atStart(string $file, string $function, string $insert): void
{
	edit($file, static function (string $code) use ($function, $insert, $file): string {
		$at = strpos($code, 'function ' . $function . '(');
		if ($at === false) {
			fwrite(STDERR, "no function $function in $file\n");
			exit(1);
		}

		$brace = strpos($code, "\n\t{\n", $at);

		return substr($code, 0, $brace + 4) . "\t\t" . $insert . "\n" . substr($code, $brace + 4);
	});
}

function replaceOnce(string $file, string $search, string $replace): void
{
	edit($file, static function (string $code) use ($search, $replace, $file): string {
		if (substr_count($code, $search) !== 1) {
			fwrite(STDERR, "not exactly one '$search' in $file\n");
			exit(1);
		}

		return str_replace($search, $replace, $code);
	});
}

$files = [];
foreach ([$nette, $trace] as $root) {
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
		if ($f->getExtension() === 'php') {
			$files[] = $f->getPathname();
		}
	}
}

$finders = 0;
foreach ($files as $file) {
	$code = file_get_contents($file);
	$new = str_replace(['new NodeFinder()', 'new NodeTraverser('], ['new \GsxNodeFinder()', 'new \GsxNodeTraverser('], $code);
	if ($new !== $code) {
		$finders += substr_count($code, 'new NodeFinder()') + substr_count($code, 'new NodeTraverser(');
		file_put_contents($file, $new);
	}
}

fwrite(STDERR, "finder/traverser sites: $finders\n");

// Hand-written recursive walkers: one call per node visited (approximately).
$walkers = [
	"$nette/Component/Tracing/StatementMentions.php" => 'children',
	"$nette/Component/Adds/UntypedScope.php" => 'reaches',
	"$nette/Component/Adds/FunctionReturns.php" => 'collect',
	"$nette/Component/Adds/ComponentAddExtractor.php" => ['visit', 'bodyEvidence', 'pushChildren'],
	"$nette/Component/Tracing/AttachmentTracer.php" => 'calls',
	"$nette/Component/Tracing/Events/EventAppendIndex.php" => 'bodyNodes',
	"$nette/Latte/Bridge/TemplateProperties/FileUses.php" => 'children',
	"$nette/Latte/Bridge/Tracing/TemplateEffects.php" => 'nestedRenders',
	"$trace/Ir/Leaf.php" => 'collect',
	"$trace/Summary/SummaryBuilder.php" => 'calls',
	"$trace/Compose/ArrayLocals.php" => 'walk',
	"$trace/Summary/MethodSummaries.php" => 'collectFunctions',
	"$trace/Ir/CallableCreation.php" => 'collect',
];
if (is_file("$trace/Facts/VariableEffectsBuilder.php")) {
	$walkers["$trace/Facts/VariableEffectsBuilder.php"] = ['walk', 'chain'];
	if (str_contains((string) file_get_contents("$trace/Facts/VariableEffectsBuilder.php"), 'function readChain(')) {
		$walkers["$trace/Facts/VariableEffectsBuilder.php"][] = 'readChain';
	}
}

foreach ($walkers as $file => $functions) {
	foreach ((array) $functions as $function) {
		atStart($file, $function, '\Gsx::walk(__METHOD__);');
	}
}

// Entry points (calls).
$entries = [
	"$nette/Forms/Rule/ReadPoint.php" => ['addedBefore', 'readBefore', 'aliasOf'],
	"$nette/Forms/Inference/SyntaxMemo.php" => ['of'],
	"$nette/Forms/Inference/VisibleAdds.php" => ['typeOf'],
	"$nette/Forms/Inference/EventContextLocator.php" => ['enclosingEventName', 'enclosingEventRegistration', 'innermostClosure', 'isInClosure', 'isInRuleCallback'],
	"$nette/Latte/Bridge/TemplateProperties/FileUses.php" => ['of'],
	"$nette/Component/Adds/ComponentAddExtractor.php" => ['extract'],
	"$nette/Component/Tracing/Events/EventAppendIndex.php" => ['factsOf'],
	"$nette/Component/Tracing/StatementMentions.php" => ['of'],
	"$nette/NetteTracing/SignalWiring.php" => ['collect'],
	"$trace/Parse/SharedRichParser.php" => ['parse'],
	"$trace/Summary/MethodSummaries.php" => ['parse'],
	"$trace/Compose/Composer.php" => ['invokeFunction', 'invokeScript', 'invokeNamed', 'invokeWith', 'invokeBound', 'invoke', 'fireEvent'],
];
// The control flow's queries (reaching writes per variable) walk no syntax: counted as calls.
if (is_file("$trace/Facts/ControlFlow.php")) {
	$entries["$trace/Facts/ControlFlow.php"] = ['in', 'reach'];
}

// The scope tier: what a consumer's walk feeds (per node handed, per call, condition, loop and write-back fed; the
// conditions' values asked of the scope) and the scoped flows built.
if (is_file("$trace/Facts/ScopeFeed.php")) {
	$entries["$trace/Facts/ScopeFeed.php"] = ['feed', 'call', 'decision'];
	$entries["$trace/Facts/ScopeFacts.php"] = ['feedCall', 'feedCondition', 'feedLoop', 'feedWriteBack', 'complete', 'flow'];
	$entries["$trace/Facts/VariableEffects.php"] = ['scopedFlow'];
}

// The identity facts (step 6): one build per body and assumptions, the expressions it evaluates counted as calls (no
// query evaluates syntax); the constant-expression closures listed and the statement lists recorded by the effects pass;
// the scope passes run.
if (is_file("$trace/Facts/ObjectFlow.php")) {
	$entries["$trace/Facts/ObjectFlow.php"] = ['build', 'evaluate', 'unknownCode'];
	$entries["$trace/Facts/ObjectFacts.php"] = ['identitiesAt', 'mayAlias', 'mustAlias', 'modifiedBetween', 'modificationsOf', 'escapes'];
	$entries["$trace/Facts/VariableEffectsBuilder.php"] = ['constantClosures', 'enterStatement'];
	$entries["$trace/Facts/ScopePass.php"] = ['run'];
}

foreach ($entries as $file => $functions) {
	foreach ($functions as $function) {
		atStart($file, $function, '\Gsx::call(__METHOD__);');
	}
}

// BodyNodes::find() serves many callers: attribute its node visits to the caller of find().
replaceOnce("$trace/Summary/BodyNodes.php", "\t\t\$found = [];\n\t\tself::collect(\$nodes, \$filter, \$found, \$ownBody);\n", "\t\t\$found = [];\n\t\t\$saved = \\Gsx::\$cur;\n\t\t\\Gsx::\$cur = \\Gsx::caller([self::class]);\n\t\t\\Gsx::call('bodynodes:' . \\Gsx::\$cur);\n\t\tself::collect(\$nodes, \$filter, \$found, \$ownBody);\n\t\t\\Gsx::\$cur = \$saved;\n");
replaceOnce("$trace/Summary/BodyNodes.php", "\t\t\tif (\$filter(\$node)) {\n", "\t\t\t\\Gsx::walk(\\Gsx::\$cur);\n\t\t\tif (\$filter(\$node)) {\n");
replaceOnce("$trace/Compose/Composer.php", "\t\t\$this->bodyEntries++;\n", "\t\t\$this->bodyEntries++;\n\t\t\\Gsx::body(\$this->hooks, \$frame, count(\$states));\n");
replaceOnce("$trace/Summary/MethodSummaries.php", '??= SummaryBuilder::build($node);', '??= (static function ($n) { \Gsx::built($n); return SummaryBuilder::build($n); })($node);');
replaceOnce("$trace/Summary/MethodSummaries.php", '??= $collector->collect($this->of($node));', '??= (static function () use ($collector) { \Gsx::call(\'collected:\' . $collector->id()); })() ?? $collector->collect($this->of($node));');
replaceOnce("$trace/Support/OpenQuestions.php", "\t\t\$this->computations[\$kind] = (\$this->computations[\$kind] ?? 0) + 1;\n", "\t\t\$this->computations[\$kind] = (\$this->computations[\$kind] ?? 0) + 1;\n\t\t\\Gsx::call('computing:' . \$kind);\n");
replaceOnce("$nette/Latte/Bridge/Tracing/ScopeValueTyper.php", "\t\t\t\t\t\$dependencies = \$this->nodeScopeResolver->processStmtNodesInternal(\n", "\t\t\t\t\t\\Gsx::walk('ScopeValueTyper::processStmtNodesInternal', \\Gsx::size([\$top]));\n\t\t\t\t\t\$dependencies = \$this->nodeScopeResolver->processStmtNodesInternal(\n");
replaceOnce("$nette/Forms/Inference/SyntaxMemo.php", "\t\t\$value = \$compute();\n", "\t\t\\Gsx::call('SyntaxMemo::compute:' . \$key);\n\t\t\$value = \$compute();\n");

fwrite(STDERR, "done\n");
