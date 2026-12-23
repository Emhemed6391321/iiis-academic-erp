{{-- 010: a new teacher's file, or the edit of one ($teacher). --}}
@extends('teachers._layout', ['active' => 'list'])
@section('title', $teacher ? 'تعديل ملف معلم' : 'إضافة معلم')

@section('content')
<div x-data="pageFn()">
    @include('teachers._messages')
    @include('partials.page-guide', ['key' => 'teachers.form', 'steps' => [
        'اكتب رقم الهوية أولاً؛ تظهر رسالة إذا كان المعلم مسجلاً.',
        'الحقول ذات العلامة * مطلوبة.',
        $teacher ? 'اكتب سبب التعديل ثم احفظ. تغيير الاسم أو الهوية أو الميلاد أو الجنسية يلغي توثيق الملف حتى تراجعه الإدارة العامة.' : 'بعد الحفظ أضف المؤهلات والمستندات من ملف المعلم.',
    ]])

    <form @submit.prevent="save()">
        <div class="card">
            <h2>البيانات الشخصية</h2>
            <div class="grid3">
                <label><span>رقم الهوية <span class="req">*</span></span>
                    <input type="text" class="ltr" x-model="form.identity_number" @change="checkIdentity()" required maxlength="30">
                </label>
                <label><span>الجنسية <span class="req">*</span></span>
                    <input type="text" x-model="form.nationality" @change="checkIdentity()" required maxlength="60">
                </label>
                <label><span>الاسم الكامل <span class="req">*</span></span>
                    <input type="text" x-model="form.full_name" required maxlength="150">
                </label>
                <label><span>الجنس <span class="req">*</span></span>
                    <select x-model="form.gender" required>
                        <option value="">اختر</option>
                        @foreach (config('teachers.genders') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
                <label>تاريخ الميلاد <input type="date" x-model="form.birth_date"></label>
                <label>الحالة الاجتماعية
                    <select x-model="form.marital_status">
                        <option value="">غير محددة</option>
                        @foreach (config('teachers.marital_statuses') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
            </div>
            <div class="msg" role="status" x-show="identity && identity.message" x-cloak :class="identity && identity.exists ? 'warn' : 'err'">
                <span x-text="identity ? identity.message : ''"></span>
                <a x-show="identity && identity.teacher_id" :href="identity ? '/teachers/' + identity.teacher_id : '#'">فتح الملف</a>
            </div>
        </div>

        <div class="card">
            <h2>الاتصال والطوارئ</h2>
            <div class="grid3">
                <label><span>الهاتف <span class="req">*</span></span><input type="tel" class="ltr" x-model="form.phone" required maxlength="20"></label>
                <label>الهاتف الثاني <input type="tel" class="ltr" x-model="form.phone_alt" maxlength="20"></label>
                <label>البريد الإلكتروني <input type="email" class="ltr" x-model="form.email" maxlength="150"></label>
                <label class="wide">العنوان <input type="text" x-model="form.address" maxlength="255"></label>
                <label>اسم جهة الطوارئ <input type="text" x-model="form.emergency_name" maxlength="150"></label>
                <label>صلة القرابة <input type="text" x-model="form.emergency_relation" maxlength="60"></label>
                <label>هاتف الطوارئ <input type="tel" class="ltr" x-model="form.emergency_phone" maxlength="20"></label>
            </div>
        </div>

        <div class="card">
            <h2>البيانات الوظيفية</h2>
            <div class="grid3">
                @if (! $teacher && $central)
                    <label><span>الفرع <span class="req">*</span></span>
                        <select x-model="form.branch_id" required>
                            <option value="">اختر</option>
                            @foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                        </select>
                    </label>
                @endif
                <label><span>المسمى الوظيفي <span class="req">*</span></span>
                    <select x-model="form.job_title" required>
                        @foreach (config('teachers.job_titles') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
                <label><span>نوع التعاقد <span class="req">*</span></span>
                    <select x-model="form.contract_type" required>
                        @foreach (config('teachers.contract_types') as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
                    </select>
                </label>
                <label>التخصص <input type="text" x-model="form.specialization" maxlength="150"></label>
                <label>تاريخ التعيين <input type="date" x-model="form.appointment_date"></label>
                <label>تاريخ مباشرة العمل <input type="date" x-model="form.service_start_date"></label>
                <label>سنوات الخدمة خارج المعهد <input type="number" min="0" max="60" x-model="form.external_service_years"></label>
                <label>النصاب الأسبوعي <input type="number" min="1" max="40" x-model="form.weekly_quota" placeholder="النصاب العام"></label>
                <label class="wide">الخبرات السابقة <textarea x-model="form.previous_experience" maxlength="2000"></textarea></label>
                @if ($teacher)
                    <label class="wide"><span>سبب التعديل <span class="req">*</span></span><textarea x-model="form.reason" required minlength="5" maxlength="500"></textarea></label>
                @endif
            </div>
        </div>

        <div class="row-actions">
            <button class="btn" :disabled="busy">حفظ</button>
            <a class="btn sec" href="{{ $teacher ? '/teachers/' . $teacher['id'] : '/teachers/list' }}">إلغاء</a>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
window.pageFn = function () {
    const teacher = @js($teacher);
    const form = {
        branch_id: '', full_name: '', gender: '', birth_date: '', nationality: 'ليبي', identity_number: '', marital_status: '', phone: '', phone_alt: '',
        email: '', address: '', emergency_name: '', emergency_relation: '', emergency_phone: '', specialization: '', appointment_date: '',
        service_start_date: '', external_service_years: 0, previous_experience: '', weekly_quota: '', job_title: 'TEACHER', contract_type: 'APPOINTED', reason: '',
    };
    if (teacher) {
        Object.keys(form).forEach(k => { if (teacher[k] !== undefined && teacher[k] !== null) { form[k] = teacher[k]; } });
        delete form.branch_id;
        form.updated_at = teacher.updated_at; // the server refuses the save if the file changed since this page opened
    }
    return {
        ...teachersPage(),
        form: form,
        identity: null,
        async checkIdentity() {
            if (!this.form.identity_number) { this.identity = null; return; }
            try {
                this.identity = await TeachersApi.get('/identity-check', { identity_number: this.form.identity_number, nationality: this.form.nationality, except: teacher ? teacher.id : '' });
                this.form.identity_number = this.identity.normalized;
            } catch (e) { this.identity = null; } // the save checks again
        },
        save() {
            return this.run(async () => {
                const saved = teacher ? await TeachersApi.put('/' + teacher.id, this.form) : await TeachersApi.post('', this.form);
                window.location.href = '/teachers/' + saved.id;
            });
        },
    };
};
</script>
@endpush
