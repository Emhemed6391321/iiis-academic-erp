<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Models\Teachers\Teacher;
use App\Services\Teachers\TeacherFileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Qualifications, documents and notes of a teacher's file (contracts/api.md section A). */
class TeacherFileController extends Controller
{
    public function __construct(private readonly TeacherFileService $files) {}

    public function storeQualification(Request $request, int $id): JsonResponse
    {
        $teacher = Teacher::query()->findOrFail($id);
        $item = $this->files->saveQualification($request->user(), $teacher, $this->qualification($request));

        return $this->ok('أُضيف السجل.', ['id' => $item->id], 201);
    }

    public function updateQualification(Request $request, int $id, int $item): JsonResponse
    {
        $teacher = Teacher::query()->findOrFail($id);
        $this->files->saveQualification($request->user(), $teacher, $this->qualification($request), $item);

        return $this->ok('حُفظ التعديل.', ['id' => $item]);
    }

    public function cancelQualification(Request $request, int $id, int $item): JsonResponse
    {
        $teacher = Teacher::query()->findOrFail($id);
        $this->files->cancelQualification($request->user(), $teacher, $item, $this->reason($request));

        return $this->ok('أُلغي السجل.', ['id' => $item]);
    }

    public function storeDocument(Request $request, int $id): JsonResponse
    {
        $teacher = Teacher::query()->findOrFail($id);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240'],
            'doc_type' => ['required', Rule::in(array_keys(config('teachers.document_types')))],
            'title' => ['nullable', 'string', 'max:200'],
        ], [], TeacherFileService::attributes());
        $document = $this->files->addDocument($request->user(), $teacher, $data['file'], $data['doc_type'], $data['title'] ?? null);

        return $this->ok('حُفظ المستند.', ['id' => $document->id], 201);
    }

    public function document(int $id, int $item): Response
    {
        [$document, $content] = $this->files->readDocument(Teacher::query()->findOrFail($id), $item);
        $extension = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/webp' => 'webp'][$document->mime] ?? 'jpg';

        return response($content, 200, [
            'Content-Type' => $document->mime,
            'Content-Disposition' => "inline; filename=\"document-{$document->id}.{$extension}\"",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function storeNote(Request $request, int $id): JsonResponse
    {
        $teacher = Teacher::query()->findOrFail($id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(config('teachers.note_kinds')))],
            'body' => ['required', 'string', 'max:2000'],
        ], [], TeacherFileService::attributes());
        $note = $this->files->addNote($request->user(), $teacher, $data['kind'], $data['body']);

        return $this->ok('أُضيفت الملاحظة.', ['id' => $note->id], 201);
    }

    public function cancelNote(Request $request, int $id, int $item): JsonResponse
    {
        $teacher = Teacher::query()->findOrFail($id);
        $this->files->cancelNote($request->user(), $teacher, $item, $this->reason($request));

        return $this->ok('أُلغيت الملاحظة.', ['id' => $item]);
    }

    private function qualification(Request $request): array
    {
        return $request->validate([
            'kind' => ['required', 'in:DEGREE,COURSE'],
            'degree_level' => ['nullable', 'required_if:kind,DEGREE', Rule::in(array_keys(config('teachers.degree_levels')))],
            'title' => ['required', 'string', 'max:200'],
            'institution' => ['nullable', 'string', 'max:200'],
            'major' => ['nullable', 'string', 'max:150'],
            'year' => ['nullable', 'integer', 'between:1950,' . now()->year],
            'hours' => ['nullable', 'integer', 'between:1,5000'],
        ], ['degree_level.required_if' => 'اختر المؤهل.'], TeacherFileService::attributes());
    }

    private function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], [], TeacherFileService::attributes())['reason'];
    }

    private function ok(string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
