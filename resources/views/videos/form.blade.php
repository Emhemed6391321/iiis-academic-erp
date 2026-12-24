@php($ready = $video !== null && $video->ready_at !== null)
@extends('teachers._layout', ['active' => $video === null ? 'new' : 'manage', 'nav' => 'videos._nav'])
@section('title', $video === null ? 'فيديو جديد' : ($ready ? 'تعديل فيديو' : 'إكمال رفع فيديو'))

@section('content')
<div x-data="videoForm()">
    @if ($video === null)
        @include('partials.page-guide', ['key' => 'videos.new', 'steps' => [
            'اكتب العنوان واختر المقرر أو «تدريب للموظفين».',
            'اختر ملف الفيديو: MP4 بترميز H.264، ولا يزيد على ' . config('videos.max_file_mb') . ' ميغابايت.',
            'اضغط «حفظ ورفع» واترك الصفحة مفتوحة حتى يكتمل الرفع.',
        ], 'tips' => ['إذا انقطع الرفع فافتح الفيديو من «الإدارة» واختر الملف نفسه، فيكمل من حيث توقف.', 'احتفظ بالملف الأصلي عندك: الفيديوهات لا تدخل في النسخة الاحتياطية اليومية.']])
    @endif
    <div class="msg err" role="alert" x-show="error" x-text="error" x-cloak></div>
    <div class="msg okm" role="status" x-show="notice" x-text="notice" x-cloak></div>

    <form class="card" x-ref="form" @submit.prevent="save()">
        <fieldset :disabled="busy" style="border: 0; padding: 0; margin: 0; min-width: 0">
        <div class="grid2">
            <label class="wide"><span>عنوان الفيديو <span class="req">*</span></span> <input type="text" name="title" maxlength="150" required value="{{ $video?->title }}"></label>
            <label class="wide">الوصف <textarea name="description" maxlength="3000">{{ $video?->description }}</textarea></label>
            <label><span>التصنيف <span class="req">*</span></span>
                <select name="class" required>
                    <option value="">اختر المقرر</option>
                    <option value="training" @selected($video !== null && $video->subject_id === null)>تدريب للموظفين</option>
                    @foreach ($years as $subjects)
                        <optgroup label="{{ $subjects->first()->studyYear->name }}">
                            @foreach ($subjects as $subject)
                                <option value="{{ $subject->id }}" @selected($video?->subject_id === $subject->id)>{{ $subject->default_name }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
            </label>
            @unless ($ready)
                <label><span>ملف الفيديو (MP4) @if ($video === null)<span class="req">*</span>@endif</span> <input type="file" x-ref="file" accept="video/mp4,.mp4" @if ($video === null) required @endif></label>
            @endunless
            <label>صورة الغلاف <input type="file" name="poster" accept="image/jpeg,image/png,image/webp">
                <span class="small">{{ $video?->poster_path ? 'اتركها فارغة لتبقى الصورة الحالية.' : 'اختيارية. إن تُركت أُخذت لقطة من الفيديو.' }}</span></label>
            @if ($video !== null)
                <label class="check wide"><input type="checkbox" name="is_active" value="1" @checked($video->is_active)> معروض للموظفين. الفيديو الموقوف يبقى محفوظاً ولا يراه غير من يدير القسم.</label>
            @endif
        </div>
        <button class="btn" style="margin-top: 14px">{{ $ready ? 'حفظ' : 'حفظ ورفع' }}</button>
        </fieldset>
        <div x-show="busy && size" x-cloak style="margin-top: 14px">
            <label>يرفع الملف. لا تغلق الصفحة. <progress max="100" :value="percent()" style="width: 100%"></progress></label>
            <span class="small" x-text="percent() + '% (' + mb(received) + ' من ' + mb(size) + ' ميغابايت)' + (waiting ? '، انقطع الاتصال وتُعاد المحاولة' : '')"></span>
        </div>
    </form>
</div>
@endsection

@push('scripts')
@include('videos._api')
<script>
function videoForm() {
    var MAX = {{ config('videos.max_file_mb') }} * 1048576, PART = {{ config('videos.part_kb') }} * 1024, TRIES = 20;
    var pause = function (ms) { return new Promise(function (done) { setTimeout(done, ms); }); };

    /* Opens the file in this browser before a byte is sent: a file that does not play here would not play for the staff. */
    async function look(file) {
        var head = new Uint8Array(await file.slice(4, 8).arrayBuffer());
        if (String.fromCharCode.apply(null, head) !== 'ftyp') { throw new Error('الملف ليس فيديو MP4.'); }
        var video = document.createElement('video'), url = URL.createObjectURL(file);
        var wait = function (name) { return new Promise(function (ok, no) { video.addEventListener(name, ok, { once: true }); video.addEventListener('error', no, { once: true }); setTimeout(no, 20000); }); };
        video.muted = true; video.preload = 'auto';
        try {
            var loaded = wait('loadeddata'); video.src = url; await loaded;
            if (!video.videoWidth || !isFinite(video.duration)) { throw 0; }
            var seeked = wait('seeked'); video.currentTime = Math.min(5, video.duration / 10); await seeked;
            var canvas = document.createElement('canvas');
            canvas.width = Math.min(640, video.videoWidth); canvas.height = Math.round(canvas.width * video.videoHeight / video.videoWidth);
            canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
            return { duration: Math.max(1, Math.round(video.duration)), poster: await new Promise(function (ok) { canvas.toBlob(ok, 'image/jpeg', .8); }) };
        } catch (e) {
            throw new Error('لا يعمل هذا الملف في المتصفح. حوّله إلى MP4 بترميز H.264 ثم اختره من جديد.');
        } finally { URL.revokeObjectURL(url); video.removeAttribute('src'); }
    }

    return {
        id: @js($video?->id), busy: false, waiting: false, error: '', notice: '', size: 0, received: 0,
        init() { window.addEventListener('beforeunload', (e) => { if (this.busy && this.size) { e.preventDefault(); } }); },
        mb(bytes) { return (bytes / 1048576).toFixed(1); },
        percent() { return this.size ? Math.floor(this.received / this.size * 100) : 0; },

        async save() {
            if (this.busy) { return; }
            var fields = new FormData(this.$refs.form), file = this.$refs.file && this.$refs.file.files[0];
            this.error = this.notice = ''; this.busy = true;
            try {
                if (file && file.size > MAX) { throw new Error('حجم الملف ' + this.mb(file.size) + ' ميغابايت، والحد ' + this.mb(MAX) + '.'); }
                var info = file ? await look(file) : null;
                if (!this.id) { fields.append('is_active', 1); }
                this.id = (await VideosApi('/videos' + (this.id ? '/' + this.id : ''), fields)).id;
                if (file) { await this.upload(file, info); }
                this.size = 0;
                if (file || @js($ready)) { location.href = '/videos/' + this.id; return; }
                this.notice = 'حُفظت البيانات. اختر ملف الفيديو لإكمال الرفع.';
            } catch (e) { this.error = e.message + (this.size ? ' ما رُفع محفوظ: اضغط «حفظ ورفع» ليكمل من حيث توقف.' : ''); }
            this.busy = false; this.waiting = false; this.size = 0;
        },

        async upload(file, info) {
            var start = new FormData();
            start.append('size', file.size); start.append('duration', info.duration);
            start.append('key', [file.lastModified, file.size, file.name].join('|').slice(0, 300));
            if (info.poster) { start.append('poster', info.poster, 'poster.jpg'); }
            this.received = (await VideosApi('/videos/' + this.id + '/upload/start', start)).received;
            this.size = file.size;
            for (var failed = 0; this.received < file.size;) {
                var part = new FormData();
                part.append('offset', this.received);
                part.append('part', file.slice(this.received, this.received + PART), 'part.bin');
                try {
                    this.received = (await VideosApi('/videos/' + this.id + '/upload', part)).received;
                    failed = 0; this.waiting = false;
                } catch (e) {
                    if (!e.offline || ++failed > TRIES) { throw e; }
                    this.waiting = true;
                    await pause(Math.min(15000, failed * 2000));
                }
            }
        },
    };
}
</script>
@endpush
