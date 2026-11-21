<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentTemplate;
use App\Models\DocumentType;
use App\Models\IssuedDocumentSnapshot;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\AdminSettingsService;
use App\Services\Documents\TemplateConfigValidator;
use App\Services\Documents\TemplatePreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Template management of the official documents (feature 006 US6, permission documents.templates.manage on every route).
 * Templates are central reference data. There is no update or delete: a change is a new DRAFT version, publishing retires the
 * previous PUBLISHED one, and a published template is frozen (DocumentTemplate model).
 */
class DocumentTemplateController extends Controller
{
    public function __construct(
        private readonly TemplateConfigValidator $validator,
        private readonly TemplatePreview $preview,
        private readonly AuditLedger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $rows = DocumentTemplate::query()->with('type')
            ->when($request->filled('type'), fn ($q) => $q->whereIn('document_type_id', DocumentType::where('code', $request->input('type'))->select('id')))
            ->when($request->filled('year'), fn ($q) => $q->where('academic_year_id', (int) $request->input('year')))
            ->orderBy('document_type_id')->orderBy('academic_year_id')->orderByDesc('version')->get();

        $used = IssuedDocumentSnapshot::query()->whereIn('template_id', $rows->pluck('id'))
            ->select('template_id', DB::raw('count(*) as n'))->groupBy('template_id')->pluck('n', 'template_id');

        return response()->json(['success' => true, 'data' => $rows->map(fn (DocumentTemplate $t) => $this->present($t, (int) ($used[$t->id] ?? 0)))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return response()->json(['success' => false, 'code' => 'CENTRAL_ONLY', 'message' => 'هذا الإجراء للإدارة المركزية فقط.'], 403);
        }
        $data = $request->validate([
            'document_type' => 'required|string|exists:document_types,code',
            'academic_year_id' => 'nullable|integer|exists:academic_years,id',
            'config' => 'nullable|array',
        ]);
        $type = DocumentType::query()->where('code', $data['document_type'])->firstOrFail();
        $yearId = isset($data['academic_year_id']) ? (int) $data['academic_year_id'] : null;

        $config = $data['config'] ?? (array) ($type->publishedTemplate($yearId)?->config ?? []);
        $errors = $this->validator->errors($config, $type);
        if ($errors !== []) {
            throw ValidationException::withMessages(['config' => $errors]);
        }

        $template = DB::transaction(function () use ($type, $yearId, $config, $request): DocumentTemplate {
            $version = 1 + (int) DocumentTemplate::query()->where('document_type_id', $type->id)
                ->when($yearId === null, fn ($q) => $q->whereNull('academic_year_id'), fn ($q) => $q->where('academic_year_id', $yearId))->max('version');
            $template = DocumentTemplate::create([
                'document_type_id' => $type->id, 'academic_year_id' => $yearId, 'version' => $version,
                'status' => DocumentTemplate::STATUS_DRAFT, 'config' => $config, 'created_by' => $request->user()->id,
            ]);
            $this->audit->record(new AuditRecord(
                eventType: 'DOCUMENT_TEMPLATE_CHANGED', entityType: 'document_template', entityId: $template->id,
                new: ['action' => 'DRAFT_CREATED', 'document_type' => $type->code, 'version' => $version, 'academic_year_id' => $yearId],
                actorId: $request->user()->id, description: 'مسودة قالب وثيقة جديدة: ' . $type->name_ar,
            ));

            return $template;
        });

        return response()->json(['success' => true, 'message' => 'أُنشئت مسودة القالب.', 'data' => $this->present($template->load('type'), 0)], 201);
    }

    public function publish(Request $request, int $id): JsonResponse
    {
        if (! $request->user()?->hasGlobalAccessScope()) {
            return response()->json(['success' => false, 'code' => 'CENTRAL_ONLY', 'message' => 'هذا الإجراء للإدارة المركزية فقط.'], 403);
        }
        $template = DocumentTemplate::query()->with('type')->findOrFail($id);
        if ($template->status !== DocumentTemplate::STATUS_DRAFT) {
            return response()->json(['success' => false, 'code' => 'TEMPLATE_STATE', 'message' => 'تُنشر المسودة فقط.'], 409);
        }
        $errors = $this->validator->errors((array) $template->config, $template->type);
        if ($errors !== []) {
            throw ValidationException::withMessages(['config' => $errors]);
        }

        DB::transaction(function () use ($template, $request): void {
            $previous = DocumentTemplate::query()->where('document_type_id', $template->document_type_id)->where('status', DocumentTemplate::STATUS_PUBLISHED)
                ->when($template->academic_year_id === null, fn ($q) => $q->whereNull('academic_year_id'), fn ($q) => $q->where('academic_year_id', $template->academic_year_id))->first();
            $previous?->forceFill(['status' => DocumentTemplate::STATUS_RETIRED])->save();

            $template->forceFill(['status' => DocumentTemplate::STATUS_PUBLISHED, 'published_by' => $request->user()->id, 'published_at' => now()])->save();

            $this->audit->record(new AuditRecord(
                eventType: 'DOCUMENT_TEMPLATE_CHANGED', entityType: 'document_template', entityId: $template->id,
                old: $previous ? ['template_id' => $previous->id, 'version' => $previous->version, 'config' => $previous->config] : null,
                new: ['action' => 'PUBLISHED', 'document_type' => $template->type->code, 'version' => $template->version, 'config' => $template->config],
                actorId: $request->user()->id, description: 'نشر قالب وثيقة: ' . $template->type->name_ar . ' - الإصدار ' . $template->version,
            ));
        });

        return response()->json(['success' => true, 'message' => 'نُشر القالب وسُحب الإصدار السابق.', 'data' => $this->present($template->fresh('type'), 0)]);
    }

    /** Sample render with a watermark: no serial, no archive row, no real student. */
    public function previewTemplate(int $id)
    {
        $template = DocumentTemplate::query()->findOrFail($id);
        $out = $this->preview->render($template, now());

        return response()->stream(function () use ($out): void {
            echo $out['bytes'];
        }, 200, [
            'Content-Type' => $out['ext'] === 'pdf' ? 'application/pdf' : 'text/html; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="preview-' . $template->id . '.' . $out['ext'] . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(DocumentTemplate $t, int $used): array
    {
        return [
            'id' => $t->id, 'document_type' => $t->type?->code, 'document_type_name' => $t->type?->name_ar, 'academic_year_id' => $t->academic_year_id,
            'version' => $t->version, 'status' => $t->status, 'config' => $t->config, 'used_count' => $used,
            'published_at' => $t->published_at?->format('Y-m-d H:i:s'), 'created_at' => $t->created_at?->format('Y-m-d H:i:s'),
            'signatory_slots' => $this->slotPreview($t),
        ];
    }

    /**
     * What each signature slot of the template resolves to right now in the signatory directory (the client edits titles and names on
     * the signatories settings screen; a slot without a name blocks issuing).
     *
     * @return array<int, array{slot_key:string,title:string,name:string,required:bool,defined:bool}>
     */
    private function slotPreview(DocumentTemplate $t): array
    {
        $directory = $t->type ? AdminSettingsService::getSignatoriesFor($t->type->signatory_document_code, null) : [];
        $out = [];
        foreach ((array) ($t->config['signature_slots'] ?? []) as $slot) {
            $row = $directory[$slot['slot_key']] ?? null;
            $title = (string) ($row['title'] ?? $slot['fallback_title'] ?? '');
            $name = (string) ($row['name'] ?? '');
            $out[] = [
                'slot_key' => $slot['slot_key'], 'label' => (string) ($row['slot_label'] ?? $slot['fallback_title'] ?? ''), 'title' => $title, 'name' => $name,
                'required' => (bool) ($slot['required'] ?? false),
                'defined' => $row !== null && $title !== '' && (! ($row['show_name'] ?? true) || $name !== ''),
            ];
        }

        return $out;
    }
}
