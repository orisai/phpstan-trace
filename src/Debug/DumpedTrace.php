<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Debug;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Compose\TraceHooks;

/** The dump a domain's trace runs with (TraceDomain::traceForDump()). */
final class DumpedTrace
{

	private TraceRecording $recording;

	private TraceDomain $domain;

	/**
	 * @internal
	 */
	public function __construct(TraceRecording $recording, TraceDomain $domain)
	{
		$this->recording = $recording;
		$this->domain = $domain;
	}

	/** The composer runs the domain's hooks with the dump recording what they do; it observes no other paths. */
	public function attach(Composer $composer, TraceHooks $hooks): void
	{
		$recorded = new RecordedHooks($hooks, $this->recording, $this->domain);
		$composer->observe($this->recording);
		$composer->record($this->recording, $recorded);
	}

	/**
	 * The paths the trace starts with, each with a record of what happens on it.
	 *
	 * @param list<PathState> $states
	 * @return list<PathState>
	 */
	public function paths(array $states): array
	{
		$paths = [];
		foreach ($states as $state) {
			$paths[] = $state->withRecording(new TraceHistory());
		}

		return $paths;
	}

}
