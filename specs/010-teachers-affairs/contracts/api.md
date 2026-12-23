# API and page contract of the teachers department

Base `/api/v1/teachers` (routes/teachers.php). Success `{success:true,status:'success',message,data}`; refusal is the envelope of `TeachersException`.
Every date is `Y-m-d`, every time `HH:MM`, weekday 0 = Sunday. Codes and labels: `config/teachers.php`; responses carry the code and, beside it, `<field>_label`.
Ids of another branch answer 404 through the model scopes: look records up with `Model::query()->findOrFail()` / `->find()` and never with `withoutGlobalScopes()` on a request id.

## A. Teacher files — TeacherController, TeacherFileController, TeacherImportController, TeacherPagesController
- `GET /` list. Query: branch_id, status (default ACTIVE), q, job_title, contract_type, gender, verified (0|1), page, per_page (≤100, default 25).
  `{items:[row],total,page,pages}`; row: id,file_number,full_name,gender,gender_label,specialization,branch_id,branch_name,job_title(_label),contract_type(_label),status(_label),is_verified,is_primary_here,additional_branches:[name],can_edit and, ONLY for holders of `teachers.view`, identity_number, phone.
  `mode=pick&branch_id=`: active teachers working in that branch, `{items:[{id,full_name,file_number,specialization}]}`, no pages (used by the timetable, reserve and movement screens).
  job_title/contract_type come from the open primary posting (last posting for an ended teacher).
- `GET /identity-check?nationality=&identity_number=&except=` → `{normalized, valid, message, exists, in_my_branch, teacher_id|null}`; name/id only when the file is visible to the user.
- `POST /` create: branch_id (central user), full_name, gender, birth_date, nationality, identity_number, marital_status, phone, phone_alt, email, address, emergency_*, specialization, appointment_date, service_start_date, external_service_years, previous_experience, weekly_quota, job_title, contract_type. → `{id,file_number}`. File number `T-00001` via SerialNumberAllocator. Opens the primary posting (start = service_start_date ?? today).
- `GET /{id}` → `{teacher:{…all fields, labels, age, service_years, effective_quota}, postings, qualifications, documents, notes (only with teachers.notes, else null), assignments (current year, open), timetable_count, movements, missing:[label], can:{edit,verify,end,reinstate,notes,move}, open_lessons}`.
- `PUT /{id}` same fields minus branch + `reason` (required) + `updated_at` as read (409 when someone else saved meanwhile). job_title/contract_type update the open primary posting. FR-05.
- `POST /{id}/verify`; `POST /{id}/end-service {end_reason,ended_on,notes,reason}` (refused while a movement is open, and with `work_after_end` when the teacher was recorded present or covered a lesson after ended_on; ended_on ≤ today); `POST /{id}/reinstate {branch_id,job_title,contract_type,start_date,reason}`; `GET /{id}/log` (audit rows of entity `teacher`: at, by, event_label, changes, reason).
- Qualifications `POST /{id}/qualifications`, `PUT …/{item}`, `POST …/{item}/cancel {reason}`; documents `POST /{id}/documents` (multipart file, doc_type, title), `GET …/{item}` (decrypted inline stream, no-store); notes `POST /{id}/notes {kind,body}`, `POST …/{item}/cancel {reason}`.
- Import: `GET /import/template` xlsx; `POST /import/check` (file) → `{rows:[{line,values,errors:[…]}],valid,invalid}` writes nothing; `POST /import` (file) all-or-nothing, max 500 rows. `GET /export` xlsx of the filtered list (same filters), audited.
- Pages: list, new/edit (one form view), show (sub-tabs), import, print (`teachers.print.file`).

