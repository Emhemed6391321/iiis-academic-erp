# Year selector inventory (T042, risk R-7)

Historical seeded years (`is_historical = 1`, 2015-2016 .. 2025-2026, 2027-2028) must not reach an existing year picker.
Every query that fills a picker or chooses a default year uses `AcademicYear::selectable()` (`is_historical = 0`).

| File | Line query (after change) | Purpose |
|---|---|---|
| app/Http/Controllers/Api/SettingsController.php | `selectable()->orderBy('id','desc')->get()` (settings page list) | year picker |
| app/Http/Controllers/Api/SettingsController.php | `selectable()->where('id','!=',$newYear->id)` (createYear copy source fallback) | default source |
| app/Http/Controllers/Api/CourseController.php (x2) | `selectable()->select('id','name','code','is_current')` | course year picker |
| app/Http/Controllers/Api/AcademicStructureController.php (x2) | `selectable()->orderBy('id','desc')` | structure year list and fallback |
| app/Http/Controllers/Api/StudentController.php (x3) | `selectable()->orderBy('id','desc')`, `selectable()->latest('id')` | student year list and fallback |
| app/Http/Controllers/Api/StudentFileController.php | `selectable()->orderBy('id','desc')` | file year picker |
| app/Http/Controllers/Api/StudentRegistryReportController.php | `selectable()->orderBy('id','desc')` | report year picker |
| app/Http/Controllers/Api/StudentAttendanceController.php | `selectable()->orderBy('id','desc')` | attendance year picker |
| app/Http/Controllers/Api/StudyAndExamsController.php (x2) | `selectable()->orderBy('id','desc')`, `?? selectable()->first()` | exams year picker and fallback |
| app/Providers/AppServiceProvider.php (x2) | `selectable()->orderByDesc(...)` (view composer list and fallback) | shared sidebar selector |
| routes/web.php | `selectable()->orderBy('id','desc')` | dashboard selector |

Not changed (they resolve the current year by `is_current`, never by list order): `AbsenceCalculationEngineService`,
`MetricsCacheService`, `AdmissionRulesService`, `CheckOperationalWindow`, `EnsureActiveAcademicYear`, `RegistrationRoutingService`,
`StudentAttendanceController` (`where('is_current', true)`), console commands `InitializeOperationalWindows` and `MonitorAbsenceThresholds`.
Those only read the mirror flag, which the single writer keeps equal to `lifecycle`.

Open item: `StudyAndExamsController` queries `is_active` on `academic_years`, a column that does not exist (pre-existing); left as is.
