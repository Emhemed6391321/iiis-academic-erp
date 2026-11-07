<?php

namespace Tests\Feature\Safety;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Browser QA 2026-11-07: one missing </div> in student_workflow.blade.php (002) nested every later dashboard
 * section inside the hidden student_workflow container, so those screens rendered blank. Each section/partial
 * must open and close the same number of <div> elements.
 */
class DashboardViewsDivBalanceTest extends TestCase
{
    public function test_every_dashboard_view_has_balanced_divs(): void
    {
        $root = dirname(__DIR__, 3) . '/resources/views/dashboard';
        $unbalanced = [];
        foreach (Finder::create()->files()->in($root) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $html = preg_replace(['/<!--.*?-->/s', '/\{\{--.*?--\}\}/s'], '', $file->getContents());
            $open = preg_match_all('/<div\b/i', $html);
            $close = preg_match_all('/<\/div\s*>/i', $html);
            if ($open !== $close) {
                $unbalanced[] = $file->getRelativePathname() . " (open {$open}, close {$close})";
            }
        }

        $this->assertSame([], $unbalanced, "Unbalanced <div> in:\n" . implode("\n", $unbalanced));
    }
}
