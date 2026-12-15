<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Debug;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\ValueId;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\VerbosityLevel;
use ReflectionNamedType;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_slice;
use function assert;
use function count;
use function implode;
use function in_array;
use function ksort;
use function sort;
use function spl_object_id;
use function sprintf;
use function strpos;
use const PHP_INT_MAX;

/**
 * What dumpTrace() reports of the objects the argument holds: where each came from, what happened to them on the paths
 * reaching the call and where the trace lost sight of them, read from a trace of the body run for the dump only.
 *
 * @phpstan-import-type Event from TraceRecording
 *
 * @internal
 */
final class TraceDump
{

	public const MAX_LINES = 20;

	private ReflectionProvider $reflectionProvider;

	private MethodSummaries $summaries;

	private VendorBoundary $boundary;

	/** @var list<TraceLabeller> */
	private array $labellers;

	/** @var list<TraceDomain> */
	private array $domains;

	private int $recordings = 0;

	private int $recorderCalls = 0;

	/**
	 * @param list<string> $firstPartyPaths
	 * @param list<TraceLabeller> $labellers
	 * @param list<TraceDomain> $domains
	 */
	public function __construct(
		ReflectionProvider $reflectionProvider,
		MethodSummaries $summaries,
		array $firstPartyPaths,
		array $labellers,
		array $domains
	)
	{
		$this->domains = $domains;
		$this->reflectionProvider = $reflectionProvider;
		$this->summaries = $summaries;
		$this->boundary = VendorBoundary::ofPaths($firstPartyPaths);
		$this->labellers = $labellers;
	}

	/** How many traces the dumps of this process recorded, and how many times their composers told a recording anything. */
	public function getRecordings(): int
	{
		return $this->recordings;
	}

	public function getRecorderCalls(): int
	{
		return $this->recorderCalls;
	}

	public function dump(FuncCall $call, Scope $scope): string
	{
		$arg = $call->getArgs()[0]->value;
		$described = 'dumpTrace(' . (new ShortNamePrinter())->prettyPrintExpr($arg) . ')';
		$targets = $scope->getType($arg)->getObjectClassNames();
		if ($targets === []) {
			return $described . ': not an object the trace follows ('
				. $scope->getType($arg)->describe(VerbosityLevel::typeOnly()) . ')';
		}

		$entryClass = $scope->isInClass()
			? $scope->getClassReflection()
			: Composer::freeClass($this->reflectionProvider);
		foreach ($this->domains as $domain) {
			$recording = $this->recording($targets, $entryClass, $scope, $call);
			if (!$domain->traceForDump($targets, $scope, new DumpedTrace($recording, $domain))) {
				continue;
			}

			$this->recordings++;
			$this->recorderCalls += $recording->getCalls();
			if (self::follows($recording)) {
				return $described . ' in ' . $domain->getName() . ":\n" . $this->render($recording);
			}
		}

		$recording = $this->recording($targets, $entryClass, $scope, $call);
		$composer = new Composer(
			$this->reflectionProvider,
			$this->summaries,
			new CallResolver(),
			$this->boundary,
			$recording,
			$entryClass,
		);
		$composer->observe($recording);
		$composer->record($recording);
		$this->recordings++;
		$states = [new PathState([], new NeutralState(), [], [], new TraceHistory())];
		$traced = $this->run($composer, $recording, $scope, $states);
		$this->recorderCalls += $recording->getCalls();
		if (!$traced) {
			return $described . ': the trace cannot read the body holding the call';
		}

		return $described . ":\n" . $this->render($recording);
	}

	/**
	 * @param list<string> $targets
	 */
	private function recording(
		array $targets,
		ClassReflection $entryClass,
		Scope $scope,
		FuncCall $call
	): TraceRecording
	{
		return new TraceRecording(
			$this->reflectionProvider,
			$this->boundary,
			$this->summaries,
			$targets,
			$entryClass->getName(),
			$scope->getFile(),
			$call->getStartFilePos(),
		);
	}

	/**
	 * @param list<PathState> $states
	 */
	private function run(Composer $composer, TraceRecording $recording, Scope $scope, array $states): bool
	{
		$file = $scope->getFile();
		$function = $scope->getFunction();
		if ($function instanceof MethodReflection && $scope->isInClass()) {
			$native = $scope->getClassReflection()->getNativeReflection();
			if (!$native->hasMethod($function->getName())) {
				return false; // @codeCoverageIgnore the class of a method PHPStan analyses declares it
			}

			$method = $native->getMethod($function->getName());
			$parameters = [];
			foreach ($method->getParameters() as $position => $parameter) {
				$type = $parameter->getType();
				if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
					$parameters[$position] = $recording->parameter(
						$position,
						$parameter->getName(),
						$type->getName(),
						$method->getDeclaringClass()->getName() . '::' . $method->getName() . '()',
					);
				}
			}

			return $composer->invokeBound($method, $parameters, $states) !== null;
		}

