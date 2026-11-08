<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Models\IssuedDocumentEvent;
use App\Models\IssuedDocumentSnapshot;
use App\Services\Documents\DocumentSerialAssigner;
use App\Services\Safety\DeletionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/** T011: snapshots and events are append-only at three layers; the issued document keeps an update allow-list and a state machine. */
class ArchiveModelsTest extends DocumentsTestCase
{
    private function issuing(): IssuedDocument
    {
        $user = $this->superAdmin();
        $student = $this->enrollStudent($this->branchA);

        return app(DocumentSerialAssigner::class)->allocate($this->docType('DIPLOMA_PASS_STATEMENT'), 2026, $this->rowAttributes($student, $user));
    }

    private function valid(): IssuedDocument
    {
        $doc = $this->issuing();
        $doc->fill(['file_path' => '2026/DPS/DPS-2026-00001.html', 'file_sha256' => str_repeat('a', 64), 'file_size' => 10, 'hash_signature' => str_repeat('b', 64), 'status' => IssuedDocument::STATUS_VALID])->save();

        return $doc->fresh();
    }

    private function snapshot(IssuedDocument $doc): IssuedDocumentSnapshot
    {
        return IssuedDocumentSnapshot::create([
            'issued_document_id' => $doc->id, 'payload' => '{}', 'signatories' => [], 'template_id' => $doc->document_type_id,
            'template_version' => 1, 'template_config' => [], 'renderer' => 'html', 'renderer_version' => '1', 'payload_sha256' => str_repeat('c', 64),
        ]);
    }

    public function test_a_snapshot_rejects_update_and_delete_at_every_layer(): void
    {
        $snapshot = $this->snapshot($this->valid());

        try {
            $snapshot->update(['renderer' => 'mpdf']);
            $this->fail('model update must throw');
        } catch (LogicException) {
        }
        try {
            $snapshot->delete();
            $this->fail('model delete must throw');
        } catch (LogicException) {
        }
        try {
            IssuedDocumentSnapshot::query()->update(['renderer' => 'mpdf']);
            $this->fail('builder update must throw');
        } catch (RuntimeException) {
        }
        try {
            DB::table('issued_document_snapshots')->where('id', $snapshot->id)->delete();
            $this->fail('the trigger must abort the delete');
        } catch (QueryException $e) {
            $this->assertStringContainsString('APPEND_ONLY', $e->getMessage());
        }
        $this->assertSame('html', $snapshot->fresh()->renderer);
    }

    public function test_an_event_rejects_update_and_delete(): void
    {
        $doc = $this->valid();
        $event = IssuedDocumentEvent::create(['issued_document_id' => $doc->id, 'event' => 'ISSUED', 'actor_id' => $doc->issued_by]);

        try {
            $event->update(['reason' => 'x']);
            $this->fail('model update must throw');
        } catch (LogicException) {
        }
        $this->assertNull($event->fresh()->reason);
        $this->expectException(QueryException::class);
        DB::table('issued_document_events')->where('id', $event->id)->delete();
    }

    public function test_a_valid_document_only_accepts_the_allow_listed_updates(): void
    {
        $doc = $this->valid();
        foreach (['student_id' => $doc->student_id + 1, 'serial_no' => 99, 'file_sha256' => str_repeat('f', 64), 'hash_signature' => str_repeat('e', 64), 'document_uuid' => 'x', 'branch_id' => $this->branchB->id] as $column => $value) {
            try {
                $doc->forceFill([$column => $value])->save();
                $this->fail("{$column} must be immutable once the document left ISSUING");
            } catch (LogicException) {
                $doc = $doc->fresh();
            }
        }

        $doc->forceFill(['print_count' => 1, 'source_changed_at' => now()])->save();
        $doc->forceFill(['status' => IssuedDocument::STATUS_REVOKED, 'revoked_by' => $doc->issued_by, 'revoked_at' => now(), 'revoke_reason' => 'سبب الإلغاء'])->save();
        $this->assertSame('REVOKED', $doc->fresh()->status);
        $this->assertSame(1, $doc->fresh()->print_count);
    }

    public function test_the_state_machine_refuses_illegal_transitions_and_deletes(): void
    {
        $doc = $this->valid();
        $doc->forceFill(['status' => IssuedDocument::STATUS_REVOKED])->save();
        try {
            $doc->forceFill(['status' => IssuedDocument::STATUS_VALID])->save();
            $this->fail('REVOKED is final');
        } catch (LogicException) {
        }
        try {
            $this->issuing()->forceFill(['status' => 'WHATEVER'])->save();
            $this->fail('statuses are validated in PHP');
        } catch (LogicException) {
        }
        $this->expectException(LogicException::class);
        $doc->delete();
    }

    public function test_the_deletion_guard_registry_covers_the_archive(): void
    {
        $entities = config('deletion_guard.entities');
        $this->assertArrayHasKey('issued_documents', $entities);
        $tables = collect($entities['issued_documents']['blockers'])->pluck('table')->all();
        $this->assertContains('issued_document_snapshots', $tables);
        $this->assertContains('issued_document_events', $tables);
        $this->assertContains('issued_documents', collect($entities['students']['blockers'])->pluck('table')->all());

        $doc = $this->valid();
        $this->snapshot($doc);
        $this->assertFalse(app(DeletionGuard::class)->check('issued_documents', $doc->id)->allowed);
        $this->assertFalse(app(DeletionGuard::class)->check('students', $doc->student_id)->allowed);
    }

    public function test_the_audit_event_types_exist(): void
    {
        foreach (['DOCUMENT_ISSUED', 'DOCUMENT_PRINTED', 'DOCUMENT_REISSUED', 'DOCUMENT_REVOKED', 'DOCUMENT_CENTRAL_APPROVED', 'DOCUMENT_TEMPLATE_CHANGED', 'DOCUMENT_INTEGRITY_FAILED'] as $type) {
            $this->assertContains($type, config('audit.events'), $type);
        }
    }
}
