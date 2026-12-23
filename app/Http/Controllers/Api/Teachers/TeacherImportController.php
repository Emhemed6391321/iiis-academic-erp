<?php

namespace App\Http\Controllers\Api\Teachers;

use App\Http\Controllers\Controller;
use App\Services\Teachers\TeacherImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

class TeacherImportController extends Controller
{
    public function __construct(private readonly TeacherImport $import) {}

    public function template(): Response
    {
        return response($this->import->template(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="teachers-template.xlsx"',
        ]);
    }

    public function check(Request $request): JsonResponse
    {
        return $this->ok('', $this->import->check($request->user(), $this->file($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $count = $this->import->import($request->user(), $this->file($request));

        return $this->ok('استُورد ' . $count . ' من المعلمين.', ['count' => $count], 201);
    }

    private function file(Request $request): UploadedFile
    {
        return $request->validate(['file' => ['required', 'file', 'extensions:xlsx', 'max:2048']],
            ['file.extensions' => 'الملف يكون بصيغة xlsx.'], ['file' => 'الملف'])['file'];
    }

    private function ok(string $message, mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
