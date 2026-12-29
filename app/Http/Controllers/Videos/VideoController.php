<?php

namespace App\Http\Controllers\Videos;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Models\User;
use App\Models\Videos\Video;
use App\Models\Videos\VideoComment;
use App\Models\Videos\VideoView;
use App\Services\Videos\VideoLibrary;
use App\Support\InstituteClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/** What every member of staff does: find a video, watch it, like it and comment. */
class VideoController extends Controller
{
    public function __construct(private readonly VideoLibrary $library) {}

    public function index(Request $request): View
    {
        // class: training | y<study year id> | s<subject id>
        $data = $request->validate(['class' => ['nullable', 'regex:/^(training|[ys]\d{1,9})$/'], 'q' => ['nullable', 'string', 'max:100']], [], ['class' => 'التصنيف', 'q' => 'البحث']);
        $class = (string) ($data['class'] ?? '');
        $id = (int) substr($class, 1);
        $q = trim((string) ($data['q'] ?? ''));

        return view('videos.index', [
            'videos' => Video::query()->shown()->with('subject.studyYear')->withSum('views as plays', 'plays')
                ->when($class === 'training', fn ($w) => $w->whereNull('subject_id'))
                ->when($class !== 'training' && $class !== '' && $class[0] === 'y', fn ($w) => $w->whereHas('subject', fn ($s) => $s->where('study_year_id', $id)))
                ->when($class !== '' && $class[0] === 's', fn ($w) => $w->where('subject_id', $id))
                ->when($q !== '', fn ($w) => $w->where(fn ($t) => $t->whereLike('title', "%{$q}%")->orWhereLike('description', "%{$q}%")))
                ->latest('id')->paginate(24)->withQueryString(),
            'percent' => VideoView::query()->where('user_id', $request->user()->id)->pluck('percent', 'video_id'),
            'years' => self::years(),
            'class' => $class,
            'q' => $q,
        ]);
    }

    public function show(Request $request, int $id): View
    {
        $user = $request->user();
        $video = $this->video($user, $id);
        $manages = $user->hasPermission('videos.manage');

        return view('videos.show', [
            'video' => $video->loadCount('likes')->loadSum('views as plays', 'plays'),
            'liked' => $video->likes()->whereKey($user->id)->exists(),
            'comments' => $video->comments()->with('user.branch')->when(! $manages, fn ($q) => $q->whereNull('hidden_at'))->latest('id')->limit(200)->get()->map(self::comment(...)),
            'related' => $this->library->related($video),
            'manages' => $manages,
        ]);
    }

    /** One piece of the file. There is no address that gives the whole file: a request without a range is refused. */
    public function stream(Request $request, int $id): Response
    {
        $video = $this->video($request->user(), $id);
        abort_if($video->ready_at === null, 404);
        $path = VideoLibrary::disk()->path($video->file_path);
        abort_unless(is_file($path), 404);
        $size = (int) filesize($path);
        $piece = VideoLibrary::piece($request->header('Range'), $size);
        if ($piece === null) {
            return new Response('', 416, ['Content-Range' => "bytes */{$size}", 'Accept-Ranges' => 'bytes']);
        }
        [$first, $last] = $piece;

        // not response(): Laravel reports a piece made of zero bytes only (a player's first two bytes) as empty
        return new Response(file_get_contents($path, false, null, $first, $last - $first + 1), 206, [
            'Content-Type' => 'video/mp4',
            'Content-Length' => (string) ($last - $first + 1),
            'Content-Range' => "bytes {$first}-{$last}/{$size}",
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-cache',
            'ETag' => '"' . $video->id . '-' . $video->ready_at->timestamp . '"',
        ]);
    }

    public function poster(Request $request, int $id): BinaryFileResponse
    {
        $video = $this->video($request->user(), $id);
        abort_if($video->poster_path === null || ! VideoLibrary::disk()->exists($video->poster_path), 404);

        return response()->file(VideoLibrary::disk()->path($video->poster_path), ['Cache-Control' => 'private, max-age=86400']);
    }

    public function progress(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['watched' => ['required', 'regex:/^[01]{100}$/'], 'started' => ['boolean']]);
        $video = $this->video($request->user(), $id);
        if ($video->is_active && $video->ready_at !== null) {
            $this->library->watched($video, $request->user(), $data['watched'], (bool) ($data['started'] ?? false));
        }

        return response()->json(['success' => true]);
    }

    public function like(Request $request, int $id): JsonResponse
    {
        $video = $this->video($request->user(), $id);
        $request->boolean('like') ? $video->likes()->syncWithoutDetaching([$request->user()->id]) : $video->likes()->detach($request->user()->id);

        return response()->json(['success' => true, 'likes' => $video->likes()->count()]);
    }

    public function addComment(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:1000']], [], ['body' => 'التعليق']);
        $comment = $this->video($request->user(), $id)->comments()->create(['user_id' => $request->user()->id, 'body' => trim($data['body'])]);

        return response()->json(['success' => true, 'comment' => self::comment($comment->load('user.branch'))]);
    }

    /** A disabled or unfinished video opens for those who manage the portal only. */
    private function video(User $user, int $id): Video
    {
        return Video::query()->with('subject.studyYear')->when(! $user->hasPermission('videos.manage'), fn ($q) => $q->shown())->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private static function comment(VideoComment $c): array
    {
        return ['id' => $c->id, 'name' => trim($c->user->name . ($c->user->branch ? ' - ' . $c->user->branch->name : '')), 'at' => InstituteClock::show($c->created_at), 'body' => $c->body, 'hidden' => $c->hidden_at !== null];
    }

    /** The current subjects by study year, for the lists of both controllers. @return Collection<int, Collection<int, Subject>> */
    public static function years(): Collection
    {
        return Subject::query()->active()->where('kind', Subject::KIND_CURRENT)->with('studyYear')->get()
            ->sortBy(fn (Subject $s) => [$s->studyYear->level_order, $s->official_code])->groupBy('study_year_id');
    }
}
