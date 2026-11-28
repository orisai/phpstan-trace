<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Fixture;

use Nette\Utils\Strings;
use Latte;
use Kdyby\Replicator as Rep;
use OriPhpstan\Trace\Nette\Allowed;
use \OriPhpstan\Spaghetti\Seam\AnalysisRuntime;

/**
 * @param \OriPhpstan\Nette\Tracing\VendorBoundary $boundary
 */
final class References
{

	// A comment may say Nette\Forms\Form in prose.
	private const Form = 'Nette\\Forms\\Form';

	/** @var LatteEngine|NetteForms|OriPhpstan\Trace\Latte\Engine */
	private $engine = \Latte\Engine::class;

	public function presenter(\Nette\Application\UI\Presenter $presenter, string $latte): string
	{
		return "{$latte} Nette\Http\Request";
	}

	public function latte(): void
	{
		Latte::class;
	}

}