## B. Movements — MovementController, MovementPagesController, service TeacherMovementService
- `GET /movements?status=&type=&q=&page=&box=&branch_id=` a teacher the viewer may not see is shown as «معلم من فرع آخر». box: `todo` (needs this user's decision), `open`, `all`. row: id,number,teacher{ id,full_name,file_number },type,from_branch,to_branch,status,reason,is_direct,requested_by,requested_at,central_*,receiver_*,cancel_*,effective_on,open_lessons,can:{decide,receive,cancel}.
- `GET /movements/lookup?identity_number=` exact match, for ADDITIONAL: `{found, already_here, open_request}` — never a name for a teacher outside the user's branch; central user also gets teacher_id, full_name, branch_name.
- `POST /movements {type, teacher_id | identity_number, to_branch_id | from_branch_id, reason, direct}`:
  TRANSFER by the primary branch (to_branch_id) → PENDING_CENTRAL → approve → PENDING_RECEIVER → accept → COMPLETED.
  ADDITIONAL by the receiving branch (identity_number, to = own branch) → PENDING_CENTRAL → approve → COMPLETED.
  END_ADDITIONAL (teacher_id, from_branch_id = the additional branch; to_branch_id = the primary) by either branch → PENDING_CENTRAL → approve → COMPLETED.
  Holder of `teachers.transfers.decide` with global scope: always `is_direct`, completed at once for every type.
  Refused: ended teacher, open request, same branch, already posted there (TRANSFER to a branch with an additional posting is allowed and promotes it), transfer window closed for a branch TRANSFER.
- `POST /movements/{id}/decide {decision: approve|reject, notes}` (notes required on reject); `/receive` same shape, only the receiving branch of a PENDING_RECEIVER; `/cancel {reason}` by the requesting branch before the central decision, or by the general administration while open.
- State is re-read under `lockForUpdate` inside the transaction; a second click answers 409.
- Pages: movements (tabs todo/open/all + request dialog), print (`teachers.print.movement`).

## C. Timetable — PeriodController, TeachingClassController, AssignmentController, TimetableController, TimetablePagesController, service TimetableService
- `GET /periods?branch_id=` → `{items:[{id,period_no,start_time,end_time,is_active}],can_manage}`; `PUT /periods {branch_id, items:[{period_no,start_time,end_time,is_active}]}` whole list (1..12, end > start, no overlaps, ascending). A period with open lessons cannot be deactivated or dropped; a dropped number becomes inactive. A time change that makes a teacher overlap in another branch is refused naming the teacher.
- `GET /classes?branch_id=&year_id=` → `{items:[{id,name,study_year_id,study_year,department_id,department,gender_type,room,is_active,assigned_periods,scheduled}],can_manage}`; `POST /classes`, `PUT /classes/{id}`. A class with open lessons cannot be deactivated; its study year/department cannot change once it has assignments.
- `GET /assignments?branch_id=&year_id=&class_id=&teacher_id=` → `{items:[{id,class,course{id,name,code,weekly_hours},teacher{id,full_name},weekly_periods,scheduled,started_on,ended_on,active}], courses:[of the class's year/study year/department when class_id is given], can_manage}`.
  `POST /assignments {teaching_class_id,course_id,teacher_id,weekly_periods}`: course must belong to the class's academic year, study year and department (class without department: any); teacher active with an open posting in the branch.
  `PUT /assignments/{id} {weekly_periods}` not below the scheduled count; `/end {reason}` ends its lessons; `/replace {teacher_id,reason}` new assignment + same slots for the new teacher, refused listing every conflict.
- `GET /timetable?branch_id=&year_id=&view=class|teacher&id=&date=` → `{weekdays:[{n,label}],periods,entries:[{id,weekday,period_id,class,course,teacher,assignment_id,room}],assignments:[{id,course,teacher,weekly_periods,scheduled,remaining}],can_manage}`; date (default today) shows the timetable in force that day; teacher view shows lessons of all branches with branch_name.
- `GET /timetable/slot-options?class_id=&weekday=&period_id=` → `{items:[{assignment_id,course,teacher,remaining,free,why}]}`.
- `POST /timetable {assignment_id,weekday,period_id}`; `POST /timetable/{id}/end`. Weekday must be a teaching day. Not above weekly_periods. A lesson added and ended the same day… keeps valid_to = lastLessonDay (may be before valid_from: the row then never counts).
- Conflict check: same class slot, same teacher slot, and time overlap with the teacher's open lessons in ANY branch the same weekday (withoutGlobalScopes; the message names the branch but no class or course). DB unique violations are turned into 409.
- `valid_from` = today, or the day after the last closed row of the same class slot when that row still counts today.
- Pages: classes (classes + assignments), timetable (class/teacher switch, grid), print `view=class|teacher|branch` (`teachers.print.timetable`; branch = every class, one per page).

## D. Daily work — ReserveController, AttendanceController, SubstitutionController, DailyPagesController, service SubstitutionService
- `GET /reserves?branch_id=&year_id=` → `{weekdays,periods,items:[{id,weekday,period_id,teacher}],can_manage}`; `POST /reserves {branch_id,teacher_id,weekday,period_id}` refused when the teacher has a lesson then; `POST /reserves/{id}/end`.
- `GET /attendance?branch_id=&date=` → `{date,recordable,why,items:[{teacher{id,full_name,file_number},lessons,status|null,late_minutes,notes}],summary}` everyone working in the branch on that date; `POST /attendance {branch_id,date,items:[{teacher_id,status,late_minutes,notes}]}` upsert, one audit entry for the day with the changes. An away status changed to present while an active substitution exists for that teacher/day is refused (cancel the substitution first).
- `GET /attendance/month?branch_id=&month=YYYY-MM` → `{days:[{date,weekday,label}],rows:[{teacher,marks:{date:code},totals:{PRESENT…}}]}`.
- `GET /substitutions?branch_id=&date=` → `{lessons:[{entry_id,period{id,no,start,end},class,course,absent_teacher,absence_status,substitution:null|{id,teacher,status,notes}}],summary}` the lessons of away teachers that day.
- `GET /substitutions/candidates?entry_id=&date=` → `{items:[{id,full_name,on_reserve,today_lessons,week_lessons,month_substitutions,specialization_match:false|true}]}` FR-11 across branches by time overlap; order: on reserve, then fewer substitutions this month, then fewer lessons today, then name.
- `POST /substitutions {entry_id,date,teacher_id,notes}` re-checks everything; `PUT /substitutions/{id} {status: DONE|NOT_DONE|CANCELLED|ASSIGNED,notes}`; cancelled is final (active_slot null).
- Pages: attendance (day + month switch), substitutions, reserves; prints: attendance (month sheet, landscape), substitutions (day order), reserves (weekly grid).

## E. Reports, home, settings — ReportController, SettingsController, ReportPagesController, service TeacherReports
- `GET /reports/{key}?branch_id=&year_id=&month=&from=&to=&…` → `{key,title,columns:[{key,label,num}],rows,summary:[{label,value}],filters:[names used],notes:[…]}`; `/export` the same rows as xlsx. keys: teachers, branches, load, coverage, qualifications, service, completeness, movements, additional, attendance, substitutions, duplicates.
  coverage: every course of every active class with no open assignment, or fewer lessons than its weekly_periods. duplicates (central only): same normalised name + birth date, or same phone. load: open weekly lessons vs quota: بلا حصص / أقل من النصاب / مكتمل / زيادة.
- `GET /overview?branch_id=` → `{figures:[{label,value,href}],todo:[{label,count,href}],today:{…}|null}` only what the user's permissions allow.
- `GET|PUT /settings {default_weekly_quota (1..40), transfer_window_open, reason?}`.
- Pages: home, reports (index with one line on each), report (screen), print (`teachers.print.report`), settings (general settings + lesson times editor using /periods).
