<?php

namespace Tests\Feature\Safety;

use App\Models\ExcuseRequest;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\SecureFileVaultService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

/** US7 (FR-028/030): photo, signature, medical report, excuses and transfer documents live in the encrypted vault. */
class SensitiveFileStorageTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    private const PNG = "\x89PNG\r\n\x1a\n" . 'fakepngbodyfakepngbody';
    private const PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->bootBranchFixtures();
    }

    private function dataUri(string $binary, string $mime = 'image/png'): string
    {
        return "data:{$mime};base64," . base64_encode($binary);
    }

    private function updatePayload(Student $s, array $extra = []): array
    {
        return array_merge([
            'first_name' => $s->first_name, 'father_name' => $s->father_name, 'grandfather_name' => $s->grandfather_name,
            'family_name' => $s->family_name, 'mother_name' => $s->mother_name, 'gender' => 'MALE',
            'birth_date' => '2005-01-01', 'birth_place' => 'طرابلس', 'nationality' => 'ليبي',
            'nationality_category' => 'LIBYAN', 'national_id' => $s->national_id,
            'phone' => $s->phone, 'guardian_phone' => $s->guardian_phone,
            'department_id' => $s->department_id, 'current_study_year_id' => $s->current_study_year_id, 'study_type' => 'REGULAR',
        ], $extra);
    }

    private function vaultFiles(): array
    {
        return Storage::disk('local')->allFiles('secure_vault');
    }

    private function noPermissionUser(): User
    {
        $role = Role::create(['name' => 'no_perm_role', 'display_name' => 'بلا صلاحيات', 'is_global' => false]);
        $u = $this->managerA->replicate();
        $u->email = 'noperm@iiis.sch.ly';
        foreach (['national_id', 'employee_number', 'phone', 'username'] as $col) {
            if (array_key_exists($col, $u->getAttributes()) && $u->{$col} !== null) {
                $u->{$col} = $u->{$col} . 'np';
            }
        }
        $u->role_id = $role->id;
        $u->save();
        $u->forceFill(['must_change_password' => false])->save();

        return $u;
    }

    private function storeFor(Student $s, string $category = 'students/photos'): string
    {
        $r = app(SecureFileVaultService::class)->storeSecure(base64_encode(self::PNG), $category, $s->branch_id);
        $this->assertTrue($r['success'], (string) $r['error']);

        return $r['path'];
    }

    private function signed(string $path): string
    {
        return app(SecureFileVaultService::class)->generateSignedUrl($path);
    }

    public function test_new_photo_signature_and_medical_land_in_vault_not_public(): void
    {
        $res = $this->actingAs($this->managerA)->putJson("/api/v1/students/{$this->studentA->id}", $this->updatePayload($this->studentA, [
            'profile_photo_base64' => $this->dataUri(self::PNG),
            'signature_base64' => $this->dataUri(self::PNG),
            'medical_report_base64' => $this->dataUri(self::PDF, 'application/pdf'),
        ]));
        $res->assertOk();

        $s = $this->studentA->fresh();
        $bid = $this->branchA->id;
        $this->assertStringStartsWith("secure_vault/students/photos/branch_{$bid}/", $s->profile_photo_path);
        $this->assertStringStartsWith("secure_vault/students/signatures/branch_{$bid}/", $s->digital_signature_path);
        $this->assertStringStartsWith("secure_vault/students/medical/branch_{$bid}/", $s->medical_report_path);
        foreach ([$s->profile_photo_path, $s->digital_signature_path, $s->medical_report_path] as $p) {
            Storage::disk('local')->assertExists($p);
        }
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertStringContainsString('/secure-vault/download', $s->profile_photo_url);
        $this->assertStringContainsString('/secure-vault/download', $s->signature_url);
        $this->assertStringContainsString('/secure-vault/download', $s->medical_report_url);
    }

    public function test_a_blank_phone_is_saved_and_not_a_server_error(): void
    {
        $this->actingAs($this->managerA)->putJson("/api/v1/students/{$this->studentA->id}", $this->updatePayload($this->studentA, ['phone' => '0918102194', 'guardian_phone' => '']))->assertOk();
        $this->assertSame(['0918102194', ''], [$this->studentA->fresh()->phone, $this->studentA->fresh()->guardian_phone]);
    }

    public function test_a_phone_photo_is_stored_upright_and_a_signature_keeps_its_clear_background(): void
    {
        if (! extension_loaded('gd') || ! extension_loaded('exif')) {
            $this->markTestSkipped('Run with php -d extension=gd');
        }
        $vault = app(SecureFileVaultService::class);
        $stored = fn (string $binary) => imagecreatefromstring(Crypt::decrypt(Storage::disk('local')->get($vault->storeSecure(base64_encode($binary), 'students/photos')['path']), false));

        // the camera wrote 400x300 with the top of the scene on the side the orientation names; red marks where the scene's top must end up
        foreach ([1 => [400, 300], 3 => [400, 300], 6 => [300, 400], 8 => [300, 400], 5 => [300, 400], 7 => [300, 400]] as $orientation => $size) {
            $raw = imagecreatetruecolor(400, 300);
            [$x1, $y1, $x2, $y2] = [1 => [0, 0, 399, 60], 3 => [0, 240, 399, 299], 6 => [0, 0, 60, 299], 5 => [0, 0, 60, 299], 8 => [339, 0, 399, 299], 7 => [339, 0, 399, 299]][$orientation];
            imagefilledrectangle($raw, $x1, $y1, $x2, $y2, imagecolorallocate($raw, 255, 0, 0));
            ob_start();
            imagejpeg($raw);
            $jpeg = ob_get_clean();
            $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0" . chr($orientation) . "\0\0\0\0\0\0";
            $image = $stored(substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

            $this->assertSame($size, [imagesx($image), imagesy($image)], "orientation {$orientation}");
            $this->assertGreaterThan(200, (imagecolorat($image, 150, 20) >> 16) & 0xFF, "orientation {$orientation}: the top of the scene is at the top");
        }

        $pad = imagecreatetruecolor(200, 80);
        imagesavealpha($pad, true);
        imagealphablending($pad, false);
        imagefill($pad, 0, 0, imagecolorallocatealpha($pad, 0, 0, 0, 127));
        ob_start();
        imagepng($pad);
        $image = $stored(ob_get_clean());
        $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 5, 5))['alpha']);
    }

    public function test_a_picture_too_large_to_open_is_refused_with_a_message(): void
    {
        // only the header is read: 10000 x 6000
        $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 10000, 6000) . "\x08\x02\0\0\0" . pack('N', 0);
        $result = app(SecureFileVaultService::class)->storeSecure(base64_encode($png), 'students/photos');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('50 ميجابكسل', $result['error']);
    }

    public function test_multipart_uploads_go_to_vault(): void
    {
        $res = $this->actingAs($this->managerA)->post("/api/v1/students/{$this->studentA->id}", $this->updatePayload($this->studentA, [
            'profile_photo' => UploadedFile::fake()->createWithContent('p.png', self::PNG),
            'medical_report' => UploadedFile::fake()->createWithContent('m.pdf', self::PDF),
        ]), ['Accept' => 'application/json']);
        $res->assertOk();
        $s = $this->studentA->fresh();
        $this->assertStringStartsWith('secure_vault/students/photos/', $s->profile_photo_path);
        $this->assertStringStartsWith('secure_vault/students/medical/', $s->medical_report_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_pdf_with_executable_content_is_rejected(): void
    {
        $evil = self::PDF . "\n<?php system(\$_GET['c']); ?>";
        $res = $this->actingAs($this->managerA)->putJson("/api/v1/students/{$this->studentA->id}", $this->updatePayload($this->studentA, [
            'medical_report_base64' => $this->dataUri($evil, 'application/pdf'),
        ]));
        $res->assertStatus(422)->assertJson(['success' => false, 'code' => 'FILE_REJECTED', 'field' => 'medical_report']);
        $this->assertSame([], $this->vaultFiles());
    }

    public function test_base64_with_wrong_mime_is_rejected_by_content_sniffing(): void
    {
        $res = $this->actingAs($this->managerA)->putJson("/api/v1/students/{$this->studentA->id}", $this->updatePayload($this->studentA, [
            'profile_photo_base64' => $this->dataUri('<html><script>alert(1)</script></html>', 'image/png'),
        ]));
        $res->assertStatus(422)->assertJson(['code' => 'FILE_REJECTED', 'field' => 'profile_photo']);
        $this->assertNull($this->studentA->fresh()->profile_photo_path);
    }

    public function test_file_rejection_aborts_whole_request_and_leaves_no_orphans(): void
    {
        // US7: a branch cannot change a core field of an approved student, so the file path is exercised with a non-core field.
        $res = $this->actingAs($this->managerA)->putJson("/api/v1/students/{$this->studentA->id}", $this->updatePayload($this->studentA, [
            'address' => 'عنوان جديد للاختبار',
            'profile_photo_base64' => $this->dataUri(self::PNG),
            'signature_base64' => $this->dataUri('not an image at all', 'image/png'),
        ]));
        $res->assertStatus(422)->assertJson(['code' => 'FILE_REJECTED', 'field' => 'signature']);
        $s = $this->studentA->fresh();
        $this->assertNotSame('عنوان جديد للاختبار', $s->address);
        $this->assertNull($s->profile_photo_path);
        $this->assertSame([], $this->vaultFiles(), 'the photo stored before the rejection must be removed');
    }

    public function test_excuse_attachment_goes_to_vault_with_signed_url(): void
    {
        $res = $this->actingAs($this->managerA)->post("/api/v1/students/{$this->studentA->id}/file/excuses", [
            'start_date' => '2026-11-01', 'reason' => 'ظرف صحي طارئ',
            'document' => UploadedFile::fake()->createWithContent('e.pdf', self::PDF),
        ], ['Accept' => 'application/json']);
        $res->assertOk();
        $excuse = ExcuseRequest::firstOrFail();
        $this->assertStringStartsWith("secure_vault/students/excuses/branch_{$this->branchA->id}/", $excuse->attachment_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertStringContainsString('/secure-vault/download', $excuse->attachment_url);
    }

    public function test_transfer_document_goes_to_vault(): void
    {
        $res = $this->actingAs($this->central)->post("/api/v1/students/{$this->studentA->id}/file/transfer", [
            'to_branch_id' => $this->branchC->id, 'reason' => 'نقل إداري لأسباب سكنية',
            'document' => UploadedFile::fake()->createWithContent('t.pdf', self::PDF),
        ], ['Accept' => 'application/json']);
        $this->assertContains($res->status(), [200, 202], $res->getContent());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertNotEmpty(array_filter($this->vaultFiles(), fn ($f) => str_contains($f, 'students/transfers/')));
    }

    public function test_download_same_branch_works_other_branch_forbidden_and_audited(): void
    {
        $path = $this->storeFor($this->studentA);
        $url = $this->signed($path);

        $this->actingAs($this->managerA)->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'SECURE_FILE_ACCESSED')->count());

        $this->actingAs($this->managerB)->get($url)->assertStatus(403);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'UNAUTHORIZED_FILE_ACCESS_ATTEMPT')->count());

        $this->actingAs($this->central)->get($url)->assertOk();
    }

    public function test_a_file_is_read_in_parts_and_audited_once(): void
    {
        $url = $this->signed($this->storeFor($this->studentA));
        $this->actingAs($this->managerA);
        $reads = fn () => DB::table('system_audit_trails')->where('event_type', 'SECURE_FILE_ACCESSED')->count();

        // A read that starts in the middle is recorded too, so the audit cannot be skipped.
        $this->get($url, ['Range' => 'bytes=1-3'])->assertStatus(206);
        $this->assertSame(1, $reads());

        $whole = $this->get($url)->assertOk()->getContent();
        $size = strlen($whole);
        $first = $this->get($url, ['Range' => 'bytes=0-9'])->assertStatus(206)->assertHeader('Content-Range', "bytes 0-9/{$size}")->getContent();
        $rest = $this->get($url, ['Range' => 'bytes=10-999999'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 10-' . ($size - 1) . "/{$size}")->getContent();
        $this->assertSame($whole, $first . $rest);
        $this->assertSame(3, $reads());

        // Parts have their own limit, apart from the dashboard's 60 a minute.
        $this->get($url, ['Range' => 'bytes=10-19'])->assertHeader('X-RateLimit-Limit', 600);

        $this->actingAs($this->managerB)->get($url, ['Range' => 'bytes=0-9'])->assertStatus(403);
    }

    public function test_download_raises_a_finite_time_limit_and_leaves_an_unlimited_one(): void
    {
        $url = $this->signed($this->storeFor($this->studentA));

        $this->actingAs($this->managerA)->get($url)->assertOk();
        $this->assertSame('0', ini_get('max_execution_time'));

        try {
            ini_set('max_execution_time', '30');
            $this->actingAs($this->managerA)->get($url)->assertOk();
            $this->assertSame('120', ini_get('max_execution_time'));
        } finally {
            set_time_limit(0); // back to unlimited, or the clock would stop the test run
        }
    }

    public function test_download_without_students_view_or_print_permission_is_forbidden(): void
    {
        $path = $this->storeFor($this->studentA);
        $this->actingAs($this->noPermissionUser())->get($this->signed($path))->assertStatus(403);
    }

    public function test_download_requires_login_and_valid_signature(): void
    {
        $path = $this->storeFor($this->studentA);
        $this->get($this->signed($path))->assertRedirect();
        $this->actingAs($this->managerA)->get($this->signed($path) . 'x')->assertStatus(403);
    }

    public function test_unknown_category_or_traversal_is_400(): void
    {
        foreach (['secure_vault/evil/branch_1/a.png.enc', 'secure_vault/students/photos/../../x.enc', 'secure_vault/students/photos\\branch_1\\x.enc'] as $bad) {
            $this->actingAs($this->central)->get($this->signed($bad))->assertStatus(400);
        }
    }

    public function test_hq_medical_file_is_forbidden_for_non_central_users(): void
    {
        $r = app(SecureFileVaultService::class)->storeSecure(base64_encode(self::PDF), 'students/medical', null);
        $this->assertStringContainsString('/hq/', $r['path']);
        $url = $this->signed($r['path']);
        $this->actingAs($this->managerA)->get($url)->assertStatus(403);
        $this->assertSame(1, DB::table('system_audit_trails')->where('event_type', 'UNAUTHORIZED_FILE_ACCESS_ATTEMPT')->count());
        $this->actingAs($this->central)->get($url)->assertOk();
    }

    public function test_legacy_public_paths_keep_resolving_until_migrated(): void
    {
        $this->studentA->forceFill([
            'profile_photo_path' => 'students/photos/old.jpg',
            'digital_signature_path' => 'students/signatures/old.png',
            'medical_report_path' => 'students/medical_reports/old.pdf',
        ])->save();
        $s = $this->studentA->fresh();
        $this->assertSame('/storage/students/photos/old.jpg', $s->profile_photo_url);
        $this->assertSame('/storage/students/signatures/old.png', $s->signature_url);
        $this->assertSame('/storage/students/medical_reports/old.pdf', $s->medical_report_url);
    }

    public function test_student_card_uses_vault_signature_url(): void
    {
        $this->studentA->forceFill(['digital_signature_path' => $this->storeFor($this->studentA, 'students/signatures')])->save();
        $res = $this->actingAs($this->managerA)->getJson("/api/v1/students/{$this->studentA->id}/card");
        $res->assertOk();
        $this->assertStringContainsString('/secure-vault/download', $res->json('card.signature_url'));
    }

    public function test_payloads_that_feed_the_ui_carry_signed_urls(): void
    {
        $sig = $this->storeFor($this->studentA, 'students/signatures');
        $this->studentA->forceFill(['digital_signature_path' => $sig])->save();
        $att = $this->storeFor($this->studentA, 'students/excuses');
        ExcuseRequest::create(['student_id' => $this->studentA->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-01',
            'reason' => 'سبب كافٍ', 'attachment_path' => $att, 'status' => 'PENDING', 'submitted_by' => $this->managerA->id]);

        $show = $this->actingAs($this->managerA)->getJson("/api/v1/students/{$this->studentA->id}/file");
        $show->assertOk();
        $this->assertStringContainsString('secure-vault', json_encode($show->json()));

        $excuses = $this->actingAs($this->managerA)->getJson('/api/v1/excuses');
        $excuses->assertOk();
        $this->assertStringContainsString('secure-vault', json_encode($excuses->json()));

        $url = $this->studentA->fresh()->signature_url;
        $this->actingAs($this->managerA)->get($url)->assertOk();
    }
}
