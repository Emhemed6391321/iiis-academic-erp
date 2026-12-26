<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Models\Role;
use App\Models\Permission;
use App\Models\Branch;
use App\Models\User;
use App\Models\AcademicYear;
use App\Models\StudyYear;
use App\Models\Department;
use App\Models\Course;
use App\Models\OperationalWindow;
use Carbon\Carbon;

class AcademicSystemSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Roles based on the official administrative structure (الباب الأول)
        $rolesData = [
            // الإدارة العليا ومكاتب الإشراف والرقابة المباشرة
            ['name' => 'super_admin', 'display_name' => 'المدير العام', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'صلاحيات عليا وإشراف شامل على كافة مكاتب وفروع المعهد التخصصي'],
            ['name' => 'hq_director_office', 'display_name' => 'رئيس مكتب المدير', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'متابعة التوجيهات والمراسلات الإدارية الرسمية للإدارة العامة'],
            ['name' => 'hq_internal_auditor', 'display_name' => 'مكتب المراجعة الداخلية', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'التدقيق المالي والإداري وسجلات الدرجات والأثر الجنائي'],
            ['name' => 'hq_legal_office', 'display_name' => 'مكتب الشؤون القانونية', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'متابعة اللوائح وتفسير القرارات والتحقيقات الإدارية'],
            ['name' => 'hq_media_office', 'display_name' => 'المكتب الإعلامي', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'إدارة البوابة الإعلامية ونشر الإعلانات والأخبار الرسمية'],
            ['name' => 'hq_monitoring_eval', 'display_name' => 'مكتب المتابعة وتقييم الأداء', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'متابعة مؤشرات الإنجاز وتقييم أداء الفروع والمكاتب'],
            ['name' => 'hq_it_office', 'display_name' => 'مكتب تقنية المعلومات', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'إدارة المنظومة وقواعد البيانات والبنية التحتية والربط الشبكي'],
            ['name' => 'hq_public_relations', 'display_name' => 'مكتب العلاقات العامة', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'التنسيق والاتصال المؤسسي مع وزارة الأوقاف والجهات المعنية'],
            
            // مكتب الشؤون الإدارية والمالية
            ['name' => 'hq_admin_financial', 'display_name' => 'مدير مكتب الشؤون الإدارية والمالية', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'إشراف على شؤون الموظفين والمخازن والحسابات والخزينة'],
            
            // مكتب الشؤون التعليمية
            ['name' => 'hq_educational_affairs', 'display_name' => 'مدير مكتب الشؤون التعليمية', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'إشراف على الدراسة والامتحانات والمناهج والتوجيه التربوي'],
            ['name' => 'hq_exams_director', 'display_name' => 'رئيس قسم الدراسة والامتحانات (الإدارة المركزية)', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'إشراف على التقويم واعتماد درجات الفروع والإغلاق الأكاديمي والكنترول المركزي'],
            ['name' => 'hq_curriculum_office', 'display_name' => 'رئيس قسم المناهج والمقررات', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'إدارة المقررات الدراسية والأوعية الزمنية والخطط التعليمية'],
            ['name' => 'hq_educational_guidance', 'display_name' => 'رئيس قسم التوجيه التربوي', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'متابعة جودة التدريس والتقويم التربوي للفروع'],
            ['name' => 'hq_student_affairs', 'display_name' => 'رئيس قسم شؤون الطلبة (الإدارة المركزية)', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'تدقيق شروط القبول والاعتماد النهائي وتوليد الأرقام الأكاديمية والشهادات'],

            // مكتب المعلومات والتوثيق
            ['name' => 'hq_documentation_info', 'display_name' => 'مدير مكتب المعلومات والتوثيق', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'إشراف على وحدات القبول، المنظومة، التوثيق، النتائج، والمراجعة'],

            // إدارة الفروع والمعاهد
            ['name' => 'branches_director', 'display_name' => 'مدير إدارة الفروع والمعاهد', 'scope_type' => 'GLOBAL_SCOPE', 'description' => 'الإشراف المركزي ومتابعة الأداء التشغيلي لكافة فروع المعهد'],
            ['name' => 'branch_manager', 'display_name' => 'مدير المعهد (الفرع)', 'scope_type' => 'BRANCH_SCOPE', 'description' => 'إدارة الفرع ومتابعة المؤشرات والعمليات ورفع الدفعات للاعتماد المركزي'],
            ['name' => 'branch_admin_fin', 'display_name' => 'قسم الشؤون الإدارية والمالية بالفرع', 'scope_type' => 'BRANCH_SCOPE', 'description' => 'إدارة الكادر والصيانة والاحتياجات المالية بالفرع'],
            ['name' => 'branch_exams_officer', 'display_name' => 'قسم الدراسة والامتحانات بالفرع', 'scope_type' => 'BRANCH_SCOPE', 'description' => 'رصد درجات أعمال السنة والامتحانات وإعداد كشوف الدرجات والكنترول بالفرع'],
            ['name' => 'branch_registrar', 'display_name' => 'قسم شؤون الطلبة بالفرع', 'scope_type' => 'BRANCH_SCOPE', 'description' => 'تسجيل الطلاب الجدد وتدقيق السن والمستندات ومتابعة القيد'],
            ['name' => 'branch_social_worker', 'display_name' => 'أخصائي اجتماعي بالفرع', 'scope_type' => 'BRANCH_SCOPE', 'description' => 'المتابعة السلوكية والتربوية والدعم النفسي للطلبة بالفرع'],
            ['name' => 'course_instructor', 'display_name' => 'عضو هيئة تدريس (أستاذ مقرر)', 'scope_type' => 'BRANCH_SCOPE', 'description' => 'رصد درجات الأنشطة والتطبيقات والاختبارات النصفية للمقرر المسند إليه'],
        ];

        $roles = [];
        foreach ($rolesData as $r) {
            $roles[$r['name']] = Role::firstOrCreate(['name' => $r['name']], $r);
        }

        // 2. Permissions
        $permissionsData = [
            // Branches
            ['code' => 'branches.view', 'module' => 'branches', 'display_name' => 'عرض الفروع والمقرات'],
            ['code' => 'branches.manage', 'module' => 'branches', 'display_name' => 'إدارة وتحديث بيانات الفروع والمقرات'],
            // Windows & Academic Calendar
            ['code' => 'windows.view', 'module' => 'windows', 'display_name' => 'عرض النوافذ والتقويم الأكاديمي'],
            ['code' => 'windows.manage', 'module' => 'windows', 'display_name' => 'ضبط النوافذ الزمنية والأعوام الدراسية'],
            ['code' => 'windows.grant_exception', 'module' => 'windows', 'display_name' => 'منح استثناء زمني لفرع'],
            // Students
            ['code' => 'students.view', 'module' => 'students', 'display_name' => 'عرض ملفات وسجلات الطلاب'],
            ['code' => 'students.create', 'module' => 'students', 'display_name' => 'تسجيل وتعديل بيانات الطلاب'],
            ['code' => 'students.submit_hq', 'module' => 'students', 'display_name' => 'رفع ملف الطالب للاعتماد المركزي'],
            ['code' => 'students.approve_hq', 'module' => 'students', 'display_name' => 'الاعتماد النهائي لملف الطالب وتوليد الرقم الأكاديمي'],
            ['code' => 'students.transfer', 'module' => 'students', 'display_name' => 'طلب واعتماد نقل طالب بين الفروع'],
            ['code' => 'students.archive', 'module' => 'students', 'display_name' => 'أرشفة واسترجاع ملفات الطلاب'],
            ['code' => 'students.delete', 'module' => 'students', 'display_name' => 'حذف سجلات الطلاب نهائياً'],
            // Attendance
            ['code' => 'attendance.view', 'module' => 'attendance', 'display_name' => 'عرض كشوف وإحصائيات الحضور والغياب'],
            ['code' => 'attendance.record', 'module' => 'attendance', 'display_name' => 'رصد وتسجيل الحضور والانصراف والمسح الذكي'],
            ['code' => 'attendance.reports', 'module' => 'attendance', 'display_name' => 'إصدار تقارير وإنذارات الحرمان من الغياب'],
            // Grades & Control
            ['code' => 'grades.view', 'module' => 'grades', 'display_name' => 'عرض كشوفات ومحاضر الدرجات'],
            ['code' => 'grades.enter_coursework', 'module' => 'grades', 'display_name' => 'رصد أعمال السنة والتطبيقات التحريرية'],
            ['code' => 'grades.enter_final', 'module' => 'grades', 'display_name' => 'رصد درجات الامتحانات والنهائي والدور الثاني'],
            ['code' => 'grades.submit_batch', 'module' => 'grades', 'display_name' => 'رفع دفعة الكنترول للاعتماد المركزي'],
            ['code' => 'grades.approve_hq', 'module' => 'grades', 'display_name' => 'الاعتماد المركزي لدرجات الفرع وتوليد الختم المشفر'],
            ['code' => 'grades.lock_archive', 'module' => 'grades', 'display_name' => 'الإغلاق الأكاديمي النهائي والأرشفة الرقمية'],
            // Curriculum & Academic Structure
            ['code' => 'curriculum.view', 'module' => 'curriculum', 'display_name' => 'استعراض المناهج والمقررات والهيكل الأكاديمي'],
            ['code' => 'curriculum.manage', 'module' => 'curriculum', 'display_name' => 'إدارة المناهج والخطط والمراحل والشعب الدراسية'],
            // Audit & Reports
            ['code' => 'audit.view', 'module' => 'audit', 'display_name' => 'مراقبة سجل التدقيق الجنائي للعمليات والدرجات'],
            ['code' => 'reports.print_official', 'module' => 'reports', 'display_name' => 'طباعة الشهادات والمصدقات والمحررات الرسمية'],
            // Security & IAM
            ['code' => 'users.view', 'module' => 'security', 'display_name' => 'استعراض سجلات المستخدمين وحساباتهم'],
            ['code' => 'users.manage', 'module' => 'security', 'display_name' => 'إدارة وإنشاء وتعديل حسابات المستخدمين'],
            ['code' => 'MANAGE_ROLES', 'module' => 'security', 'display_name' => 'إدارة صلاحيات الأدوار ومصفوفة الصلاحيات'],
            ['code' => 'permissions.manage', 'module' => 'security', 'display_name' => 'إدارة مصفوفة الصلاحيات وتفعيل الوحدات'],
            ['code' => 'MANAGE_USER_PERMISSIONS', 'module' => 'security', 'display_name' => 'إدارة الصلاحيات الاستثنائية للمستخدمين'],
            ['code' => 'CHANGE_STUDENT_STATUS', 'module' => 'security', 'display_name' => 'تغيير حالة الطالب (فصل / تعليق / تخرج / نقل)'],
            ['code' => 'APPROVE_STUDENT_DATA', 'module' => 'security', 'display_name' => 'اعتماد وفك اعتماد بيانات الطالب'],
            // Governance & Admin Settings
            ['code' => 'admin_settings.view', 'module' => 'settings', 'display_name' => 'استعراض الإعدادات الإدارية والهيكل التنظيمي'],
            ['code' => 'admin_settings.manage', 'module' => 'settings', 'display_name' => 'تعديل الإعدادات الإدارية والتوقيعات الرسمية'],
            // Maintenance, Monitoring & Backups
            ['code' => 'system.monitor', 'module' => 'system', 'display_name' => 'مراقبة أخطاء النظام والصحة التشغيلية'],
            ['code' => 'backups.manage', 'module' => 'system', 'display_name' => 'إدارة وإنشاء واسترجاع النسخ الاحتياطية المشفرة'],
        ];

        $permissions = [];
        foreach ($permissionsData as $p) {
            $permissions[$p['code']] = Permission::firstOrCreate(['code' => $p['code']], $p);
        }

        // Attach permissions to roles
        $roles['super_admin']->permissions()->sync(array_values(array_map(fn($p) => $p->id, $permissions)));

        $roles['hq_exams_director']->permissions()->sync([
            $permissions['branches.view']->id,
            $permissions['windows.view']->id,
            $permissions['windows.manage']->id,
            $permissions['students.view']->id,
            $permissions['attendance.view']->id,
            $permissions['attendance.reports']->id,
            $permissions['grades.view']->id,
            $permissions['grades.approve_hq']->id,
            $permissions['grades.lock_archive']->id,
            $permissions['curriculum.view']->id,
            $permissions['audit.view']->id,
            $permissions['reports.print_official']->id,
        ]);

        $roles['hq_student_affairs']->permissions()->sync([
            $permissions['branches.view']->id,
            $permissions['students.view']->id,
            $permissions['students.approve_hq']->id,
            $permissions['students.transfer']->id,
            $permissions['students.archive']->id,
            $permissions['attendance.view']->id,
            $permissions['attendance.reports']->id,
            $permissions['reports.print_official']->id,
            $permissions['CHANGE_STUDENT_STATUS']->id,
            $permissions['APPROVE_STUDENT_DATA']->id,
        ]);

        $roles['hq_curriculum_office']->permissions()->sync([
            $permissions['branches.view']->id,
            $permissions['curriculum.view']->id,
            $permissions['curriculum.manage']->id,
            $permissions['windows.view']->id,
        ]);

        $roles['hq_it_office']->permissions()->sync([
            $permissions['branches.view']->id,
            $permissions['users.view']->id,
            $permissions['users.manage']->id,
            $permissions['MANAGE_ROLES']->id,
            $permissions['MANAGE_USER_PERMISSIONS']->id,
            $permissions['audit.view']->id,
            $permissions['system.monitor']->id,
            $permissions['backups.manage']->id,
            $permissions['admin_settings.view']->id,
            $permissions['admin_settings.manage']->id,
        ]);

        $roles['branch_manager']->permissions()->sync([
            $permissions['branches.view']->id,
            $permissions['students.view']->id,
            $permissions['students.create']->id,
            $permissions['students.submit_hq']->id,
            $permissions['students.transfer']->id,
            $permissions['attendance.view']->id,
            $permissions['attendance.record']->id,
            $permissions['attendance.reports']->id,
            $permissions['grades.view']->id,
            $permissions['grades.enter_coursework']->id,
            $permissions['grades.enter_final']->id,
            $permissions['grades.submit_batch']->id,
            $permissions['curriculum.view']->id,
            $permissions['reports.print_official']->id,
        ]);

        $roles['branch_exams_officer']->permissions()->sync([
            $permissions['students.view']->id,
            $permissions['attendance.view']->id,
            $permissions['grades.view']->id,
            $permissions['grades.enter_coursework']->id,
            $permissions['grades.enter_final']->id,
            $permissions['grades.submit_batch']->id,
            $permissions['curriculum.view']->id,
        ]);

        $roles['branch_registrar']->permissions()->sync([
            $permissions['students.view']->id,
            $permissions['students.create']->id,
            $permissions['students.submit_hq']->id,
            $permissions['attendance.view']->id,
            $permissions['attendance.record']->id,
        ]);

        // The seeded matrices above use sync(), which would detach permissions added by later migrations.
        // Re-apply feature 002's grants (idempotent) so fresh installs and tests match production.
        (require database_path('migrations/2026_11_12_000003_add_registration_permissions_and_roles.php'))->up();
        (require database_path('migrations/2026_11_12_000010_add_student_requests_submit_permission.php'))->up();

        // Feature 003: the 9 academic permissions and the hq_documents_unit_head role (idempotent, same as the migration).
        (require database_path('migrations/2026_11_20_000013_add_studies_exams_roles_and_permissions.php'))->up();

        // Feature 004: the 11 marks.* permissions and their default role grants (idempotent, same as the migration).
        (require database_path('migrations/2026_12_01_000005_seed_marks_permissions_and_roles.php'))->up();
        (require database_path('migrations/2026_12_01_000007_grant_marks_audit_view_to_branch_manager.php'))->up(); // M-10

        // Feature 005: the 17 results / appeals / enrollment-change / rollover / year-close permissions and the rollover_v2 setting (idempotent).
        (require database_path('migrations/2026_12_10_000007_seed_results_permissions_and_settings.php'))->up();
        (require database_path('migrations/2026_12_12_000002_revoke_rollover_from_branch_manager.php'))->up();

        // Feature 007: the 8 import.* permissions and their default role grants (idempotent, same as the migration).
        (require database_path('migrations/2027_01_05_000004_add_import_permissions.php'))->up();
        // Feature 006: the 8 documents.* permissions and their default role grants (idempotent).
        (require database_path('migrations/2026_12_20_000004_add_documents_permissions.php'))->up();
        // 2.18.3: branch roles open their own branch's archive to find and print what they issued (idempotent).
        (require database_path('migrations/2027_02_20_000001_grant_documents_archive_to_branch_roles.php'))->up();
        // Feature 008: the 12 reports.* permissions and their default role grants (idempotent).
        (require database_path('migrations/2027_01_15_000004_add_reports_permissions.php'))->up();
        // Attendance edit after an absence warning: the permission and its two role grants (idempotent).
        (require database_path('migrations/2027_01_22_000001_add_edit_attendance_after_warning_permission.php'))->up();
        // Manual change of the annual status by the head of the studies and exams office (idempotent).
        (require database_path('migrations/2027_01_23_000001_add_change_annual_status_permission.php'))->up();
        // «دخول قسم الدراسة والامتحانات»: the matrix row that decides who sees the department (idempotent; super_admin only).
        (require database_path('migrations/2027_02_16_000001_add_studies_department_access_permission.php'))->up();

        // Feature 010: the 12 teachers.* permissions, the two staff roles and their default grants (idempotent).
        (require database_path('migrations/2027_03_28_000002_add_teachers_affairs_permissions_and_roles.php'))->up();
        // Feature 012: the 3 books.* permissions and their default grants (idempotent).
        (require database_path('migrations/2027_04_10_000002_add_textbook_store_permissions_and_signatories.php'))->up();
        // Feature 013: the 2 videos.* permissions and their default grants (idempotent).
        (require database_path('migrations/2027_04_11_000002_add_video_portal_permissions.php'))->up();
        // 2.38.0: teachers.visits and its default grants (idempotent).
        (require database_path('migrations/2027_04_18_000001_create_teacher_visits.php'))->up();
        // 2.36.0: the 3 digital_books.* permissions and their default grants (idempotent).
        (require database_path('migrations/2027_04_16_000001_create_digital_books.php'))->up();
        // 2.35.1: branches.requests for the institutes, issuing and printing central documents for the exams office (idempotent).
        (require database_path('migrations/2027_04_14_000001_grant_branch_requests_and_central_documents.php'))->up();

        // Contract item 4: the 3 warehouse.* permissions and their default grants (idempotent).
        (require database_path('migrations/2027_04_19_000001_create_warehouse_permits_and_counts.php'))->up();

        // Contract item 4: the 2 tasks.* permissions and their default grants (idempotent).
        (require database_path('migrations/2027_04_20_000001_create_staff_tasks.php'))->up();

        // 3. Branches
        $branchesData = [
            ['code' => '01', 'name' => 'فرع طرابلس المركزي', 'city' => 'طرابلس', 'address' => 'طريق الشط', 'phone' => '021-3344551', 'email' => 'tripoli@iiis.sch.ly'],
            ['code' => '02', 'name' => 'فرع بنغازي', 'city' => 'بنغازي', 'address' => 'حي السلام', 'phone' => '061-2233441', 'email' => 'benghazi@iiis.sch.ly'],
            ['code' => '03', 'name' => 'فرع مصراتة', 'city' => 'مصراتة', 'address' => 'شارع طرابلس', 'phone' => '051-5566771', 'email' => 'misrata@iiis.sch.ly'],
            ['code' => '04', 'name' => 'فرع سرت', 'city' => 'سرت', 'address' => 'الشارع الرئيسي', 'phone' => '054-6677881', 'email' => 'sert@iiis.sch.ly'],
            ['code' => '05', 'name' => 'فرع الزاوية', 'city' => 'الزاوية', 'address' => 'الميدان العام', 'phone' => '023-4455661', 'email' => 'zawiya@iiis.sch.ly'],
            ['code' => '06', 'name' => 'فرع البيضاء', 'city' => 'البيضاء', 'address' => 'شارع العروبة', 'phone' => '067-1122334', 'email' => 'baida@iiis.sch.ly'],
            ['code' => '07', 'name' => 'فرع طبرق', 'city' => 'طبرق', 'address' => 'الميناء', 'phone' => '087-2233445', 'email' => 'tobruk@iiis.sch.ly'],
            ['code' => '08', 'name' => 'فرع سبها', 'city' => 'سبها', 'address' => 'المنشية', 'phone' => '071-3344556', 'email' => 'sebha@iiis.sch.ly'],
        ];

        $branches = [];
        foreach ($branchesData as $b) {
            $branches[$b['code']] = Branch::firstOrCreate(['code' => $b['code']], $b);
        }

        // 4. Academic Structure
        $currentYear = AcademicYear::firstOrCreate(
            ['code' => '2026-2027'],
            [
                'name' => '1448هـ الموافق 2026/2027م',
                'start_date' => '2026-09-01',
                'end_date' => '2027-06-30',
                'is_current' => true,
                'is_locked' => false,
                'status' => 'ACTIVE',
                'lifecycle' => 'ACTIVE',
                'label_gregorian' => '2026-2027',
                'label_hijri' => '1448-1449',
                'label_hijri_is_proposed' => true,
                'is_historical' => false,
            ]
        );

        $studyYears = [
            1 => StudyYear::firstOrCreate(['level_order' => 1], ['name' => 'السنة الأولى (التأسيسية)', 'description' => 'المرحلة الدراسية الأولى - نظام فصلي']),
            2 => StudyYear::firstOrCreate(['level_order' => 2], ['name' => 'السنة الثانية (المتوسطة)', 'description' => 'المرحلة الدراسية الثانية - نظام فصلي']),
            3 => StudyYear::firstOrCreate(['level_order' => 3], ['name' => 'السنة الثالثة (شهادة إتمام المرحلة)', 'description' => 'مرحلة التخرج والشهادة التخصصية - نظام فترتين وامتحان نهائي']),
        ];

        // feature 003 (after the study levels exist): the official subject catalogue (36 subjects, legacy subjects, names per year)
        app(\App\Services\Academic\SubjectCatalogSeeder::class)->run();

        // Official Department (شعبة الدعوة وأصول الدين)
        $deptDawah = Department::firstOrCreate(
            ['code' => 'DAWAH_USUL_ALDIN'],
            [
                'name' => 'شعبة الدعوة وأصول الدين',
                'description' => 'الخطة والمقررات المعتمدة من وزارة الأوقاف والشؤون الإسلامية - الحكومة الليبية',
                'is_active' => true,
                'section_code' => 1,
            ]
        );

        // 5. Official Curriculum (الباب الثاني - المقررات الدراسية الـ 12 للسنوات الثلاث)

        // السنة الأولى: نظام فصلي
        $year1Courses = [
            ['code' => 'QRN101', 'name' => 'القرآن وأحكام التجويد', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'TAF101', 'name' => 'التفسير', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'AQD101', 'name' => 'العقيدة', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'FQH101', 'name' => 'الفقه', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'USL101', 'name' => 'أصول الفقه', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'HAD101', 'name' => 'علوم الحديث', 'hours' => 1, 'max' => 40.00, 'pass' => 20.00, 'resit' => 26.00],
            ['code' => 'DAW101', 'name' => 'منهج الدعوة', 'hours' => 1, 'max' => 40.00, 'pass' => 20.00, 'resit' => 26.00],
            ['code' => 'HIS101', 'name' => 'التاريخ (السيرة النبوية)', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'LNG101', 'name' => 'الدراسات اللغوية', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'LIT101', 'name' => 'الدراسات الأدبية', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'CMP101', 'name' => 'الحاسوب', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'ENG101', 'name' => 'اللغة الإنجليزية', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
        ];

        foreach ($year1Courses as $c) {
            $isSingle = ($c['hours'] === 1);
            Course::firstOrCreate(
                [
                    'study_year_id' => $studyYears[1]->id,
                    'department_id' => $deptDawah->id,
                    'semester' => 1,
                    'code' => $c['code'],
                ],
                [
                    'name' => $c['name'],
                    'credit_hours' => $c['hours'],
                    'weekly_hours' => $c['hours'],
                    'assessment_system' => 'SEMESTER_SYSTEM',
                    'max_coursework_grade' => $isSingle ? 6.00 : 12.00,
                    'max_midterm_grade' => $isSingle ? 2.00 : 4.00,
                    'max_final_grade' => $isSingle ? 14.00 : 28.00,
                    'pass_grade' => $isSingle ? 20.00 : 40.00,
                    'max_score' => $c['max'],
                    'pass_min_score' => $c['pass'],
                    'second_round_max' => $c['resit'],
                    'is_active' => true,
                ]
            );
        }

        // السنة الثانية: نظام فصلي
        $year2Courses = [
            ['code' => 'QRN201', 'name' => 'القرآن وأحكام التجويد', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'TAF201', 'name' => 'التفسير', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'AQD201', 'name' => 'العقيدة', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'FQH201', 'name' => 'الفقه', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'USL201', 'name' => 'أصول الفقه', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'HAD201', 'name' => 'علوم الحديث', 'hours' => 1, 'max' => 40.00, 'pass' => 20.00, 'resit' => 28.00],
            ['code' => 'DAW201', 'name' => 'منهج الدعوة', 'hours' => 1, 'max' => 40.00, 'pass' => 20.00, 'resit' => 28.00],
            ['code' => 'HIS201', 'name' => 'التاريخ (عصر الخلفاء الراشدين)', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'LNG201', 'name' => 'الدراسات اللغوية', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'LIT201', 'name' => 'الدراسات الأدبية', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'CMP201', 'name' => 'الحاسوب', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
            ['code' => 'ENG201', 'name' => 'اللغة الإنجليزية', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 56.00],
        ];

        foreach ($year2Courses as $c) {
            $isSingle = ($c['hours'] === 1);
            Course::firstOrCreate(
                [
                    'study_year_id' => $studyYears[2]->id,
                    'department_id' => $deptDawah->id,
                    'semester' => 1,
                    'code' => $c['code'],
                ],
                [
                    'name' => $c['name'],
                    'credit_hours' => $c['hours'],
                    'weekly_hours' => $c['hours'],
                    'assessment_system' => 'SEMESTER_SYSTEM',
                    'max_coursework_grade' => $isSingle ? 6.00 : 12.00,
                    'max_midterm_grade' => $isSingle ? 2.00 : 4.00,
                    'max_final_grade' => $isSingle ? 14.00 : 28.00,
                    'pass_grade' => $isSingle ? 20.00 : 40.00,
                    'max_score' => $c['max'],
                    'pass_min_score' => $c['pass'],
                    'second_round_max' => $c['resit'],
                    'is_active' => true,
                ]
            );
        }

        // السنة الثالثة: سنة التخرج وشهادة إتمام المرحلة (نظام فترتين وامتحان نهائي)
        $year3Courses = [
            ['code' => 'QRN301', 'name' => 'القرآن وأحكام التجويد', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
            ['code' => 'TAF301', 'name' => 'التفسير', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
            ['code' => 'AQD301', 'name' => 'العقيدة', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
            ['code' => 'FQH301', 'name' => 'الفقه', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
            ['code' => 'USL301', 'name' => 'أصول الفقه', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
            ['code' => 'HAD301', 'name' => 'علوم الحديث', 'hours' => 1, 'max' => 40.00, 'pass' => 20.00, 'resit' => 24.00],
            ['code' => 'DAW301', 'name' => 'منهج الدعوة', 'hours' => 1, 'max' => 40.00, 'pass' => 20.00, 'resit' => 24.00],
            ['code' => 'HIS301', 'name' => 'التاريخ (الخلافة الأموية والعباسية)', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
            ['code' => 'LNG301', 'name' => 'الدراسات اللغوية', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
            ['code' => 'LIT301', 'name' => 'الدراسات الأدبية', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
            ['code' => 'CMP301', 'name' => 'الحاسوب', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
            ['code' => 'ENG301', 'name' => 'اللغة الإنجليزية', 'hours' => 2, 'max' => 80.00, 'pass' => 40.00, 'resit' => 48.00],
        ];

        foreach ($year3Courses as $c) {
            $isSingle = ($c['hours'] === 1);
            Course::firstOrCreate(
                [
                    'study_year_id' => $studyYears[3]->id,
                    'department_id' => $deptDawah->id,
                    'semester' => 1,
                    'code' => $c['code'],
                ],
                [
                    'name' => $c['name'],
                    'credit_hours' => $c['hours'],
                    'weekly_hours' => $c['hours'],
                    'assessment_system' => 'ANNUAL_PERIODS_SYSTEM',
                    'max_coursework_grade' => $isSingle ? 5.00 : 10.00, // أعمال الفترة
                    'max_midterm_grade' => $isSingle ? 3.00 : 6.00,     // امتحان الفترة
                    'max_final_grade' => $isSingle ? 24.00 : 48.00,     // امتحان نهاية العام
                    'pass_grade' => $isSingle ? 20.00 : 40.00,
                    'max_score' => $c['max'],
                    'pass_min_score' => $c['pass'],
                    'second_round_max' => $c['resit'],
                    'is_active' => true,
                ]
            );
        }

        // 6. Users representing the official administrative roles
        $initialPasswordPlain = env('SEED_DEFAULT_PASSWORD')
            ?: (app()->environment('testing') ? 'Initial@Pass2026' : Str::password(18, true, true, true, false));
        $defaultPassword = Hash::make($initialPasswordPlain);

        $usersData = [
            [
                'name' => 'الشيخ الدكتور / المدير العام للمعهد التخصصي',
                'email' => 'admin@iiis.sch.ly',
                'role_id' => $roles['super_admin']->id,
                'branch_id' => null,
                'national_id' => '119780000001',
                'phone' => '091-0000001',
                'password' => $defaultPassword,
                'must_change_password' => true,
            ],
            [
                'name' => 'الأستاذ / رئيس قسم الدراسة والامتحانات بالإدارة العامة',
                'email' => 'exams.hq@iiis.sch.ly',
                'role_id' => $roles['hq_exams_director']->id,
                'branch_id' => null,
                'national_id' => '119820000002',
                'phone' => '091-0000002',
                'password' => $defaultPassword,
                'must_change_password' => true,
            ],
            [
                'name' => 'الأستاذ / رئيس قسم شؤون الطلبة بالإدارة المركزية',
                'email' => 'students.hq@iiis.sch.ly',
                'role_id' => $roles['hq_student_affairs']->id,
                'branch_id' => null,
                'national_id' => '119850000003',
                'phone' => '091-0000003',
                'password' => $defaultPassword,
                'must_change_password' => true,
            ],
            [
                'name' => 'الأستاذ / مدير مكتب المعلومات والتوثيق والمنظومة',
                'email' => 'documentation@iiis.sch.ly',
                'role_id' => $roles['hq_documentation_info']->id,
                'branch_id' => null,
                'national_id' => '119840000004',
                'phone' => '091-0000004',
                'password' => $defaultPassword,
                'must_change_password' => true,
            ],
            [
                'name' => 'الشيخ / مدير إدارة الفروع والمعاهد الدينية',
                'email' => 'branches.director@iiis.sch.ly',
                'role_id' => $roles['branches_director']->id,
                'branch_id' => null,
                'national_id' => '119790000005',
                'phone' => '091-0000005',
                'password' => $defaultPassword,
                'must_change_password' => true,
            ],
            [
                'name' => 'الشيخ / مدير معهد فرع طرابلس المركزي',
                'email' => 'manager.tip@iiis.sch.ly',
                'role_id' => $roles['branch_manager']->id,
                'branch_id' => $branches['01']->id,
                'national_id' => '119800000011',
                'phone' => '092-0000011',
                'password' => $defaultPassword,
                'must_change_password' => true,
            ],
            [
                'name' => 'الأستاذ / رئيس قسم الدراسة والامتحانات بفرع طرابلس',
                'email' => 'exams.tip@iiis.sch.ly',
                'role_id' => $roles['branch_exams_officer']->id,
                'branch_id' => $branches['01']->id,
                'national_id' => '119880000012',
                'phone' => '092-0000012',
                'password' => $defaultPassword,
                'must_change_password' => true,
            ],
            [
                'name' => 'الأستاذ / رئيس قسم شؤون الطلبة بفرع طرابلس',
                'email' => 'registrar.tip@iiis.sch.ly',
                'role_id' => $roles['branch_registrar']->id,
                'branch_id' => $branches['01']->id,
                'national_id' => '119900000013',
                'phone' => '092-0000013',
                'password' => $defaultPassword,
                'must_change_password' => true,
            ],
        ];

        $createdUsers = [];
        foreach ($usersData as $u) {
            $createdUsers[] = User::updateOrCreate(['email' => $u['email']], $u);
        }

        // 7. Operational Windows (Active)
        OperationalWindow::firstOrCreate(
            ['academic_year_id' => $currentYear->id, 'window_type' => 'REGISTRATION'],
            [
                'title' => 'فترة قبول وتسجيل الطلاب الجدد للعام 2026/2027م - شُعبة الدعوة وأصول الدين',
                'start_at' => Carbon::now()->subDays(5),
                'end_at' => Carbon::now()->addDays(25),
                'is_active' => true,
                'created_by' => $createdUsers[0]->id,
            ]
        );

        OperationalWindow::firstOrCreate(
            ['academic_year_id' => $currentYear->id, 'window_type' => 'S1_COURSEWORK'],
            [
                'title' => 'فترة رصد أعمال السنة والتطبيقات التحريرية والامتحانات النصفية',
                'start_at' => Carbon::now()->subDays(2),
                'end_at' => Carbon::now()->addDays(40),
                'is_active' => true,
                'created_by' => $createdUsers[1]->id,
            ]
        );

        // Remaining window types are provisioned disabled; they are never opened by seeding.
        OperationalWindow::provisionMissingForYear($currentYear->id, $createdUsers[0]->id);

        // 8. Enrolled Students across Study Years
        $studentsData = [
            // السنة الأولى
            [
                'academic_number' => '2026101001',
                'national_id' => '120050011223',
                'branch_id' => $branches['01']->id,
                'department_id' => $deptDawah->id,
                'current_study_year_id' => $studyYears[1]->id,
                'first_name' => 'عمر',
                'father_name' => 'المختار',
                'grandfather_name' => 'أحمد',
                'family_name' => 'الطرابلسي',
                'mother_name' => 'فاطمة صالح',
                'gender' => 'MALE',
                'birth_date' => '2008-04-15',
                'birth_place' => 'طرابلس',
                'nationality' => 'ليبي',
                'phone' => '091-2345671',
                'guardian_phone' => '092-2345671',
                'study_type' => 'REGULAR',
                'academic_status' => 'ENROLLED_ACTIVE',
                'enrolled_academic_year_id' => $currentYear->id,
            ],
            [
                'academic_number' => '2026101002',
                'national_id' => '120050011224',
                'branch_id' => $branches['01']->id,
                'department_id' => $deptDawah->id,
                'current_study_year_id' => $studyYears[1]->id,
                'first_name' => 'عبد الرحمن',
                'father_name' => 'محمد',
                'grandfather_name' => 'علي',
                'family_name' => 'البوسيفي',
                'mother_name' => 'مريم مسعود',
                'gender' => 'MALE',
                'birth_date' => '2008-07-20',
                'birth_place' => 'غريان',
                'nationality' => 'ليبي',
                'phone' => '091-2345672',
                'guardian_phone' => '092-2345672',
                'study_type' => 'REGULAR',
                'academic_status' => 'ENROLLED_ACTIVE',
                'enrolled_academic_year_id' => $currentYear->id,
            ],
            // السنة الثانية
            [
                'academic_number' => '2026102001',
                'national_id' => '120040011225',
                'branch_id' => $branches['01']->id,
                'department_id' => $deptDawah->id,
                'current_study_year_id' => $studyYears[2]->id,
                'first_name' => 'أسامة',
                'father_name' => 'سالم',
                'grandfather_name' => 'مصطفى',
                'family_name' => 'الزوي',
                'mother_name' => 'عائشة نوري',
                'gender' => 'MALE',
                'birth_date' => '2007-03-10',
                'birth_place' => 'بنغازي',
                'nationality' => 'ليبي',
                'phone' => '091-2345673',
                'guardian_phone' => '092-2345673',
                'study_type' => 'REGULAR',
                'academic_status' => 'ENROLLED_ACTIVE',
                'enrolled_academic_year_id' => $currentYear->id,
            ],
            // السنة الثالثة (شهادة إتمام المرحلة)
            [
                'academic_number' => '2026103001',
                'national_id' => '120030011226',
                'branch_id' => $branches['01']->id,
                'department_id' => $deptDawah->id,
                'current_study_year_id' => $studyYears[3]->id,
                'first_name' => 'إبراهيم',
                'father_name' => 'المهدي',
                'grandfather_name' => 'خالد',
                'family_name' => 'الفيتوري',
                'mother_name' => 'زينب محمود',
                'gender' => 'MALE',
                'birth_date' => '2006-09-05',
                'birth_place' => 'مصراتة',
                'nationality' => 'ليبي',
                'phone' => '091-2345674',
                'guardian_phone' => '092-2345674',
                'study_type' => 'REGULAR',
                'academic_status' => 'ENROLLED_ACTIVE',
                'enrolled_academic_year_id' => $currentYear->id,
            ],
            [
                'academic_number' => '2026103002',
                'national_id' => '120030011227',
                'branch_id' => $branches['01']->id,
                'department_id' => $deptDawah->id,
                'current_study_year_id' => $studyYears[3]->id,
                'first_name' => 'صهيب',
                'father_name' => 'طارق',
                'grandfather_name' => 'رمضان',
                'family_name' => 'الورفلي',
                'mother_name' => 'سعاد خليفة',
                'gender' => 'MALE',
                'birth_date' => '2006-11-12',
                'birth_place' => 'طرابلس',
                'nationality' => 'ليبي',
                'phone' => '091-2345675',
                'guardian_phone' => '092-2345675',
                'study_type' => 'REGULAR',
                'academic_status' => 'ENROLLED_ACTIVE',
                'enrolled_academic_year_id' => $currentYear->id,
            ],
        ];

        foreach ($studentsData as $st) {
            \App\Models\Student::firstOrCreate(['academic_number' => $st['academic_number']], $st);
        }
    }
}
