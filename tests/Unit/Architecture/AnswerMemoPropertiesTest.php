<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function array_fill_keys;
use function dirname;
use function file_get_contents;
use function ksort;
use function preg_match_all;
use function str_replace;
use function strlen;
use function substr;

/**
 * Every empty-initialised private array property of the core, listed with why it is no memo of an answer (those go
 * through Support\QuestionMemo) or how it keeps the questions' rules; a property added or removed fails until listed.
 */
final class AnswerMemoPropertiesTest extends TestCase
{

	private const PER_TRACE = 'per trace: the object lives for one trace, fire or file walk and is dropped with it';

	private const PER_BODY = 'per body: built in the one pass over a body and released with its syntax tree';

	private const BOOKKEEPING = "the open questions' own bookkeeping";

	private const INPUT_ONLY = 'input-only: parse, reflection or file facts, no answer of a question (audit of 2026-11-29)';

	public function testEveryArrayPropertyOfTheCoreIsDecided(): void
	{
		$root = dirname(__DIR__, 3) . '/src';
		$found = [];
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
		);
		foreach ($files as $file) {
			if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
				continue;
			}

			$path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
			preg_match_all(
				'~^\s*private (?:static )?array \$(\w+) = \[\];~m',
				(string) file_get_contents($file->getPathname()),
				$matches,
			);
			foreach ($matches[1] as $property) {
				$found[$path][] = $property;
			}
		}

		$listed = [];
		foreach (self::decided() as $path => $properties) {
			foreach ($properties as $property => $reason) {
				self::assertNotSame('', $reason);
				$listed[$path][] = $property;
			}
		}

		ksort($found);
		ksort($listed);
		self::assertSame($listed, $found);
	}

	/**
	 * @return array<string, array<string, string>>
	 */
	private static function decided(): array
	{
		return [
			'Compose/CallableComposition.php' => array_fill_keys(
				[
					'callables',
					'createdByCall',
					'synthesized',
					'appliedArguments',
					'assignedOnce',
					'storeSites',
					'createdBefore',
					'capturedByValue',
					'invoking',
				],
				self::PER_TRACE,
			),
			'Compose/CallableTarget.php' => ['applied' => self::PER_TRACE],
			'Compose/Composer.php' => array_fill_keys(
				[
					'stack',
					'vendorStack',
					'entered',
					'called',
					'readFiles',
					'live',
					'callbacks',
					'callbackCalls',
					'neverReturning',
					'environments',
					'catching',
					'hookCalls',
					'iterated',
					'includeReaches',
					'magicAccesses',
					'hookMethods',
					'driven',
					'valueDependencies',
					'implementations',
					'joinedCalls',
				],
				self::PER_TRACE,
			),
			'Compose/Flow.php' => array_fill_keys(['buckets', 'partitions'], self::PER_TRACE),
			'Compose/Frame.php' => ['boundLocals' => self::PER_TRACE],
			'Compose/FrameWrites.php' => array_fill_keys(
				['bodies', 'creations', 'writes', 'shared', 'held', 'assigned'],
				self::PER_TRACE,
			),
			'Compose/PathState.php' => ['localsKeys' => self::PER_TRACE],
			'Debug/RecordedHooks.php' => ['replaced' => self::PER_TRACE],
			'Debug/TraceRecording.php' => array_fill_keys(
				['events', 'origins', 'ownIds', 'resolutions', 'refusals', 'targetMethods', 'ownTargets', 'entered', 'isTarget', 'dumps'],
				self::PER_TRACE,
			),
			'Dispatch/CalleeDeclarations.php' => array_fill_keys(
				['functions', 'never', 'boundThis', 'invoked'],
				self::INPUT_ONLY,
			),
			'Dispatch/DeclarationMemo.php' => array_fill_keys(['entries', 'listOf'], self::INPUT_ONLY),
			'Dispatch/DeclaredClasses.php' => array_fill_keys(
				['readFiles', 'assigned', 'typedFiles'],
				self::PER_TRACE,
			),
			'Facts/Assumptions.php' => array_fill_keys(
				['operations', 'calls', 'fingerprints'],
				'an immutable value a consumer builds, no memo',
			),
			'Facts/BlockJoins.php' => array_fill_keys(
				['numbers', 'sizes', 'order', 'sources', 'frontier'],
				self::PER_BODY,
			),
			'Facts/CallEffect.php' => array_fill_keys(
				['arguments', 'callables'],
				'an immutable value a domain or the scope feed builds, no memo',
			),
			'Facts/ControlFlow.php' => array_fill_keys(
				[
					'reaching',
					'answers',
					'assumed',
					'ends',
					'endTargets',
					'droppedThrows',
					'throwsAtStart',
					'defining',
					'copies',
					'copyLoops',
					'copyMaps',
				],
				self::PER_BODY,
			),
			'Facts/NodeScopeWalk.php' => [
				'classes' => 'per walk: the classes the last walk of the one body depended on, read by its caller right after it',
			],
			'Facts/ObjectFlow.php' => array_fill_keys(
				['calls', 'sites', 'meta', 'stops', 'before', 'events', 'sources', 'discarded', 'made', 'created'],
				'per build: one pass over one body\'s flow, kept by the ObjectFacts it returns (released with the syntax tree)',
			),
			'Facts/ScopeFacts.php' => array_fill_keys(
				[
					'calls',
					'conditions',
					'loops',
					'writeBacks',
					'writeBackNodes',
					'completed',
					'dependencies',
					'flows',
					'clones',
					'objects',
				],
				'per body: what a PHPStan walk fed for the body, joined order-independently, released with its syntax tree',
			) + [
				'contexts' => 'per body: what the walks in one class using a trait fed for its method, joined'
					. ' order-independently, released with its syntax tree',
			],
			'Facts/ScopeFeed.php' => ['extensions' => self::INPUT_ONLY],
			'Facts/Structure.php' => ['chains' => self::PER_BODY],
			'Facts/VariableEffects.php' => [
				'objects' => 'per body: the identity facts per assumptions object, keyed by identity and released with the syntax tree',
				'terminatedFlows' => 'per body: the flow per assumptions object stating terminating operations, keyed by'
					. ' identity and released with the syntax tree',
			],
			'Facts/VariableEffectsBuilder.php' => array_fill_keys(
				[
					'effects',
					'points',
					'pointsByNode',
					'ranges',
					'closures',
					'annotations',
					'docs',
					'globals',
					'declarations',
					'calls',
					'throws',
					'handlers',
					'entries',
					'exits',
					'happens',
					'definite',
					'operations',
					'operationOrder',
					'arguments',
					'conditions',
					'loopRegions',
					'held',
					'tries',
					'tryRegions',
					'operationTries',
					'loops',
					'stops',
					'chains',
					'statements',
					'statementStack',
					'statementOf',
					'listsOf',
				],
				self::PER_BODY,
			),
			'Hierarchy/ClassHierarchy.php' => array_fill_keys(['answers', 'traitMembers'], self::INPUT_ONLY),
			'Hierarchy/DeclarationScanner.php' => array_fill_keys(
				['uses', 'classes', 'bodies', 'open', 'aliases', 'doubles', 'unknownDoubles'],
				'per file: the scanner object lives for the token scan of one file',
			),
			'Hierarchy/Finality.php' => ['aliasKeys' => 'a value dependency key per class name, a function of the name alone'],
			'Hierarchy/HierarchyFactsStore.php' => ['computed' => self::INPUT_ONLY],
			'Includes/IncludeResolvers.php' => ['answers' => self::INPUT_ONLY],
			'Parse/LivingTrees.php' => array_fill_keys(['trees', 'owners'], self::INPUT_ONLY),
			'Parse/SharedRichParser.php' => array_fill_keys(
				['retained', 'recent', 'bytes'],
				self::INPUT_ONLY,
			),
			'Summary/MethodSummaries.php' => array_fill_keys(
				[
					'analysedPaths',
					'parsed',
					'methodNodesByLineAndName',
					'methodNodesOfFile',
					'functionNodesByFile',
					'scriptNodes',
					'summaries',
					'summarised',
					'collected',
					'modelOf',
				],
				self::INPUT_ONLY,
			),
			'Support/AbsentSymbols.php' => array_fill_keys(
				['present', 'ofFile', 'ofDeclarations', 'ofAncestors'],
				self::INPUT_ONLY,
			),
			'Support/ClassAncestors.php' => ['ofFile' => self::INPUT_ONLY],
			'Support/ComputedOnce.php' => ['held' => 'the locks of the values being computed'],
			'Support/FileHashes.php' => ['hashes' => self::INPUT_ONLY, 'contents' => self::INPUT_ONLY],
			'Support/FileNames.php' => ['ofFile' => self::INPUT_ONLY],
			'Support/FileRecords.php' => ['digests' => self::INPUT_ONLY, 'valid' => self::INPUT_ONLY],
			'Support/FileReplacement.php' => ['filePaths' => self::INPUT_ONLY, 'copyPaths' => self::INPUT_ONLY],
			'Support/ForkedRunner.php' => [
				'workerFailures' => 'the failures of the parallel workers of one build',
				'rounds' => 'the forked rounds of one build, a debug count',
			],
			'Support/DeclarationReads.php' => ['ofFile' => self::INPUT_ONLY],
			'Support/InstalledPackages.php' => array_fill_keys(
				['installPaths', 'packages', 'ofFile'],
				self::INPUT_ONLY,
			),
			'Support/NamedSymbols.php' => array_fill_keys(['uses', 'symbols', 'ofBodies'], self::PER_BODY),
			'Support/OpenQuestions.php' => array_fill_keys(
				[
					'keys',
					'questions',
					'guards',
					'guardOpen',
					'tainted',
					'lastTaint',
					'consulted',
					'open',
					'cycleOf',
					'cycles',
					'cutBeneath',
					'lastCut',
					'lastRaised',
					'reached',
					'reachedGuards',
					'grownAt',
					'reachedBy',
					'lastReachedGuards',
				],
				self::BOOKKEEPING,
			) + ['computations' => 'how many values each store computed, a debug count'],
			'Support/PhpDocNames.php' => ['names' => self::PER_BODY],
			'Support/ProjectInstalledVersions.php' => ['instances' => self::INPUT_ONLY],
			'Support/QuestionMemo.php' => ['entries' => self::BOOKKEEPING],
			'Support/RecordedDependencies.php' => ['analysedFiles' => self::INPUT_ONLY],
			'Support/SpawnedRunner.php' => ['workerFailures' => 'the failures of the spawned workers of one build'],
			'Support/SymbolLookups.php' => ['declared' => self::INPUT_ONLY, 'present' => self::INPUT_ONLY],
			'Support/TagRegistry.php' => ['tags' => 'the definitions it is made of'],
			'Support/TestCode.php' => array_fill_keys(['paths', 'tests'], self::INPUT_ONLY),
			'Support/TokenFactsStore.php' => array_fill_keys(['computed', 'memo'], self::INPUT_ONLY),
			'VendorBoundary.php' => array_fill_keys(['firstParty', 'readable'], self::INPUT_ONLY),
		];
	}

}
