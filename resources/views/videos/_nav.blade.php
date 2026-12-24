{{-- The tabs of the videos, shown to those who upload; everyone else has one page. --}}
@if (auth()->user()->hasPermission('videos.manage'))
<nav class="t-nav" aria-label="الفيديوهات">
    @foreach ([['home', '/videos', 'الفيديوهات'], ['manage', '/videos/manage', 'الإدارة'], ['new', '/videos/new', 'فيديو جديد']] as [$vKey, $vHref, $vLabel])
        <a href="{{ $vHref }}" @if (($active ?? '') === $vKey) aria-current="page" @endif>{{ $vLabel }}</a>
    @endforeach
</nav>
@endif
<style>
    .v-list { display: grid; gap: 18px 16px; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); margin-bottom: 14px; }
    .v-card { color: inherit; text-decoration: none; display: block; }
    .v-card b { display: block; font-weight: 600; margin-top: 6px; overflow-wrap: anywhere; }
    .v-card:hover b { color: var(--primary-dark); text-decoration: underline; }
    .v-pic { position: relative; display: block; aspect-ratio: 16 / 9; background: #1f2937; border-radius: 8px; overflow: hidden; }
    .v-pic img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .v-pic i { position: absolute; inset-inline-end: 6px; bottom: 6px; background: rgba(17, 24, 39, .85); color: #fff; font-style: normal; font-size: 12px; padding: 0 5px; border-radius: 3px; direction: ltr; }
    .v-pic u { position: absolute; inset-inline-start: 0; bottom: 0; height: 4px; background: var(--primary, #3b5bdb); }
</style>
