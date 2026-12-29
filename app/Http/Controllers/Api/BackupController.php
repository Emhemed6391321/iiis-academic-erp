<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ExecuteBackupJob;
use App\Models\BackupLedger;
use App\Models\SystemAuditTrail;
use App\Services\Backup\FullBackupArchive;
use App\Services\EnterpriseBackupService;
use App\Support\InstituteClock;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BackupController extends Controller
{
    /**
     * Check if authenticated user is Super Admin or Global Administrator.
     */
    protected function authorizeSuperAdmin(): void
    {
        $user = Auth::user();
        $isSuperAdmin = $user && ($user->isSuperAdmin() || ($user->role && $user->role->is_global));

        if (!$isSuperAdmin) {
            abort(403, 'غير مصرح: إدارة النسخ الاحتياطي واستعادة النظام مقتصرة حصرياً على مدير النظام العام (Super Admin).');
        }
    }

    /**
     * List all backups with storage statistics and health overview.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin();

        $perPage = min(100, max(10, (int)$request->query('per_page', 20)));
        $type = $request->query('type');
        $status = $request->query('status');

        $query = BackupLedger::with('initiatedBy:id,name,email')
            ->orderByDesc('id');

        if ($type && $type !== 'all') {
            $query->where('type', $type);
        }

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        $backups = $query->paginate($perPage);

        // Calculate summary metrics
        $totalBytes = BackupLedger::where('status', 'completed')->sum('file_size_bytes');
        $totalCompleted = BackupLedger::where('status', 'completed')->count();
        $totalFailed = BackupLedger::where('status', 'failed')->count();
        $lastBackup = BackupLedger::where('status', 'completed')->orderByDesc('id')->first();

        return response()->json([
            'status' => 'success',
            'data'   => $backups->getCollection()->each(fn (BackupLedger $b) => $b->setAttribute('has_full',
                File::isFile(FullBackupArchive::listPath(BackupLedger::resolvePath((string) $b->file_path))))),
            'pagination' => [
                'current_page' => $backups->currentPage(),
                'last_page'    => $backups->lastPage(),
                'per_page'     => $backups->perPage(),
                'total'        => $backups->total(),
            ],
            'summary' => [
                'total_completed_backups' => $totalCompleted,
                'total_failed_backups'    => $totalFailed,
                'total_storage_bytes'     => $totalBytes,
                'total_storage_human'     => $this->formatBytes($totalBytes),
                'last_backup_at'          => $lastBackup ? InstituteClock::show($lastBackup->created_at) : null,
                'last_backup_age_hours'   => $lastBackup ? Carbon::parse($lastBackup->created_at)->diffInHours(now()) : null,
                'encryption_standard'     => 'AES-256-CBC (FIPS Compliant)',
            ],
        ]);
    }

    /**
     * Trigger manual backup (async or sync).
     */
    public function createManualBackup(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin();

        $runSync = $request->boolean('sync', false);
        $user = Auth::user();

        if ($runSync) {
            set_time_limit(0); // every student document is hashed; the web limit counts waiting time and is 30 s
            try {
                $ledger = EnterpriseBackupService::createBackup('manual', $user?->id);
                return response()->json([
                    'status'  => 'success',
                    'message' => 'تم إنشاء النسخة الاحتياطية المشفرة وتوثيقها في السجل بنجاح.',
                    'data'    => $ledger,
                ], 201);
            } catch (Throwable $e) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'فشلت عملية النسخ الاحتياطي: ' . $e->getMessage(),
                ], 500);
            }
        }

        // Made after the answer is sent: no queue worker runs on the server, and Cloudflare cuts an answer that takes over 100 s.
        $afterId = (int) BackupLedger::max('id');
        ExecuteBackupJob::dispatchAfterResponse('manual', $user?->id);

        SystemAuditTrail::log(
            'BACKUP_DISPATCHED',
            'تم إطلاق عملية نسخ احتياطي يدوي في الخلفية بواسطة: ' . ($user?->name ?? 'مدير النظام'),
            ['type' => 'manual', 'user_id' => $user?->id],
            $user?->id,
            null,
            'BackupLedger',
            null,
            [],
            [],
            'INFO'
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'بدأ إنشاء النسخة. تظهر في السجل عند اكتمالها.',
            'data'    => ['after_id' => $afterId], // the new copy is the first record after this one
        ], 202);
    }

    /**
     * Download an encrypted backup file securely.
     */
    public function downloadBackup(Request $request, int $id): BinaryFileResponse|JsonResponse
    {
        $this->authorizeSuperAdmin();

        $ledger = BackupLedger::findOrFail($id);
        $fullPath = storage_path('app/' . $ledger->file_path);

        if (!File::exists($fullPath)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'ملف النسخة الاحتياطية غير موجود على الخادم.',
            ], 404);
        }

        // Verify SHA-256 integrity before download
        $integrity = $ledger->verifyIntegrity();
        if (!$integrity['valid']) {
            return response()->json([
                'status'  => 'error',
                'message' => 'تحذير أمني: البصمة الرقمية للملف غير مطابقة للسجل.',
                'details' => $integrity,
            ], 422);
        }

        $user = Auth::user();
        SystemAuditTrail::log(
            'BACKUP_DOWNLOADED',
            "تحميل ملف النسخة الاحتياطية المشفرة: {$ledger->file_name} بواسطة {$user?->name}",
            [
                'backup_id' => $ledger->id,
                'file_name' => $ledger->file_name,
                'sha256'    => $ledger->sha256_checksum,
                'ip'        => $request->ip(),
                'user_agent'=> $request->userAgent(),
            ],
            $user?->id,
            null,
            'BackupLedger',
            $ledger->id,
            [],
            [],
            'INFO'
        );

        return response()->download($fullPath, $ledger->file_name, [
            'Content-Type'              => 'application/octet-stream',
            'X-SHA256-Checksum'         => $ledger->sha256_checksum,
            'X-Encryption-Algorithm'    => $ledger->encryption_algorithm,
            'Content-Disposition'       => "attachment; filename=\"{$ledger->file_name}\"",
        ]);
    }

    /**
     * Download the complete copy (database and all student documents) to the general manager's own computer.
     * Answers byte ranges, so a cut download resumes instead of starting over.
     */
    public function downloadFull(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $user = Auth::user();
        abort_unless((bool) $user?->isSuperAdmin(), 403, 'تنزيل النسخة الكاملة للمدير العام فقط.');

        $ledger = BackupLedger::findOrFail($id);
        try {
            $archive = new FullBackupArchive($ledger);
        } catch (RuntimeException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }

        $etag = '"' . $ledger->sha256_checksum . '"';
        $from = 0;
        $to = $archive->size - 1;
        $partial = preg_match('/^bytes=(\d+)-(\d*)$/', (string) $request->header('Range'), $m) === 1 && $request->header('If-Range', $etag) === $etag;
        if ($partial) {
            $from = (int) $m[1];
            $to = $m[2] === '' ? $to : min($to, (int) $m[2]);
            if ($from > $to) {
                return response()->json(['status' => 'error', 'message' => 'الجزء المطلوب خارج حجم الملف.'], 416, ['Content-Range' => "bytes */{$archive->size}"]);
            }
        }

        // a resumed part belongs to a download already checked and logged
        if ($from === 0) {
            $integrity = $ledger->verifyIntegrity();
            if (!$integrity['valid']) {
                return response()->json(['status' => 'error', 'message' => $integrity['message']], 422);
            }
            SystemAuditTrail::log(
                'BACKUP_FULL_DOWNLOADED',
                "تنزيل نسخة كاملة تشمل مستندات الطلبة: {$ledger->file_name} بواسطة {$user->name}",
                ['backup_id' => $ledger->id, 'file_name' => $ledger->file_name, 'size_bytes' => $archive->size, 'ip' => $request->ip(), 'user_agent' => $request->userAgent()],
                $user->id,
                null,
                'BackupLedger',
                $ledger->id,
                [],
                [],
                'WARNING'
            );
        }

        $headers = [
            'Content-Type'        => 'application/x-tar',
            'Content-Length'      => (string) ($to - $from + 1),
            'Content-Disposition' => 'attachment; filename="' . pathinfo($ledger->file_name, PATHINFO_FILENAME) . '_FULL.tar"',
            'Accept-Ranges'       => 'bytes',
            'ETag'                => $etag,
        ] + ($partial ? ['Content-Range' => "bytes {$from}-{$to}/{$archive->size}"] : []);

        return response()->stream(function () use ($archive, $from, $to) {
            set_time_limit(0); // set here: the middleware puts a limit back after the controller, and a slow line needs hours
            $archive->output($from, $to);
        }, $partial ? 206 : 200, $headers);
    }

    /**
     * Verify on-demand integrity of a backup file.
     */
    public function verifyIntegrity(Request $request, int $id): JsonResponse
    {
        $this->authorizeSuperAdmin();

        $ledger = BackupLedger::findOrFail($id);
        $result = $ledger->verifyIntegrity();

        return response()->json([
            'status' => $result['valid'] ? 'success' : 'error',
            'data'   => $result,
        ]);
    }

    /**
     * Restore from a backup.
     */
    public function restoreBackup(Request $request, int $id): JsonResponse
    {
        $this->authorizeSuperAdmin();

        try {
            $result = EnterpriseBackupService::restoreBackup($id);
            return response()->json([
                'status'  => 'success',
                'message' => $result['message'],
                'data'    => $result,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'تعذر استعادة النسخة الاحتياطية: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete a backup.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->authorizeSuperAdmin();

        try {
            EnterpriseBackupService::deleteBackup($id, Auth::id());
            return response()->json([
                'status'  => 'success',
                'message' => 'تم حذف ملف النسخة الاحتياطية وسجلها بنجاح.',
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'تعذر حذف النسخة: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Helper to format bytes.
     */
    protected function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
        if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
        if ($bytes >= 1024) return number_format($bytes / 1024, 2) . ' KB';
        return $bytes . ' B';
    }
}
