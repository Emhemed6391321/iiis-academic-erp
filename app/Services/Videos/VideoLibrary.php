<?php

namespace App\Services\Videos;

use App\Models\User;
use App\Models\Videos\Video;
use App\Models\Videos\VideoComment;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Support\Database\BusyRetry;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The video portal (feature 013): files received in parts and read in small pieces, and what every user watched.
 * A file is "<path>.part" until its last byte arrives; the file on the disk, not the database, says how much has arrived.
 */
class VideoLibrary
{
    public function __construct(private readonly AuditLedger $audit) {}

    public static function disk(): FilesystemAdapter
    {
        return Storage::disk('videos');
    }

    // ------------------------------------------------------------------ the video and its comments

    /** @param array{title: string, description: ?string, subject_id: ?int, is_active: bool} $data */
    public function save(array $data, ?UploadedFile $poster, User $user, ?Video $video = null): Video
    {
        $path = $poster?->store('posters', 'videos');
        $old = $video?->only(['title', 'description', 'subject_id', 'is_active']);

        return BusyRetry::run(fn () => DB::transaction(function () use ($data, $path, $old, $user, $video) {
            $video ??= new Video(['uploaded_by' => $user->id]);
            $video->fill($data + ($path ? ['poster_path' => $path] : []))->save();
            $this->record('VIDEO_SAVED', $video, $user, ($old === null ? 'إضافة فيديو: ' : 'تعديل فيديو: ') . $video->title, $old, $data);

            return $video;
        }));
    }

    public function hideComment(VideoComment $comment, bool $hide, User $user): void
    {
        BusyRetry::run(fn () => DB::transaction(function () use ($comment, $hide, $user) {
            $comment->update(['hidden_at' => $hide ? now() : null, 'hidden_by' => $hide ? $user->id : null]);
            $this->record('VIDEO_COMMENT_HIDDEN', $comment->video, $user, ($hide ? 'إخفاء تعليق على فيديو: ' : 'إظهار تعليق على فيديو: ') . $comment->video->title, null, ['comment_id' => $comment->id, 'hidden' => $hide]);
        }));
    }

    /** Same subject first, then the same study year; training goes with training. @return Collection<int, Video> */
    public function related(Video $video, int $limit = 6): Collection
    {
        $query = Video::query()->shown()->with('subject.studyYear')->whereKeyNot($video->id);
        if ($video->subject === null) {
            return $query->whereNull('subject_id')->latest('id')->limit($limit)->get();
        }

        return $query->whereHas('subject', fn ($q) => $q->where('study_year_id', $video->subject->study_year_id))
            ->orderByRaw('case when subject_id = ? then 0 else 1 end', [$video->subject_id])->latest('id')->limit($limit)->get();
    }

    // ------------------------------------------------------------------ upload

    /** Opens the upload, or finds the one that was cut: the same file goes on from where it stopped. @return int bytes already here */
    public function startUpload(Video $video, int $size, int $duration, string $key, ?UploadedFile $poster, User $user): int
    {
        if ($video->ready_at !== null) {
            self::refuse('ملف هذا الفيديو مكتمل. لرفع ملف آخر أضف فيديو جديداً وأوقف هذا.');
        }
        if ($video->file_path !== null && $video->upload_key === $key && $video->file_size === $size && $this->exists($video)) {
            return $this->finishIfComplete($video, $user);
        }

        $this->releaseUnfinished($video);
        $free = (int) @disk_free_space(self::disk()->path(''));
        if ((int) Video::query()->whereKeyNot($video->id)->sum('file_size') + $size > config('videos.quota_gb') * 1024 ** 3) {
            self::refuse('امتلأت المساحة المخصصة للفيديوهات (' . config('videos.quota_gb') . ' غيغابايت).');
        }
        if ($free - $size < config('videos.keep_free_gb') * 1024 ** 3) {
            self::refuse('المساحة الفارغة على الخادم لا تكفي لهذا الملف.');
        }
        $path = $video->id . '-' . Str::lower(Str::random(24)) . '.mp4';
        if (! self::disk()->put($path . '.part', '')) {
            throw new RuntimeException('The videos folder is not writable.');
        }
        $video->fill(['file_path' => $path, 'file_size' => $size, 'duration' => $duration, 'upload_key' => $key]);
        if ($video->poster_path === null && $poster !== null) {
            $video->poster_path = $poster->store('posters', 'videos') ?: null;
        }
        BusyRetry::run(fn () => $video->save());

        return 0;
    }

