<?php

namespace Tests\Feature\Documents;

use Illuminate\Support\Facades\DB;

/** US7 (T066-T068) is deferred: the two list types are neither offered nor issuable, so no stub document is ever archived. */
class OperationalSheetsDeferredTest extends PassFormTestCase
{
    public function test_the_list_types_are_hidden_and_refused_without_consuming_a_serial(): void
    {
        $this->openModule();
        $codes = array_column($this->actingAs($this->issuer())->getJson('/api/v1/documents/types')->json('data'), 'code');
        $this->assertNotContains('SEAT_NUMBERS_LIST', $codes);
        $this->assertNotContains('MARK_SHEET', $codes);

        $e = $this->approvedEnrollment();
        foreach (['SEAT_NUMBERS_LIST', 'MARK_SHEET'] as $code) {
            $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e, $code))->assertStatus(422)->assertJson(['gate' => 'NO_TEMPLATE']);
        }
        $this->assertSame(0, DB::table('issued_documents')->count());
    }
}
