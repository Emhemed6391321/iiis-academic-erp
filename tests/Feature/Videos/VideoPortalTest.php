<?php

namespace Tests\Feature\Videos;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Subject;
use App\Models\SystemAuditTrail;
use App\Models\User;
use App\Models\Videos\Video;
use App\Services\Videos\VideoLibrary;
use App\Support\Modules\FeatureSwitch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\AcademicTestCase;

class VideoPortalTest extends AcademicTestCase
{
    private User $media;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('videos');
        config(['videos.keep_free_gb' => 0]);
        FeatureSwitch::set('video_portal', true);
        $this->media = $this->userWithRole('hq_media_office');
        $this->staff = $this->userWithRole('branch_registrar', $this->branchA);
    }

    private function subject(int $level, int $skip = 0): Subject
    {
        return Subject::query()->where('kind', Subject::KIND_CURRENT)->whereHas('studyYear', fn ($q) => $q->where('level_order', $level))->orderBy('id')->skip($skip)->firstOrFail();
    }

    private function bytes(int $size): string
    {
        return "\0\0\0\x20ftypisom" . substr(str_repeat(implode('', array_map('chr', range(0, 255))), intdiv($size, 256) + 1), 0, $size - 12);
    }

    /** A video whose file is already in place. */
    private function video(array $with = [], int $size = 3000): Video
    {
        $video = Video::create($with + ['title' => 'شرح', 'file_path' => uniqid() . '.mp4', 'file_size' => $size, 'duration' => 100, 'ready_at' => now(), 'uploaded_by' => $this->media->id]);
        Storage::disk('videos')->put($video->file_path, $this->bytes($size));

        return $video;
    }

    private function start(Video $video, int $size, string $key = 'a'): TestResponse
    {
        return $this->actingAs($this->media)->postJson("/videos/{$video->id}/upload/start", ['size' => $size, 'duration' => 100, 'key' => $key]);
    }

    private function part(Video $video, int $offset, string $bytes): TestResponse
    {
        return $this->actingAs($this->media)->postJson("/videos/{$video->id}/upload", ['offset' => $offset, 'part' => UploadedFile::fake()->createWithContent('part.bin', $bytes)]);
    }

    public function test_closed_module_and_missing_permission_are_refused_and_there_is_no_delete_route(): void
    {
        $video = $this->video();
        $this->actingAs($this->staff)->get('/videos')->assertOk()->assertSee('شرح');
        $this->get("/videos/{$video->id}")->assertOk();
        foreach (['/videos/manage', '/videos/new', "/videos/{$video->id}/edit"] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->postJson('/videos', ['title' => 'x', 'class' => 'training'])->assertForbidden();
        $this->postJson("/videos/{$video->id}/upload/start", [])->assertForbidden();

        $this->staff->role->permissions()->detach(Permission::where('code', 'videos.view')->value('id'));
        $without = User::find($this->staff->id);
        $this->actingAs($without)->get("/videos/{$video->id}")->assertForbidden();
        $this->get("/videos/{$video->id}/stream", ['Range' => 'bytes=0-'])->assertForbidden();

        FeatureSwitch::set('video_portal', false);
        $this->assertNotSame(200, $this->actingAs($this->media)->get('/videos')->status());
        $this->assertNotSame(206, $this->get("/videos/{$video->id}/stream", ['Range' => 'bytes=0-'])->status());

        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'videos')) {
                $this->assertNotContains('DELETE', $route->methods());
            }
        }
    }

    public function test_a_guest_never_gets_a_byte(): void
    {
        $video = $this->video();
        $this->get("/videos/{$video->id}/stream", ['Range' => 'bytes=0-'])->assertRedirect();
        $this->get("/videos/{$video->id}/poster")->assertRedirect();
    }

    public function test_every_role_watches_and_only_two_upload(): void
    {
        $view = Permission::where('code', 'videos.view')->firstOrFail();
        $manage = Permission::where('code', 'videos.manage')->firstOrFail();
        $holders = fn (Permission $p) => DB::table('role_permissions')->where('permission_id', $p->id)->join('roles', 'roles.id', '=', 'role_id')->orderBy('name')->pluck('name')->all();
        $this->assertSame(['hq_media_office', 'super_admin'], $holders($manage));
        $this->assertCount(Role::count(), $holders($view));
    }

    public function test_the_file_is_read_in_small_pieces_only(): void
    {
        config(['videos.piece_kb' => 1]);
        $video = $this->video(size: 3000);
        $all = $this->bytes(3000);
        $url = "/videos/{$video->id}/stream";
        $this->actingAs($this->staff);

        foreach (['bytes=0-' => [0, 1023], 'bytes=0-1' => [0, 1], 'bytes=1024-' => [1024, 2047], 'bytes=2900-9999' => [2900, 2999], 'bytes=-100' => [2900, 2999], 'bytes=0-2999' => [0, 1023]] as $range => [$first, $last]) {
            $answer = $this->get($url, ['Range' => $range])->assertStatus(206)->assertHeader('Content-Range', "bytes {$first}-{$last}/3000")->assertHeader('Content-Type', 'video/mp4');
            $this->assertSame(bin2hex(substr($all, $first, $last - $first + 1)), bin2hex($answer->getContent()), $range);
        }
        foreach (['bytes=3000-', 'bytes=5-2', 'bytes=-', 'bytes=0-1,5-6', 'items=0-5', 'bytes=-0'] as $range) {
            $this->assertSame('', $this->get($url, ['Range' => $range])->assertStatus(416)->assertHeader('Content-Range', 'bytes */3000')->getContent(), $range);
        }
        $this->flushHeaders()->get($url)->assertStatus(416);
    }

    public function test_the_media_office_adds_a_video_and_its_file_arrives_in_parts(): void
    {
        $subject = $this->subject(1);
        $id = $this->actingAs($this->media)->postJson('/videos', ['title' => ' درس ', 'class' => $subject->id])->assertOk()->json('id');
        $video = Video::findOrFail($id);
        $this->assertSame(['درس', $subject->id, true, null], [$video->title, $video->subject_id, $video->is_active, $video->ready_at]);
        $file = $this->bytes(5000);

        $this->start($video, 5000)->assertOk()->assertJson(['received' => 0]);
        $this->part($video, 0, substr($file, 0, 2000))->assertOk()->assertJson(['received' => 2000]);
        $this->part($video, 0, substr($file, 0, 2000))->assertOk()->assertJson(['received' => 2000]);   // sent twice: kept once
        $this->part($video, 4000, substr($file, 4000))->assertOk()->assertJson(['received' => 2000]);   // a hole is never left
        $this->actingAs($this->staff)->get("/videos/{$id}")->assertNotFound();
        $this->get('/videos')->assertDontSee('درس');
        $this->get("/videos/{$id}/stream", ['Range' => 'bytes=0-'])->assertNotFound();

        $this->start($video, 5000)->assertJson(['received' => 2000]);                                    // the same file goes on
        $this->part($video, 2000, substr($file, 2000))->assertJson(['received' => 5000]);
        $video->refresh();
        $this->assertNotNull($video->ready_at);
        $this->assertSame($file, Storage::disk('videos')->get($video->file_path));
        Storage::disk('videos')->assertMissing($video->file_path . '.part');
        $this->actingAs($this->staff)->get("/videos/{$id}")->assertOk()->assertSee($subject->default_name);
        $this->start($video, 5000, 'other')->assertStatus(422);                                          // a finished file is never replaced
        $this->assertSame(['VIDEO_SAVED', 'VIDEO_UPLOADED'], SystemAuditTrail::query()->where('event_type', 'like', 'VIDEO_%')->orderBy('id')->pluck('event_type')->all());
    }

    public function test_uploads_that_do_not_fit_are_refused(): void
    {
        $video = Video::create(['title' => 'x', 'uploaded_by' => $this->media->id]);
        $this->part($video, 0, $this->bytes(100))->assertStatus(422);                                    // not started
        $this->start($video, 201 * 1024 ** 2)->assertStatus(422)->assertJsonValidationErrors('size');
        $this->start($video, 2000)->assertOk();
        $this->part($video, 0, str_repeat('<?php ', 200))->assertStatus(422)->assertJsonValidationErrors('video');
        $this->part($video, 0, $this->bytes(2001))->assertStatus(422);                                   // more than declared
        $this->assertNull($video->refresh()->ready_at);

        $this->video(['file_size' => 8 * 1024 ** 3 - 1000]);
        $this->start($video, 3000, 'b')->assertStatus(422)->assertJsonValidationErrors('video');         // the portal's space
        config(['videos.quota_gb' => 100, 'videos.keep_free_gb' => 10 ** 6]);
        $this->start($video, 3000, 'b')->assertStatus(422)->assertJsonValidationErrors('video');         // the server's disk
    }

    public function test_an_old_unfinished_upload_gives_its_space_back_and_keeps_its_record(): void
    {
        [$old, $recent, $new] = array_map(fn ($t) => Video::create(['title' => $t, 'uploaded_by' => $this->media->id]), ['قديم', 'جار', 'جديد']);
        $done = $this->video();
        $this->start($old, 2000)->assertOk();
        $this->start($recent, 2000)->assertOk();
        $path = $old->refresh()->file_path . '.part';
        touch(Storage::disk('videos')->path($path), now()->subDays(4)->timestamp);

        $this->start($new, 2000)->assertOk();
        Storage::disk('videos')->assertMissing($path);
        Storage::disk('videos')->assertExists([$recent->refresh()->file_path . '.part', $done->file_path]);
        $this->assertSame([0, 'قديم'], [$old->refresh()->file_size, $old->title]);
    }

    public function test_a_disabled_video_is_seen_by_its_managers_only(): void
    {
        $video = $this->video();
        $this->actingAs($this->media)->postJson("/videos/{$video->id}", ['title' => 'شرح', 'class' => 'training'])->assertOk(); // no is_active: switched off
        $this->get("/videos/{$video->id}")->assertOk()->assertSee('موقوف');
        $this->get('/videos/manage')->assertOk()->assertSee('موقوف');
        $this->actingAs($this->staff);
        $this->get("/videos/{$video->id}")->assertNotFound();
        $this->get("/videos/{$video->id}/stream", ['Range' => 'bytes=0-'])->assertNotFound();
        $this->postJson("/videos/{$video->id}/like", ['like' => 1])->assertNotFound();
        $this->get('/videos')->assertDontSee('شرح');
    }

    public function test_like_comment_and_hide(): void
    {
        $video = $this->video();
        $this->actingAs($this->staff);
        $this->postJson("/videos/{$video->id}/like", ['like' => 1])->assertJson(['likes' => 1]);
        $this->postJson("/videos/{$video->id}/like", ['like' => 1])->assertJson(['likes' => 1]);
        $this->postJson("/videos/{$video->id}/like", ['like' => 0])->assertJson(['likes' => 0]);
        $this->postJson("/videos/{$video->id}/comments", ['body' => '  '])->assertStatus(422);
        $id = $this->postJson("/videos/{$video->id}/comments", ['body' => 'comment-text </script>'])->assertOk()->json('comment.id');
        $this->get("/videos/{$video->id}")->assertSee('comment-text')->assertDontSee('comment-text </script>', false);
        $this->postJson("/videos/comments/{$id}/hide", ['hide' => 1])->assertForbidden();

        $this->actingAs($this->media)->postJson("/videos/comments/{$id}/hide", ['hide' => 1])->assertJson(['hidden' => true]);
        $this->get("/videos/{$video->id}")->assertSee('comment-text');
        $this->actingAs($this->staff)->get("/videos/{$video->id}")->assertDontSee('comment-text');
        $this->assertDatabaseHas('video_comments', ['id' => $id, 'hidden_by' => $this->media->id]);
        $this->actingAs($this->media)->postJson("/videos/comments/{$id}/hide", ['hide' => 0])->assertJson(['hidden' => false]);
        $this->actingAs($this->staff)->get("/videos/{$video->id}")->assertSee('comment-text');
    }

    public function test_watching_adds_up_what_really_played(): void
    {
        $video = $this->video();
        $marks = fn (int $from, int $to) => str_repeat('0', $from) . str_repeat('1', $to - $from) . str_repeat('0', 100 - $to);
        $this->actingAs($this->staff);
        $this->postJson("/videos/{$video->id}/progress", ['watched' => $marks(0, 1), 'started' => 1])->assertOk();
        $this->postJson("/videos/{$video->id}/progress", ['watched' => $marks(0, 30)])->assertOk();
        $this->postJson("/videos/{$video->id}/progress", ['watched' => $marks(20, 60), 'started' => 1])->assertOk();
        $this->postJson("/videos/{$video->id}/progress", ['watched' => '111'])->assertStatus(422);
        $this->assertDatabaseHas('video_views', ['video_id' => $video->id, 'user_id' => $this->staff->id, 'plays' => 2, 'percent' => 60]);

        $this->actingAs($this->media)->postJson("/videos/{$video->id}/progress", ['watched' => $marks(0, 100), 'started' => 1])->assertOk();
        $page = $this->get('/videos/manage')->assertOk();
        $this->assertSame([3, 2, 80], [$page->viewData('plays'), $page->viewData('viewers'), $page->viewData('completion')]);
        $row = $page->viewData('videos')->first();
        $this->assertSame([3, 2, 80.0], [(int) $row->plays, $row->viewers, (float) $row->completion]);
    }

    public function test_lists_and_related_follow_the_classification(): void
    {
        [$a, $b, $other] = [$this->subject(1), $this->subject(1, 1), $this->subject(2)];
        $main = $this->video(['title' => 'الأصل', 'subject_id' => $a->id]);
        $same = $this->video(['title' => 'المقرر نفسه', 'subject_id' => $a->id]);
        $year = $this->video(['title' => 'السنة نفسها', 'subject_id' => $b->id]);
        $this->video(['title' => 'سنة أخرى', 'subject_id' => $other->id]);
        $training = $this->video(['title' => 'تدريب أول']);
        $second = $this->video(['title' => 'تدريب ثان', 'description' => 'كلمة نادرة']);
        $library = app(VideoLibrary::class);
        $this->assertSame([$same->id, $year->id], $library->related($main)->modelKeys());
        $this->assertSame([$second->id], $library->related($training)->modelKeys());

        $this->actingAs($this->staff);
        $titles = fn (string $query) => $this->get('/videos?' . $query)->assertOk()->viewData('videos')->pluck('title')->all();
        $this->assertSame(['المقرر نفسه', 'الأصل'], $titles("class=s{$a->id}"));
        $this->assertSame(['السنة نفسها', 'المقرر نفسه', 'الأصل'], $titles("class=y{$a->study_year_id}"));
        $this->assertSame(['تدريب ثان', 'تدريب أول'], $titles('class=training'));
        $this->assertSame(['تدريب ثان'], $titles('q=' . urlencode('نادرة')));
    }

    public function test_the_length_is_written_in_minutes(): void
    {
        $this->assertSame(['0:40', '1:15', '12:05', '1:01:40'], array_map(fn ($s) => (new Video(['duration' => $s]))->length(), [40, 75, 725, 3700]));
    }

    public function test_the_videos_stay_out_of_the_folders_the_backup_copies(): void
    {
        $root = str_replace('\\', '/', (string) config('filesystems.disks.videos.root'));
        $this->assertSame(str_replace('\\', '/', storage_path('app/videos')), $root);
        foreach (['app/private', 'app/public', 'app/secure_vault', 'app/backups'] as $copied) {
            $this->assertStringStartsNotWith(str_replace('\\', '/', storage_path($copied)) . '/', $root . '/');
        }
    }
}