    /** Adds one part. A part that does not start where the file ends is left out: the answer tells the page where to go on. */
    public function addPart(Video $video, int $offset, UploadedFile $part, User $user): int
    {
        if ($video->file_path === null || ! $this->exists($video)) {
            self::refuse('ابدأ الرفع من جديد.');
        }
        if (self::disk()->exists($video->file_path)) {
            return $this->finishIfComplete($video, $user);
        }
        if ($offset === 0 && file_get_contents($part->getRealPath(), false, null, 4, 4) !== 'ftyp') {
            self::refuse('الملف ليس فيديو MP4.');
        }
        $file = fopen(self::disk()->path($video->file_path . '.part'), 'r+b');
        flock($file, LOCK_EX);
        try {
            fseek($file, 0, SEEK_END);
            $end = ftell($file);
            if ($offset !== $end) {
                return $end;
            }
            if ($end + $part->getSize() > $video->file_size) {
                self::refuse('حجم الملف لا يطابق الحجم المعلن. ابدأ الرفع من جديد.');
            }
            $source = fopen($part->getRealPath(), 'rb');
            $written = stream_copy_to_stream($source, $file);
            fclose($source);
            if ($written !== $part->getSize() || ! fflush($file)) {
                ftruncate($file, $end); // half a part would spoil the file: back to the last good byte
                throw new RuntimeException('The video part was not written in full.');
            }
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }

        return $this->finishIfComplete($video, $user);
    }

    private function finishIfComplete(Video $video, User $user): int
    {
        $path = self::disk()->path($video->file_path);
        clearstatcache();
        $whole = is_file($path);
        $received = (int) filesize($whole ? $path : $path . '.part');
        if ($received === $video->file_size && $video->ready_at === null) {
            if (! $whole && ! rename($path . '.part', $path)) {
                throw new RuntimeException('The uploaded video could not be put in place.');
            }
            BusyRetry::run(fn () => DB::transaction(function () use ($video, $user) {
                $video->update(['ready_at' => now()]);
                $this->record('VIDEO_UPLOADED', $video, $user, 'اكتمال رفع فيديو: ' . $video->title, null, ['file_size' => $video->file_size, 'duration' => $video->duration]);
            }));
        }

        return $received;
    }

    /** Frees the space of this video's earlier attempt and of uploads left unfinished. Only ".part" files; the records stay. */
    private function releaseUnfinished(Video $video): void
    {
        $left = Video::query()->whereNull('ready_at')->whereNotNull('file_path')->get();
        foreach ($left as $row) {
            $part = $row->file_path . '.part';
            $old = ! self::disk()->exists($part) || self::disk()->lastModified($part) < now()->subDays(config('videos.unfinished_days'))->timestamp;
            if (! self::disk()->exists($row->file_path) && ($row->is($video) || $old)) {
                self::disk()->delete($part);
                $row->update(['file_path' => null, 'file_size' => 0, 'upload_key' => null]);
            }
        }
        $video->refresh();
    }

    private function exists(Video $video): bool
    {
        return self::disk()->exists($video->file_path) || self::disk()->exists($video->file_path . '.part');
    }

    // ------------------------------------------------------------------ watching

    /**
     * The bytes that answer a Range header: from the asked start, never more than one piece (RFC 9110 lets a server send less than asked;
     * players ask again). shortcut: PHP reads every piece, move to X-Accel-Redirect in Caddy if more than about 40 people watch at once.
     *
     * @return array{0: int, 1: int}|null first and last byte, null when the range cannot be answered
     */
    public static function piece(?string $range, int $size): ?array
    {
        if ($size < 1 || ! preg_match('/^bytes=(\d{0,15})-(\d{0,15})$/', trim((string) $range), $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        $start = $m[1] === '' ? max(0, $size - (int) $m[2]) : (int) $m[1];
        $end = $m[1] === '' || $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($start > $end) {
            return null;
        }

        return [$start, min($end, $start + config('videos.piece_kb') * 1024 - 1)];
    }

    /** Adds what the player really played to what this user had watched before. $watched: 100 marks, 0 or 1. */
    public function watched(Video $video, User $user, string $watched, bool $started): void
    {
        BusyRetry::run(fn () => DB::transaction(function () use ($video, $user, $watched, $started) {
            $key = ['video_id' => $video->id, 'user_id' => $user->id];
            DB::table('video_views')->insertOrIgnore($key + ['created_at' => now(), 'updated_at' => now()]);
            $row = $video->views()->where('user_id', $user->id)->lockForUpdate()->first();
            $row->watched |= $watched; // '0' | '1' is '1', mark by mark
            $row->percent = substr_count($row->watched, '1');
            $row->plays += (int) $started;
            $row->save();
        }));
    }

    // ------------------------------------------------------------------ helpers

    private function record(string $event, Video $video, User $user, string $description, ?array $old, ?array $new): void
    {
        $this->audit->record(new AuditRecord(eventType: $event, entityType: 'video', entityId: $video->id, old: $old, new: $new, actorId: (int) $user->id, description: $description));
    }

    private static function refuse(string $message): never
    {
        throw ValidationException::withMessages(['video' => $message]);
    }
}
