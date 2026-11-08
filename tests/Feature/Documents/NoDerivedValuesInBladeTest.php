<?php

namespace Tests\Feature\Documents;

use Tests\TestCase;

/** T032 / SC-007: document views print payload values; they never add, compare or compute them. */
class NoDerivedValuesInBladeTest extends TestCase
{
    public function test_document_views_contain_no_php_blocks_or_arithmetic(): void
    {
        $files = glob(resource_path('views/documents/*.blade.php'));
        $this->assertGreaterThanOrEqual(5, count($files));
        foreach ($files as $file) {
            $src = preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents($file));
            $this->assertSame(0, preg_match('/@php|<\?php/', $src), basename($file) . ' has a php block');
            $this->assertSame(0, preg_match('/\{\{[^}]*(?:\s[-+*\/%]\s|number_format|round\(|array_sum|count\(|->sum)[^}]*\}\}/', $src), basename($file) . ' computes in an expression');
        }
    }
}
