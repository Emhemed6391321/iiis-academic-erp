<?php

namespace Tests\Feature\Safety;

use App\Models\User;
use App\Services\DocumentLedgerService;
use App\Services\Qr\LocalQrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Safety\Concerns\BuildsBranchIsolationFixtures;
use Tests\TestCase;

/** Feature 001 US5: QR endpoints (contracts/http-endpoints.md section 3). */
class QrEndpointsTest extends TestCase
{
    use RefreshDatabase, BuildsBranchIsolationFixtures;

    private string $uuidA;
    private string $uuidB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBranchFixtures();
        $svc = app(DocumentLedgerService::class);
        $this->uuidA = $svc->issueDocument('ENROLLMENT_CERTIFICATE', $this->studentA)->document_uuid;
        $this->uuidB = $svc->issueDocument('ENROLLMENT_CERTIFICATE', $this->studentB)->document_uuid;
    }

    public function test_document_qr_requires_authentication(): void
    {
        $this->getJson("/api/v1/qr/document/{$this->uuidA}.svg")->assertStatus(401);
    }

    public function test_document_qr_returns_private_cached_svg_for_own_branch(): void
    {
        $res = $this->actingAs($this->managerA)->get("/api/v1/qr/document/{$this->uuidA}.svg");
        $res->assertOk();
        $this->assertStringStartsWith('image/svg+xml', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('private', $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('<svg', $res->getContent());
    }

    public function test_document_qr_of_foreign_branch_or_unknown_uuid_is_404(): void
    {
        $this->actingAs($this->managerA)->get("/api/v1/qr/document/{$this->uuidB}.svg")->assertStatus(404);
        $this->actingAs($this->managerA)->get('/api/v1/qr/document/00000000-0000-0000-0000-000000000000.svg')->assertStatus(404);
        $this->actingAs($this->central)->get("/api/v1/qr/document/{$this->uuidB}.svg")->assertOk();
    }

    public function test_document_qr_requires_permission(): void
    {
        $nobody = $this->cloneManager('np', $this->branchA);
        foreach (\App\Models\Permission::whereIn('code', ['students.view', 'reports.print_official'])->get() as $p) {
            $nobody->directPermissions()->syncWithoutDetaching([$p->id => ['is_granted' => false]]);
        }
        $nobody->unsetRelation('directPermissions');
        $this->actingAs($nobody)->get("/api/v1/qr/document/{$this->uuidA}.svg")->assertStatus(403);
    }

    public function test_verify_home_qr_is_public_and_encodes_verify_url(): void
    {
        $res = $this->get('/qr/verify-home.svg');
        $res->assertOk();
        $this->assertStringStartsWith('image/svg+xml', $res->headers->get('Content-Type'));
        $this->assertSame(app(LocalQrService::class)->svg(url('/verify')), $res->getContent());
    }

    public function test_public_document_qr_is_valid_uuid_only(): void
    {
        $res = $this->get("/verify/{$this->uuidA}/qr.svg");
        $res->assertOk();
        $this->assertSame(app(LocalQrService::class)->svg(route('document.verify', ['uuid' => $this->uuidA])), $res->getContent());
        $this->get('/verify/00000000-0000-0000-0000-000000000000/qr.svg')->assertStatus(404);
    }

    public function test_public_document_qr_is_throttled(): void
    {
        $last = null;
        for ($i = 0; $i < 20; $i++) {
            $last = $this->get("/verify/{$this->uuidA}/qr.svg");
        }
        $last->assertStatus(429);
    }

    public function test_card_has_server_built_qr_and_no_national_id_in_payload(): void
    {
        $this->studentA->forceFill(['academic_number' => 'ACN-777'])->save();
        $res = $this->actingAs($this->managerA)->getJson("/api/v1/students/{$this->studentA->id}/card");
        $res->assertOk();
        $card = $res->json('card');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $card['qr_svg']);
        $this->assertStringNotContainsString($this->studentA->national_id, $card['qr_payload']);
        $this->assertStringNotContainsString($this->studentA->national_id, base64_decode(substr($card['qr_svg'], 26)));
        $this->assertStringContainsString('IIIS:STU:ACN-777', $card['qr_payload']);
        $this->assertStringNotContainsString('NID', $card['qr_payload']);
    }

    public function test_card_degrades_when_qr_disabled(): void
    {
        config(['qr.enabled' => false]);
        $res = $this->actingAs($this->managerA)->getJson("/api/v1/students/{$this->studentA->id}/card");
        $res->assertOk();
        $this->assertNull($res->json('card.qr_svg'));
        $this->assertNotEmpty($res->json('card.academic_number'));
    }

    public function test_disabled_qr_endpoints_answer_503(): void
    {
        config(['qr.enabled' => false]);
        $this->get('/qr/verify-home.svg')->assertStatus(503)->assertJson(['code' => 'QR_UNAVAILABLE']);
        $this->actingAs($this->managerA)->getJson("/api/v1/qr/document/{$this->uuidA}.svg")->assertStatus(503)->assertJson(['code' => 'QR_UNAVAILABLE']);
    }
}
