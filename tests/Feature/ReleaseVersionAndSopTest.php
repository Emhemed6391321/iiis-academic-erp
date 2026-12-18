<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SystemChangelog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Every release shows its latest published version next to the updates log in the sidebar,
 * and every SOP navigation button calls a method that the dashboard actually defines.
 */
class ReleaseVersionAndSopTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pre-existing SOP buttons whose target method does not exist in the dashboard (they do nothing when clicked).
     * Listed explicitly so they stay visible; any new broken button fails the test.
     */
    private const KNOWN_MISSING_SOP_ACTIONS = [
        'openNewStudentModal', 'loadGradeBatches', 'loadTranscriptsView', 'loadRolloverCenter', 'loadBranchesData',
        'loadContractsData', 'loadAssessmentsData', 'loadPermissionsMatrix', 'loadBackups', 'loadSettingsModule',
        'loadSignatories', 'loadInstituteProfile', 'loadSystemErrors',
    ];

    private function release(string $version, string $deployedAt, bool $published = true): void
    {
        SystemChangelog::create([
            'version' => $version,
            'title' => 'إصدار ' . $version,
            'description' => 'وصف اختباري',
            'type' => 'feature',
            'impact' => 'medium',
            'author' => 'اختبار',
            'is_published' => $published,
            'deployed_at' => $deployedAt,
        ]);
    }

    public function test_latest_published_version_is_the_newest_published_release(): void
    {
        Cache::forget('changelog.latest_version');
        $this->release('2.4.1', '2026-10-02 00:00:00');
        $this->release('2.5.0', '2026-10-17 00:00:00');
        $this->release('2.6.0', '2026-10-20 00:00:00', published: false);

        $this->assertSame('2.5.0', SystemChangelog::latestPublishedVersion());
    }

    public function test_sidebar_shows_the_latest_published_version_next_to_the_updates_log(): void
    {
        Cache::forget('changelog.latest_version');
        $this->release('2.5.0', '2026-10-17 00:00:00');

        $role = Role::create(['name' => 'super_admin', 'display_name' => 'المدير العام', 'scope_type' => 'GLOBAL_SCOPE']);
        $user = User::factory()->create(['role_id' => $role->id, 'must_change_password' => false]);

        $html = $this->actingAs($user)->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('سجل التحديثات', $html);
        $this->assertStringContainsString('v2.5.0', $html);
        $this->assertStringNotContainsString('>v2.4<', $html);
    }

    public function test_procedures_script_is_a_separate_cached_file_and_the_page_keeps_the_markup(): void
    {
        $role = Role::create(['name' => 'super_admin', 'display_name' => 'المدير العام', 'scope_type' => 'GLOBAL_SCOPE']);
        $user = User::factory()->create(['role_id' => $role->id, 'must_change_password' => false]);
        $path = resource_path('views/dashboard/sections/procedures.blade.php');
        $raw = (string) file_get_contents($path);

        // The page prints the view's markup as is, so the view must stay free of Blade code.
        $this->assertSame($raw, view('dashboard.sections.procedures')->render());

        $html = $this->actingAs($user)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('x-data="sopDirectory()"', $html);
        $this->assertStringNotContainsString("code: 'SOP-STU-01'", $html);
        $this->assertStringContainsString('/sop-directory.js?v=' . filemtime($path), $html);

        $js = $this->actingAs($user)->get('/sop-directory.js')->assertOk();
        $this->assertStringContainsString('max-age=31536000', (string) $js->headers->get('Cache-Control'));
        $this->assertStringStartsWith('function sopDirectory()', trim($js->getContent()));
        $this->assertStringContainsString("code: 'SOP-STU-01'", $js->getContent());
        $this->assertStringNotContainsString('script>', $js->getContent());
    }

    public function test_dashboard_script_is_a_separate_cached_file_and_user_values_stay_in_the_page(): void
    {
        $role = Role::create(['name' => 'super_admin', 'display_name' => 'المدير العام', 'scope_type' => 'GLOBAL_SCOPE']);
        $user = User::factory()->create(['role_id' => $role->id, 'must_change_password' => false, 'name' => "O'Test </script> مدير"]);
        $path = resource_path('views/dashboard/modals/scripts.blade.php');
        $raw = (string) file_get_contents($path);

        // The script is sent as is to every user, so it must stay free of Blade code and of per-user values.
        $this->assertSame(trim($raw), trim(view('dashboard.modals.scripts')->render()));

        $html = $this->actingAs($user)->get('/?section=students')->assertOk()->getContent();
        $this->assertStringNotContainsString('function academicApp()', $html);
        $this->assertStringContainsString('/dashboard-scripts.js?v=' . filemtime($path), $html);
        $this->assertStringContainsString('bug-report-fab-root', $html);
        $this->assertStringNotContainsString("O'Test </script>", $html);
        $this->assertSame(1, preg_match('/window\.dashBoot = JSON\.parse\(\'(.*?)\'\);<\/script>/s', $html, $m));
        $boot = json_decode(json_decode('"' . str_replace('"', '\"', $m[1]) . '"'), true);
        $this->assertSame("O'Test </script> مدير", $boot['user']['name']);
        $this->assertSame('students', $boot['initialSection']);
        $this->assertSame($user->id, $boot['user']['id']);
        $this->assertTrue($boot['isSuperAdmin']);
        $this->assertSame('HQ', $boot['userScope']);
        $this->assertNull($boot['userBranchId']);
        $this->assertIsArray($boot['userPermissions']);

        $js = $this->actingAs($user)->get('/dashboard-scripts.js')->assertOk();
        $this->assertStringContainsString('max-age=31536000', (string) $js->headers->get('Cache-Control'));
        $this->assertStringContainsString('function academicApp()', $js->getContent());
        $this->assertStringNotContainsString('</script>', $js->getContent());
        $this->assertStringNotContainsString('bug-report-fab-root', $js->getContent());
    }

    public function test_dashboard_files_get_a_longer_time_limit_for_slow_lines(): void
    {
        $role = Role::create(['name' => 'super_admin', 'display_name' => 'المدير العام', 'scope_type' => 'GLOBAL_SCOPE']);
        $user = User::factory()->create(['role_id' => $role->id, 'must_change_password' => false]);

        try {
            foreach (['/', '/sop-directory.js', '/dashboard-scripts.js'] as $url) {
                ini_set('max_execution_time', '30');
                $this->actingAs($user)->get($url)->assertOk();
                $this->assertSame('120', ini_get('max_execution_time'), $url);
            }
        } finally {
            set_time_limit(0); // back to unlimited, or the clock would stop the test run
        }
    }

    public function test_sop_codes_are_unique_because_the_directory_is_a_keyed_list(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        preg_match_all("/code: '(SOP-[A-Z0-9-]+)'/", $sop, $codes);

        $duplicates = array_keys(array_filter(array_count_values($codes[1]), fn ($n) => $n > 1));
        $this->assertSame([], $duplicates, 'Duplicate SOP codes break the keyed list: ' . implode(', ', $duplicates));
    }

    public function test_every_sop_navigation_action_is_defined_by_the_dashboard(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        preg_match_all("/targetAction: '([A-Za-z_\$][\w\$]*)\(\)'/", $sop, $actions);
        $this->assertNotEmpty($actions[1]);

        $scripts = '';
        foreach ((new Finder())->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
            $scripts .= $file->getContents();
        }

        $missing = [];
        foreach (array_diff(array_unique($actions[1]), self::KNOWN_MISSING_SOP_ACTIONS) as $method) {
            // a method definition in the dashboard script: "name(" at the start of a line, optionally async
            if (!preg_match('/^\s*(?:async\s+)?' . preg_quote($method, '/') . '\s*\([^)]*\)\s*\{/m', $scripts)) {
                $missing[] = $method;
            }
        }

        $this->assertSame([], $missing, 'SOP buttons call methods that are not defined: ' . implode(', ', $missing));
    }

    public function test_safety_foundation_releases_are_seeded_in_order_with_correct_migration_flags(): void
    {
        $this->artisan('db:seed', ['--class' => \Database\Seeders\SystemChangelogSeeder::class])->assertSuccessful();

        $expected = ['2.5.9' => false, '2.5.10' => false, '2.5.11' => false, '2.6.0' => true];
        $dates = [];
        foreach ($expected as $version => $requiresMigration) {
            $rows = SystemChangelog::where('version', $version)->get();
            $this->assertNotEmpty($rows, "Changelog {$version} is missing");
            foreach ($rows as $row) {
                $this->assertSame($requiresMigration, (bool) $row->requires_migration, "requires_migration wrong for {$version}");
                $this->assertTrue((bool) $row->is_published, "{$version} must be published like existing entries");
            }
            $dates[$version] = $rows->min('deployed_at');
        }

        $this->assertTrue($dates['2.5.9'] < $dates['2.5.10'] && $dates['2.5.10'] < $dates['2.5.11'] && $dates['2.5.11'] < $dates['2.6.0'], 'Releases are not ordered by deployed_at');
        $this->assertTrue(version_compare(SystemChangelog::where('is_published', true)->orderByDesc('deployed_at')->first()->version, '2.11.0', '>='), 'the latest published release is at least 2.11.0');
    }

    public function test_safety_sop_codes_one_to_four_exist_exactly_once(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        foreach (['SOP-SAF-01', 'SOP-SAF-02', 'SOP-SAF-03', 'SOP-SAF-04'] as $code) {
            $this->assertSame(1, preg_match_all("/code: '" . $code . "'/", $sop), "{$code} must appear exactly once");
        }
    }

    public function test_release_2_7_0_is_seeded_after_2_6_0_and_requires_a_migration(): void
    {
        $this->artisan('db:seed', ['--class' => \Database\Seeders\SystemChangelogSeeder::class])->assertSuccessful();

        $release = SystemChangelog::where('version', '2.7.0')->first();
        $this->assertNotNull($release, 'Changelog 2.7.0 is missing');
        $this->assertTrue((bool) $release->requires_migration, '2.7.0 adds migrations');
        $this->assertTrue((bool) $release->is_published);
        $this->assertGreaterThan(
            SystemChangelog::where('version', '2.6.0')->value('deployed_at'),
            $release->deployed_at,
            '2.7.0 must be deployed after 2.6.0'
        );
        $this->assertTrue(version_compare(SystemChangelog::latestPublishedVersion(), '2.11.0', '>='), 'the latest published release is at least 2.11.0');

        // Every visible behaviour change of 002 is named in the administrator-facing text (T088).
        // R-2 (client decision, INTEGRATION.md section 12): the three-word term was replaced by «اسم الأم» (mandatory, no word count).
        foreach ([
            'تاريخ الميلاد', 'خمس', 'اسم الأم', 'التقرير الطبي', 'الحاسوب', 'مرفوض', 'طلب تسجيل استثنائي',
            'رقم القيد', 'القرارات', 'طلب تعديل بيانات', 'سبب', 'تنبيهات', 'قائمة المتطلبات', 'قابلة للتعديل',
        ] as $term) {
            $this->assertStringContainsString($term, $release->description . ' ' . $release->title, "2.7.0 text must mention: {$term}");
        }
    }

    public function test_registration_sop_codes_one_to_five_exist_exactly_once(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        foreach (['SOP-REG-01', 'SOP-REG-02', 'SOP-REG-03', 'SOP-REG-04', 'SOP-REG-05'] as $code) {
            $this->assertSame(1, preg_match_all("/code: '" . $code . "'/", $sop), "{$code} must appear exactly once");
        }
        $this->assertSame(0, preg_match("/code: 'SOP-REG-06'/", $sop), 'No SOP-REG-06 was specified for 002');
    }

    public function test_release_2_8_0_is_seeded_after_2_7_0_and_requires_a_migration(): void
    {
        $this->artisan('db:seed', ['--class' => \Database\Seeders\SystemChangelogSeeder::class])->assertSuccessful();

        $release = SystemChangelog::where('version', '2.8.0')->first();
        $this->assertNotNull($release, 'Changelog 2.8.0 is missing');
        $this->assertTrue((bool) $release->requires_migration, '2.8.0 adds migrations');
        $this->assertTrue((bool) $release->is_published);
        $this->assertGreaterThan(
            SystemChangelog::where('version', '2.7.0')->value('deployed_at'),
            $release->deployed_at,
            '2.8.0 must be deployed after 2.7.0'
        );
        $this->assertTrue(version_compare(SystemChangelog::latestPublishedVersion(), '2.11.0', '>='), 'the latest published release is at least 2.11.0');

        foreach ([
            'الأعوام الدراسية', 'هجرية', 'مقترحة', 'التاريخية', 'كتالوج', 'عشر فترات', 'تمديد', 'إصدارات', 'مسودة',
            'rules:verify', 'نظامي', 'انتساب', 'لا يُنشر أي شيء تلقائياً', 'سياسة العام', 'أيام التظلم', 'المحاكاة', 'معاينة',
            'سجل القيد السنوي', 'academic.enrollment_ledger_on_promotion', 'مُفعّل', '201', '320', 'بلا رمز امتحاني', 'بنود المراجعة',
            'academic:verify-links', 'academic:review-report', 'enrollments:backfill', 'academic:snapshot-counts', 'academic:diff-counts',
            'المُجدول', '13 ترحيلاً', 'دون حذف', 'دليل الاستعادة',
        ] as $term) {
            $this->assertStringContainsString($term, $release->description . ' ' . $release->title, "2.8.0 text must mention: {$term}");
        }
    }

    public function test_academic_sop_codes_one_to_ten_exist_exactly_once(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        foreach (range(1, 10) as $n) {
            $code = sprintf('SOP-ACA-%02d', $n);
            $this->assertSame(1, preg_match_all("/code: '" . $code . "'/", $sop), "{$code} must appear exactly once");
        }
        $this->assertSame(0, preg_match("/code: 'SOP-ACA-11'/", $sop), 'No SOP-ACA-11 was specified for 003');
    }

    public function test_release_2_9_0_is_seeded_after_2_8_0_and_requires_a_migration(): void
    {
        $this->artisan('db:seed', ['--class' => \Database\Seeders\SystemChangelogSeeder::class])->assertSuccessful();

        $release = SystemChangelog::where('version', '2.9.0')->first();
        $this->assertNotNull($release, 'Changelog 2.9.0 is missing');
        $this->assertTrue((bool) $release->requires_migration, '2.9.0 adds migrations');
        $this->assertTrue((bool) $release->is_published);
        $this->assertGreaterThan(
            SystemChangelog::where('version', '2.8.0')->value('deployed_at'),
            $release->deployed_at,
            '2.9.0 must be deployed after 2.8.0'
        );
        $this->assertTrue(version_compare(SystemChangelog::latestPublishedVersion(), '2.11.0', '>='), 'the latest published release is at least 2.11.0');

        foreach ([
            'مغلقة افتراضياً', 'المدير العام', 'سبب مكتوب', 'كشوف الرصد', 'حماية من التعارض', 'بحسب المقرر', 'بحسب القسم', 'بحسب الطالب',
            'بعذر', 'بدون عذر', 'غش', 'أيام', 'M-2', 'M-3', 'الاعتماد النهائي للفرع', 'كشف مراجعة', 'M-4', 'M-1', 'الاعتماد المركزي',
            'بسبب مكتوب إلزامي', 'خلية واحدة', 'UR-', 'AD-', 'إعادة اعتماد', 'أرقام الجلوس', 'الرمز الامتحاني', 'رسالة واضحة', 'الدبلوم',
            'الأرقام السرية', 'مخفية عن الفروع', 'بوابة الفترات', 'تجاوز', 'تدقيق محمي', 'سجل الخانة', 'للقراءة فقط', '8 ترحيلات', 'M-6', 'M-7', 'M-8', 'M-10',
            'دون حذف', 'نسخة احتياطية', 'migrate:rollback', 'رصد الدرجات والاعتماد',
        ] as $term) {
            $this->assertStringContainsString($term, $release->description . ' ' . $release->title, "2.9.0 text must mention: {$term}");
        }
    }

    public function test_marks_sop_codes_one_to_nine_exist_exactly_once(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        foreach (range(1, 9) as $n) {
            $code = sprintf('SOP-MRK-%02d', $n);
            $this->assertSame(1, preg_match_all("/code: '" . $code . "'/", $sop), "{$code} must appear exactly once");
        }
        $this->assertSame(0, preg_match("/code: 'SOP-MRK-10'/", $sop), 'No SOP-MRK-10 was specified for 004');
    }

    public function test_release_2_10_0_is_seeded_after_2_9_0_and_requires_a_migration(): void
    {
        $this->artisan('db:seed', ['--class' => \Database\Seeders\SystemChangelogSeeder::class])->assertSuccessful();

        $release = SystemChangelog::where('version', '2.10.0')->first();
        $this->assertNotNull($release, 'Changelog 2.10.0 is missing');
        $this->assertTrue((bool) $release->requires_migration, '2.10.0 adds migrations');
        $this->assertTrue((bool) $release->is_published);
        $this->assertGreaterThan(
            SystemChangelog::where('version', '2.9.0')->value('deployed_at'),
            $release->deployed_at,
            '2.10.0 must be deployed after 2.9.0'
        );
        $this->assertTrue(version_compare(SystemChangelog::latestPublishedVersion(), '2.11.0', '>='), 'the latest published release is at least 2.11.0');

        foreach ([
            'مغلقة افتراضياً', 'المدير العام', 'سبب مكتوب', 'الدرجات المعتمدة فقط', 'M-13', 'مستبعداً', 'M-14', 'الإدارة العامة فقط',
            'يوم الإعلان هو اليوم الأول', 'أيام العمل', 'AP-', 'خلية واحدة', 'M-17', 'معاينة', '24 ساعة', 'المطابقة', 'التراجع',
            'التشغيل نفسه فقط', 'نشط', 'M-15', '410', 'rollover_v2', 'تغييرات القيد', 'M-20', 'M-23', 'M-24', 'M-19', 'سجل القيد',
            'rollover:warn-overdue', 'results:close-intisab-renewals', '10 ترحيلات', 'دون حذف', 'PREDEPLOY', 'migrate:rollback',
        ] as $term) {
            $this->assertStringContainsString($term, $release->description . ' ' . $release->title, "2.10.0 text must mention: {$term}");
        }
    }

    public function test_results_sop_codes_one_to_eight_exist_exactly_once(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        foreach (range(1, 8) as $n) {
            $code = sprintf('SOP-RES-%02d', $n);
            $this->assertSame(1, preg_match_all("/code: '" . $code . "'/", $sop), "{$code} must appear exactly once");
        }
        $this->assertSame(0, preg_match("/code: 'SOP-RES-09'/", $sop), 'No SOP-RES-09 was specified for 005');
        $this->assertStringContainsString("id: 'results', name: 'النتائج والترفيع'", $sop);
    }

    public function test_release_2_12_0_historical_import_is_seeded_after_2_10_0_and_describes_the_safety_rules(): void
    {
        $this->artisan('db:seed', ['--class' => \Database\Seeders\SystemChangelogSeeder::class])->assertSuccessful();

        $release = SystemChangelog::where('version', '2.12.0')->first();
        $this->assertNotNull($release, 'Changelog 2.12.0 is missing');
        $this->assertTrue((bool) $release->requires_migration, '2.12.0 adds the four 007 migrations');
        $this->assertTrue((bool) $release->is_published);
        $this->assertGreaterThan(SystemChangelog::where('version', '2.10.0')->value('deployed_at'), $release->deployed_at, '2.12.0 is deployed after 2.10.0');
        foreach (SystemChangelog::whereIn('version', ['2.11.0'])->get() as $between) {
            $this->assertLessThan($release->deployed_at, $between->deployed_at, 'feature 006 (2.11.0) is deployed before 2.12.0');
        }
        $this->assertTrue(version_compare((string) SystemChangelog::latestPublishedVersion(), '2.12.0', '>='), 'nothing older than 2.12.0 is the latest once 007 is seeded');

        foreach (['مغلقة افتراضياً', 'المدير العام', 'التراجع', 'دون حذف', 'PREDEPLOY', 'import:run', 'import:rollback', 'import:verify', 'الحقول السبعة', 'جزء', 'الرقم الدراسي القديم', 'النتيجة الرسمية', 'ليلاً'] as $term) {
            $this->assertStringContainsString($term, $release->description . ' ' . $release->title, "2.12.0 text must mention: {$term}");
        }
    }

    public function test_import_sop_codes_exist_exactly_once(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        foreach (['SOP-IMP-01', 'SOP-IMP-02', 'SOP-IMP-03', 'SOP-IMP-04', 'SOP-IMP-05', 'SOP-IMP-06', 'SOP-IMP-07', 'SOP-IMP-08'] as $code) {
            $this->assertSame(1, preg_match_all("/code: '" . $code . "'/", $sop), $code . ' must exist exactly once');
        }
    }

    public function test_release_2_11_0_official_documents_is_seeded_after_2_10_0_and_requires_a_migration(): void
    {
        $this->artisan('db:seed', ['--class' => \Database\Seeders\SystemChangelogSeeder::class])->assertSuccessful();

        $release = SystemChangelog::where('version', '2.11.0')->first();
        $this->assertNotNull($release, 'Changelog 2.11.0 is missing');
        $this->assertTrue((bool) $release->requires_migration);
        $this->assertTrue((bool) $release->is_published);
        $this->assertGreaterThan(SystemChangelog::where('version', '2.10.0')->value('deployed_at'), $release->deployed_at);
        $this->assertLessThan('2027-01-20 12:00:00', $release->deployed_at->format('Y-m-d H:i:s'), 'must precede 2.12.0');

        foreach (['مغلقة افتراضياً', 'رقم تسلسلي', 'QR', 'SHA-256', 'إعادة الطباعة', 'الاعتماد المركزي', 'صفحة التحقق', 'الاسم المطبوع', 'documents:process-batch', 'فتح الوحدة', 'DOCUMENT_SIGNATURE_KEY', 'migrate:rollback'] as $term) {
            $this->assertStringContainsString($term, $release->description . ' ' . $release->title, "2.11.0 text must mention: {$term}");
        }
    }

    public function test_documents_sop_codes_exist_exactly_once_and_the_system_tab_is_listed(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        foreach (range(1, 6) as $n) {
            $code = sprintf('SOP-DOC-%02d', $n);
            $this->assertSame(1, preg_match_all("/code: '" . $code . "'/", $sop), "{$code} must appear exactly once");
        }
        $this->assertStringContainsString("id: 'documents', name: 'الوثائق الرسمية'", $sop);
    }

    public function test_held_releases_are_recorded_but_not_shown(): void
    {
        config(['changelog.hold_from_version' => '2.6.0']);
        Cache::forget('changelog.latest_version');
        $this->seed(\Database\Seeders\SystemChangelogSeeder::class);

        $this->assertFalse((bool) SystemChangelog::where('version', '2.14.0')->value('is_published'));
        $this->assertFalse((bool) SystemChangelog::where('version', '2.6.0')->value('is_published'));
        $this->assertTrue((bool) SystemChangelog::where('version', '2.5.11')->value('is_published'));
        $this->assertSame('2.5.11', SystemChangelog::latestPublishedVersion());
    }

    public function test_release_2_16_0_is_seeded_last_and_requires_a_migration(): void
    {
        $this->seed(\Database\Seeders\SystemChangelogSeeder::class);

        $release = SystemChangelog::where('version', '2.16.0')->first();
        $this->assertNotNull($release, 'Changelog 2.16.0 is missing');
        $this->assertTrue((bool) $release->requires_migration);
        $this->assertGreaterThan(SystemChangelog::where('version', '2.15.0')->value('deployed_at'), $release->deployed_at);
        $sop = (string) file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        foreach (['SOP-STU-17', 'SOP-STU-18', 'SOP-STU-19', 'SOP-STU-20'] as $code) {
            $this->assertSame(1, substr_count($sop, "code: '$code'"));
        }
    }

    public function test_release_2_15_0_is_seeded_and_requires_a_migration(): void
    {
        $this->seed(\Database\Seeders\SystemChangelogSeeder::class);

        $release = SystemChangelog::where('version', '2.15.0')->first();
        $this->assertNotNull($release, 'Changelog 2.15.0 is missing');
        $this->assertTrue((bool) $release->requires_migration);
        $this->assertGreaterThan(SystemChangelog::where('version', '2.14.0')->value('deployed_at'), $release->deployed_at);
        $this->assertSame(1, substr_count((string) file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php')), "code: 'SOP-STU-12'"));
    }

    public function test_release_2_14_0_is_seeded_and_requires_a_migration(): void
    {
        $this->seed(\Database\Seeders\SystemChangelogSeeder::class);

        $release = SystemChangelog::where('version', '2.14.0')->first();
        $this->assertNotNull($release, 'Changelog 2.14.0 is missing');
        $this->assertTrue((bool) $release->requires_migration);
        $this->assertGreaterThan(SystemChangelog::where('version', '2.13.0')->value('deployed_at'), $release->deployed_at);
        $this->assertStringContainsString("code: 'SOP-STU-11'", (string) file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php')));
    }

    public function test_release_2_13_0_reports_is_seeded_after_2_12_0_and_describes_the_rules(): void
    {
        $this->artisan('db:seed', ['--class' => \Database\Seeders\SystemChangelogSeeder::class])->assertSuccessful();

        $release = SystemChangelog::where('version', '2.13.0')->first();
        $this->assertNotNull($release, 'Changelog 2.13.0 is missing');
        $this->assertTrue((bool) $release->requires_migration, '2.13.0 adds the four 008 migrations');
        $this->assertTrue((bool) $release->is_published);
        $this->assertGreaterThan(SystemChangelog::where('version', '2.12.0')->value('deployed_at'), $release->deployed_at, '2.13.0 is deployed after 2.12.0');
        $this->assertTrue(version_compare((string) SystemChangelog::latestPublishedVersion(), '2.13.0', '>='), 'the latest published release is at least 2.13.0');

        foreach (['مغلقة افتراضياً', 'المدير العام', 'الاعتماد المركزي', 'K-2', 'الناجحون ÷ (الناجحون + الراسبون)', 'reports:rebuild-aggregates', 'reports:verify-aggregates', 'reports:bench', 'PREDEPLOY', '100.00', 'قبل إنتاج الملف', 'سياسة العام الدراسي', 'migrate:rollback'] as $term) {
            $this->assertStringContainsString($term, $release->description . ' ' . $release->title, "2.13.0 text must mention: {$term}");
        }
    }

    public function test_reports_sop_codes_exist_exactly_once_and_the_system_tab_is_listed(): void
    {
        $sop = file_get_contents(resource_path('views/dashboard/sections/procedures.blade.php'));
        foreach (range(1, 6) as $n) {
            $code = sprintf('SOP-REP-%02d', $n);
            $this->assertSame(1, preg_match_all("/code: '" . $code . "'/", $sop), "{$code} must appear exactly once");
        }
        $this->assertStringContainsString("id: 'reports', name: 'التقارير والإحصائيات'", $sop);
    }
}