		if ($function !== null) {
			$node = $this->summaries->functionNode($file, $function->getName());
			if ($node === null) {
				return false; // @codeCoverageIgnore a body holding an analysed call is first-party and parsed
			}

			$composer->invokeFunction($function->getName(), $file, $node, $states);

			return true;
		}

		$node = $this->summaries->scriptNode($file);
		if (!$node instanceof Function_) {
			return false; // @codeCoverageIgnore a body holding an analysed call is first-party and parsed
		}

		$composer->invokeScript($node, $file, 'script', $states);

		return true;
	}

	/** Whether an object the trace follows reaches the dump call on a path: else the neutral trace shows more. */
	private static function follows(TraceRecording $recording): bool
	{
		foreach ($recording->getDumps() as [$held]) {
			foreach ($held as $id => $_) {
				if ($recording->originOf($id) !== null) {
					return true;
				}
			}
		}

		return false;
	}

	private function render(TraceRecording $recording): string
	{
		$dumps = $recording->getDumps();
		if ($dumps === []) {
			return 'no path of the trace reaches the call';
		}

		$ids = [];
		$history = null;
		$everywhere = null;
		$open = [];
		foreach ($dumps as [$held, $reached, $reasons]) {
			foreach (array_intersect_key($reasons, $held) as $idReasons) {
				foreach ($idReasons as $reason) {
					$open[$reason] = true;
				}
			}

			$ids += $held;
			$joined = $history === null ? $reached : $history->joinedWith($reached, '');
			assert($joined instanceof TraceHistory);
			$history = $joined;
			$everywhere = $everywhere === null ? $held : array_intersect_key($everywhere, $held);
		}

		$origins = [];
		$followed = [];
		$unknown = isset($ids[ValueId::UNKNOWN]);
		foreach ($ids as $id => $_) {
			$origin = $recording->originOf($id);
			if ($origin === null) {
				continue;
			}

			$followed[$id] = true;
			$origins[] = $origin . (isset($everywhere[$id]) ? '' : ' (only on some paths)');
		}

		sort($origins);
		if ($origins === []) {
			$origins[] = 'unknown origin: the trace holds no object it follows for the value here';
		} elseif ($unknown) {
			$origins[] = 'or an object of unknown origin';
		}

		$lines = ['Origin: ' . implode('; ', $origins)];
		$events = [];
		$explained = [];
		$lost = [];
		foreach ($recording->getEvents() as $key => $event) {
			if (array_intersect_key($event['ids'], $followed) === []) {
				continue;
			}

			$certain = $history->getEvents()[$key] ?? null;
			if ($certain === null) {
				continue;
			}

			if (strpos($key, 'loss') === 0) {
				$lost[$key] = $event;

				continue;
			}

			$reached = self::certainty($certain, $event['context']);
			$line = $event['where'] . ': ' . $event['text'];
			if ($event['call'] !== null) {
				$line .= $this->labelled($recording, $event['call']);
				$explained[spl_object_id($event['call'])] ??= [$event['text'], $reached, $certain];
			}

			$events[$event['seq']] = $line . '; ' . $reached
				. ($event['frame'] === '' ? '' : ' (in ' . $event['frame'] . ')');
		}

		$losses = self::losses($lost, $explained, $history->getEvents());

		$spent = $recording->getSpent();
		if ($spent !== null) {
			$losses[PHP_INT_MAX] = 'the trace spent its budget (' . $spent . '): no call past it was followed';
		}

		ksort($events);
		ksort($losses);
		$lines[] = 'Events:' . ($events === [] ? ' none' : '');
		foreach (self::bounded($events) as $line) {
			$lines[] = '  ' . $line;
		}

		$lines[] = 'Knowledge lost:' . ($losses === [] ? ' nowhere' : '');
		foreach (self::bounded($losses) as $line) {
			$lines[] = '  ' . $line;
		}

		if ($recording->getDomain() !== null) {
			$open = array_keys($open);
			sort($open);
			$lines[] = 'Open at the call:' . ($open === [] ? ' no' : '');
			foreach (self::bounded($open) as $line) {
				$lines[] = '  ' . $line;
			}
		}

		return implode("\n", $lines);
	}

	/**
	 * The points the trace lost sight at, one line per call or statement: a call refused for more reasons names them
	 * together, and one the events explain adds only what it opened and since where it was lost.
	 *
	 * @param array<string, Event> $lost
	 * @param array<int, array{string, string, bool}> $explained the text of each call an event explains, the paths
	 *     reaching it, and whether that is every path
	 * @param array<string, bool> $reached the events on the paths reaching the dump, and whether on all of them
	 * @return array<int, string>
	 */
	private static function losses(array $lost, array $explained, array $reached): array
	{
		$grouped = [];
		foreach ($lost as $key => $event) {
			$at = $event['at'] ?? $key;
			$group = $grouped[$at] ?? [
				'seq' => $event['seq'],
				'event' => $event,
				'at' => $at,
				'subject' => null,
				'refused' => [],
				'opened' => [],
			];
			if ($event['refused'] !== null) {
				$group['subject'] ??= $event['refused'][0];
				$group['refused'][$event['refused'][1]] = true;
			}

			if ($event['opened'] !== null) {
				$group['opened'][$event['opened']] = true;
			}

			$grouped[$at] = $group;
		}

		$losses = [];
		foreach ($grouped as $group) {
			$certain = $reached[$group['at']] ?? false;
			$event = $group['event'];
			$node = $event['node'];
			$call = $node === null ? null : ($explained[spl_object_id($node)] ?? null);
			$opened = $group['opened'] === []
				? ''
				: 'opens the answer: ' . implode(' and ', array_keys($group['opened']));
			if ($call !== null) {
				$text = $call[0] . ($group['refused'] === [] ? '' : ': what it does is not known')
					. ($opened === '' ? '' : ($group['refused'] === [] ? ' ' : ', and it ') . $opened);
				$where = $call[2] && !$certain
					? 'reached ' . $call[1] . ', lost on only some of the paths from it to the dump'
					: $call[1];
			} elseif ($group['refused'] !== [] || $opened !== '') {
				$text = implode('; ', array_filter([
					$group['subject'] !== null
						? $group['subject'] . ', not followed (' . implode('; ', array_keys($group['refused'])) . ')'
						: '',
					$opened,
				], static fn (string $part): bool => $part !== ''));
				$where = self::certainty($certain, $event['context']);
			} else {
				$text = $event['text'];
				$where = self::certainty($certain, $event['context']);
			}

			$losses[$group['seq']] = $event['where'] . ': ' . $text . '; ' . $where
				. ($event['frame'] === '' ? '' : ' (in ' . $event['frame'] . ')');
		}

		return $losses;
	}

	private function labelled(TraceRecording $recording, CallLike $call): string
	{
		$target = $recording->targetOf($call);
		$labels = [];
		foreach ($this->labellers as $labeller) {
			$label = $labeller->label($call, $target);
			if ($label !== null && !in_array($label, $labels, true)) {
				$labels[] = $label;
			}
		}

		$resolutions = $recording->resolutionsOf($call);

		return ($labels === [] ? '' : ' [' . implode('; ', $labels) . ']')
			. ' -> ' . ($resolutions === []
				? ($call instanceof FuncCall && !$call->name instanceof Name
					? 'runs the callables the trace knows the value to be'
					: 'runs no body the trace reads')
				: implode('; ', $resolutions));
	}

	/**
	 * @param list<string> $context
	 */
	private static function certainty(bool $certain, array $context): string
	{
		if ($certain) {
			return 'on every path' . ($context === [] ? '' : ' (' . implode(', ', $context) . ')');
		}

		if ($context === []) {
			return 'only on some paths';
		}

		$loop = false;
		foreach ($context as $label) {
			$loop = $loop || strpos($label, 'in a loop') === 0;
		}

		return 'only ' . implode(', ', $context) . ($loop ? ', zero or more times' : '');
	}

	/**
	 * @param array<int, string> $lines
	 * @return list<string>
	 */
	private static function bounded(array $lines): array
	{
		$kept = [];
		foreach (array_slice($lines, 0, self::MAX_LINES) as $line) {
			$kept[] = $line;
		}

		if (count($lines) > self::MAX_LINES) {
			$kept[] = sprintf('… %d more', count($lines) - self::MAX_LINES);
		}

		return $kept;
	}

}
