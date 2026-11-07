<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * An Alpine directive that is a bare identifier (x-if="isSuperAdminUser") must refer to something the
 * dashboard actually defines, otherwise every render throws "X is not defined" in the browser.
 */
class AlpineStateContractTest extends TestCase
{
    public function test_bare_identifiers_in_alpine_directives_are_defined_somewhere(): void
    {
        $texts = [];
        foreach ((new Finder())->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
            $texts[$file->getFilename()] = $file->getContents();
        }
        $all = implode("\n", $texts);

        $defined = [];
        // object keys / methods / getters / async methods
        preg_match_all('/(?:^|[\s,{])(?:async\s+|get\s+|set\s+)?([A-Za-z_$][\w$]*)\s*(?::|\()/m', $all, $m);
        $defined = array_merge($defined, $m[1]);
        // local variables and x-for aliases
        preg_match_all('/\b(?:const|let|var)\s+([A-Za-z_$][\w$]*)/', $all, $m);
        $defined = array_merge($defined, $m[1]);
        preg_match_all('/x-for="\s*\(?\s*([A-Za-z_$][\w$]*)(?:\s*,\s*([A-Za-z_$][\w$]*))?\s*\)?\s+in/', $all, $m);
        $defined = array_merge($defined, $m[1], array_filter($m[2]));
        $defined = array_flip(array_merge($defined, ['true', 'false', 'null', 'undefined', 'window', 'document', 'navigator']));

        $missing = [];
        foreach ($texts as $name => $text) {
            preg_match_all('/(?:x-if|x-show|x-text|x-html)="\s*!?\s*([A-Za-z_$][\w$]*)\s*"/', $text, $matches);
            foreach ($matches[1] as $ident) {
                if (!isset($defined[$ident])) {
                    $missing[$ident][] = $name;
                }
            }
        }

        $this->assertSame([], $missing, 'Alpine identifiers used but never defined: ' . json_encode($missing, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 003 T117: the academic screens call methods of public/js/academic-structure.js (acXxx()). A call to a method the mixin does
     * not define throws at render time in the browser, so every acXxx( used in the views must exist in the module.
     */
    public function test_academic_screens_only_call_methods_the_module_defines(): void
    {
        $js = (string) file_get_contents(public_path('js/academic-structure.js'));
        preg_match_all('/^\s+(?:(?:async\s+)?function\s+)?(ac[A-Z]\w*)\s*:/m', $js, $defined);
        $this->assertGreaterThan(80, count($defined[1]), 'the module defines its methods as object members');
        $defined = array_flip($defined[1]);

        $used = [];
        foreach (['academic_years', 'subject_catalog', 'assessment_periods', 'rule_sets', 'rule_compare', 'rule_editor', 'rule_simulator', 'enrollments_ledger'] as $section) {
            $src = (string) file_get_contents(resource_path("views/dashboard/sections/{$section}.blade.php"));
            preg_match_all('/\b(ac[A-Z]\w*)\(/', $src, $m);
            foreach ($m[1] as $name) {
                $used[$name][] = $section;
            }
        }
        $src = (string) file_get_contents(resource_path('views/dashboard/partials/sidebar.blade.php'));
        preg_match_all('/\b(ac[A-Z]\w*)\(/', $src, $m);
        foreach ($m[1] as $name) {
            $used[$name][] = 'sidebar';
        }

        $missing = array_diff_key($used, $defined);
        $this->assertSame([], $missing, 'Methods used by the academic screens but not defined: ' . json_encode($missing, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($used);
    }

    /** The shared state of the screens is the single `ac` object the module defines, mixed into academicApp() with a fail-closed stub. */
    public function test_academic_state_root_is_declared_by_the_module(): void
    {
        $js = (string) file_get_contents(public_path('js/academic-structure.js'));
        $this->assertMatchesRegularExpression('/^\s+ac:\s*\{/m', $js);
        $head = (string) file_get_contents(resource_path('views/dashboard/partials/head.blade.php'));
        $this->assertStringContainsString('window.academicStructureMixin = window.academicStructureMixin ||', $head, 'fail-closed stub when the file is missing');
        $scripts = (string) file_get_contents(resource_path('views/dashboard/modals/scripts.blade.php'));
        $this->assertStringContainsString('...window.academicStructureMixin()', $scripts);
    }
}
