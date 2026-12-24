@extends('teachers._layout', ['active' => 'home', 'nav' => 'videos._nav'])
@section('title', $video->title)
@section('actions')
    @if ($manages)<a class="btn sec sm" href="/videos/{{ $video->id }}/edit">تعديل</a>@endif
    <a class="btn sec sm" href="/videos">كل الفيديوهات</a>
@endsection

@push('head')
<style>
    .v-page { display: grid; gap: 20px; grid-template-columns: minmax(0, 1fr) 260px; align-items: start; }
    .v-page video { width: 100%; max-height: 70vh; background: #000; border-radius: 8px; display: block; }
    .v-side .v-list { grid-template-columns: 1fr; }
    .v-text { white-space: pre-line; overflow-wrap: anywhere; }
    .v-comments { list-style: none; padding: 0; margin: 12px 0 0; }
    .v-comments li { border-top: 1px solid #e3e8ef; padding: 10px 0; }
    .v-comments li.off { opacity: .6; }
    @media (max-width: 860px) { .v-page { grid-template-columns: minmax(0, 1fr); } .v-side .v-list { grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); } }
</style>
@endpush

@section('content')
<div class="v-page" x-data="videoPage()">
    <div>
        <div class="msg err" role="alert" x-ref="error" x-show="error" x-text="error" x-cloak></div>
        @if ($video->ready_at === null)
            <p class="msg warn">لم يكتمل رفع هذا الفيديو. <a href="/videos/{{ $video->id }}/edit">إكمال الرفع</a></p>
        @else
            @if (! $video->is_active)<p class="msg warn">هذا الفيديو موقوف، ولا يراه غير من يدير القسم.</p>@endif
            <video x-ref="player" src="/videos/{{ $video->id }}/stream" controls controlslist="nodownload" preload="metadata" playsinline oncontextmenu="return false"
                   @if ($video->poster_path) poster="/videos/{{ $video->id }}/poster?v={{ $video->updated_at->timestamp }}" @endif
                   x-on:playing="playing()" x-on:pause="report()" x-on:ended="report()" x-on:error="error = 'تعذر تشغيل الفيديو. تحقق من الاتصال ثم حدّث الصفحة.'"></video>
        @endif
        <div class="bar" style="margin-top: 10px">
            <span class="small">{{ $video->classLabel() }} · {{ (int) $video->plays }} مشاهدة · <span class="ltr">{{ $video->created_at->format('Y-m-d') }}</span></span>
            <button type="button" class="btn sm" :class="liked ? '' : 'sec'" :aria-pressed="liked" @click="like()"><span x-text="liked ? 'أعجبك' : 'أعجبني'"></span> (<span x-text="likes"></span>)</button>
        </div>
        @if ($video->description)<p class="card v-text">{{ $video->description }}</p>@endif

        <section class="card" aria-labelledby="v-comments">
            <h2 id="v-comments">التعليقات</h2>
            <form @submit.prevent="send()">
                <label>تعليقك <textarea x-model="body" maxlength="1000" required></textarea></label>
                <button class="btn sm" style="margin-top: 8px" :disabled="sending">إرسال</button>
            </form>
            <ul class="v-comments">
                <template x-for="c in comments" :key="c.id">
                    <li :class="c.hidden && 'off'">
                        <div class="bar" style="margin: 0"><span><strong x-text="c.name"></strong> <span class="small ltr" x-text="c.at"></span> <span class="tag" x-show="c.hidden">مخفي عن الموظفين</span></span>
                            @if ($manages)<button type="button" class="btn sec sm" @click="hide(c)" x-text="c.hidden ? 'إظهار' : 'إخفاء'"></button>@endif
                        </div>
                        <div class="v-text" x-text="c.body"></div>
                    </li>
                </template>
            </ul>
            <p class="small" x-show="comments.length === 0">لا توجد تعليقات.</p>
        </section>
    </div>
    <aside class="v-side">
        <h2>ذات صلة</h2>
        <div class="v-list">
            @forelse ($related as $v)
                @include('videos._card', ['v' => $v, 'percent' => 0])
            @empty
                <p class="small">لا توجد فيديوهات أخرى في هذا التصنيف.</p>
            @endforelse
        </div>
    </aside>
</div>
@endsection

@push('scripts')
@include('videos._api')
<script>
function videoPage() {
    var page = '/videos/{{ $video->id }}';
    return {
        liked: @js($liked), likes: @js($video->likes_count), comments: @js($comments), body: '', sending: false, error: '',
        started: false, sent: '',

        init() {
            setInterval(() => { if (this.$refs.player && !this.$refs.player.paused) { this.report(); } }, 30000);
            window.addEventListener('pagehide', () => this.report());
        },
        playing() { if (!this.started) { this.started = true; this.report(true); } },
        /* 100 marks: which hundredths of the video really played (the browser keeps the played ranges) */
        marks() {
            var v = this.$refs.player, out = '';
            for (var i = 0; i < 100; i++) {
                var t = (i + .5) / 100 * v.duration, hit = false;
                for (var r = 0; r < v.played.length && !hit; r++) { hit = v.played.start(r) <= t && t <= v.played.end(r); }
                out += hit ? '1' : '0';
            }
            return out;
        },
        report(first) {
            if (!this.started || !this.$refs.player.duration) { return; }
            var marks = this.marks();
            if (!first && marks === this.sent) { return; }
            this.sent = marks;
            VideosApi(page + '/progress', { watched: marks, started: first ? 1 : 0 }, true).catch(() => { this.sent = ''; });
        },
        async run(work) { this.error = ''; try { await work(); } catch (e) { this.error = e.message; this.$nextTick(() => this.$refs.error.scrollIntoView({ block: 'center' })); } },
        like() { return this.run(async () => { var r = await VideosApi(page + '/like', { like: this.liked ? 0 : 1 }); this.liked = !this.liked; this.likes = r.likes; }); },
        async send() {
            if (this.sending) { return; }
            this.sending = true;
            await this.run(async () => { var r = await VideosApi(page + '/comments', { body: this.body }); this.comments.unshift(r.comment); this.body = ''; });
            this.sending = false;
        },
        hide(c) { return this.run(async () => { c.hidden = (await VideosApi('/videos/comments/' + c.id + '/hide', { hide: c.hidden ? 0 : 1 })).hidden; }); },
    };
}
</script>
@endpush
