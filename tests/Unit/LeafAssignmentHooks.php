<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit;

use OriPhpstan\Trace\Compose\ConditionOutcomes;
use OriPhpstan\Trace\Compose\TerminatingOperations;
use OriPhpstan\Trace\Compose\TraceHooks;

/** A domain reading a statement's assignments in leaf() only. */
final class LeafAssignmentHooks implements TraceHooks, TerminatingOperations, ConditionOutcomes
{

	use AssignmentMarks;

}
