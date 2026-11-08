<?php

namespace Tests\Feature\Documents;

use App\Services\Qr\LocalQrService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** T041 / FR-016: the QR is made on the server and encodes only the verification URL. */
class QrLocalOnlyTest extends PassFormTestCase
{
    public function test_the_qr_is_local_makes_no_http_call_and_carries_only_the_verification_url(): void
    {
        Http::fake();
        $this->openModule();
        $e = $this->approvedEnrollment();
        DB::table('students')->where('id', $e->student_id)->update(['national_id' => '119900123456']);

        $encoded = [];
        $spy = $this->partialMock(LocalQrService::class, function ($m) use (&$encoded) {
            $m->shouldReceive('svg')->andReturnUsing(function (string $payload) use (&$encoded) {
                $encoded[] = $payload;

                return '<svg xmlns="http://www.w3.org/2000/svg"></svg>';
            });
        });

        $id = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(201)->json('data.id');
        $row = DB::table('issued_documents')->where('id', $id)->first();

        Http::assertNothingSent();
        $this->assertSame([route('document.verify', ['uuid' => $row->document_uuid])], $encoded);
        $this->assertStringNotContainsString('119900123456', $encoded[0]);
        $this->assertStringContainsString('<svg', Storage::disk('issued_documents')->get($row->file_path));
    }
}
