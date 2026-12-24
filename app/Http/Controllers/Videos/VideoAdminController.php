<?php

namespace App\Http\Controllers\Videos;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use App\Models\Videos\Video;
use App\Models\Videos\VideoComment;
use App\Models\Videos\VideoView;
use App\Services\Videos\VideoLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Uploading, editing and switching off videos, hiding comments, and the figures of the portal. There is no delete. */
class VideoAdminController extends Controller
{
    public function __construct(private readonly VideoLibrary $library) {}

    public function index(): View
    {
        return view('videos.manage', [
            'videos' => Video::query()->with('subject.studyYear')->withCount(['views as viewers', 'likes', 'comments'])
                ->withSum('views as plays', 'plays')->withAvg('views as completion', 'percent')
                ->orderByDesc('plays')->latest('id')->paginate(50),
            'plays' => (int) VideoView::query()->sum('plays'),
            'viewers' => VideoView::query()->distinct()->count('user_id'),
            'completion' => (int) round((float) VideoView::query()->avg('percent')),
            'used' => (int) Video::query()->sum('file_size'),
        ]);
    }

    public function form(?int $id = null): View
    {
        return view('videos.form', ['video' => $id === null ? null : Video::query()->with('subject.studyYear')->findOrFail($id), 'years' => VideoController::years()]);
    }

    public function save(Request $request, ?int $id = null): JsonResponse
    {
        $video = $id === null ? null : Video::query()->findOrFail($id);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:3000'],
            'class' => ['required', Rule::when($request->input('class') !== 'training', [Rule::exists('subjects', 'id')->where('kind', Subject::KIND_CURRENT)])],
            'poster' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [], ['title' => 'عنوان الفيديو', 'description' => 'الوصف', 'class' => 'التصنيف', 'poster' => 'صورة الغلاف']);
        $saved = $this->library->save([
            'title' => trim($data['title']),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'subject_id' => $data['class'] === 'training' ? null : (int) $data['class'],
            'is_active' => $video === null || $request->boolean('is_active'),
        ], $request->file('poster'), $request->user(), $video);

        return response()->json(['success' => true, 'id' => $saved->id]);
    }

    public function startUpload(Request $request, int $id): JsonResponse
    {
        $max = config('videos.max_file_mb');
        $data = $request->validate([
            'size' => ['required', 'integer', 'min:1024', 'max:' . $max * 1024 ** 2],
            'duration' => ['required', 'integer', 'min:1', 'max:36000'],
            'key' => ['required', 'string', 'max:300'],
            'poster' => ['nullable', 'image', 'mimes:jpg,jpeg', 'max:2048'],
        ], ['size.max' => "حجم الملف أكبر من {$max} ميغابايت."], ['size' => 'حجم الملف', 'duration' => 'مدة الفيديو', 'key' => 'الملف', 'poster' => 'صورة الغلاف']);
        $received = $this->library->startUpload(Video::query()->findOrFail($id), (int) $data['size'], (int) $data['duration'], $data['key'], $request->file('poster'), $request->user());

        return response()->json(['success' => true, 'received' => $received]);
    }

    public function addPart(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['offset' => ['required', 'integer', 'min:0'], 'part' => ['required', 'file', 'max:' . config('videos.part_kb')]], [], ['offset' => 'موضع الجزء', 'part' => 'جزء الملف']);

        return response()->json(['success' => true, 'received' => $this->library->addPart(Video::query()->findOrFail($id), (int) $data['offset'], $request->file('part'), $request->user())]);
    }

    public function hideComment(Request $request, int $id): JsonResponse
    {
        $hide = $request->boolean('hide');
        $this->library->hideComment(VideoComment::query()->with('video')->findOrFail($id), $hide, $request->user());

        return response()->json(['success' => true, 'hidden' => $hide]);
    }
}
