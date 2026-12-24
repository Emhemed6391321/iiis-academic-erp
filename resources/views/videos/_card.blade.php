<a class="v-card" href="/videos/{{ $v->id }}">
    <span class="v-pic">
        @if ($v->poster_path)<img src="/videos/{{ $v->id }}/poster?v={{ $v->updated_at->timestamp }}" alt="" loading="lazy">@endif
        <i>{{ $v->length() }}</i>
        @if (! empty($percent))<u style="width: {{ $percent }}%" title="شاهدت {{ $percent }}%"></u>@endif
    </span>
    <b>{{ $v->title }}</b>
    <span class="small">{{ $v->classLabel() }}@isset ($v->plays) · {{ $v->plays }} مشاهدة @endisset</span>
</a>
