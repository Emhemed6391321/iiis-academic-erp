<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use App\Services\SecureFileVaultService;
use App\Support\SecureVaultPaths;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SecureVaultDownloadController extends Controller
{
    protected SecureFileVaultService $vault;

    public function __construct(SecureFileVaultService $vault)
    {
        $this->vault = $vault;
    }

    /**
     * Download or view a secured and encrypted file from the vault.
     * The route requires students.view or reports.print_official (see routes/api.php).
     */
    public function download(Request $request)
    {
        if (!$request->hasValidSignature()) {
            return response()->json([
                'success' => false,
                'message' => 'رابط التحميل غير صالح أو منتهي الصلاحية.',
            ], 403);
        }

        $user = Auth::user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'يرجى تسجيل الدخول أولاً.'], 401);
        }

        $vaultPath = base64_decode((string) $request->query('path'), true);

        // Only known vault folders may be read; no traversal, backslashes or NUL bytes.
        if (!$vaultPath || !str_starts_with($vaultPath, 'secure_vault/')
            || str_contains($vaultPath, '..') || str_contains($vaultPath, '\\') || str_contains($vaultPath, "\0")
            || !SecureVaultPaths::isAllowedDownloadPath($vaultPath)) {
            return response()->json(['success' => false, 'message' => 'مسار الملف غير مصرح به.'], 400);
        }

        // Branch isolation on the branch_<id> segment; hq/ medical files are for central users only.
        if (!$user->hasGlobalAccessScope()) {
            $foreignBranch = preg_match('#/branch_(\d+)/#', $vaultPath, $m) === 1 && (int) $user->branch_id !== (int) $m[1];
            $hqMedical = str_contains($vaultPath, '/medical/hq/');
            if ($foreignBranch || $hqMedical) {
                $this->recordLedger(
                    'UNAUTHORIZED_FILE_ACCESS_ATTEMPT',
                    "محاولة غير مصرح بها للوصول إلى ملف مشفر [{$vaultPath}] بواسطة المستخدم [{$user->name}].",
                    $user,
                    $vaultPath,
                    $request
                );

                return response()->json([
                    'success' => false,
                    'message' => $hqMedical ? 'غير مصرح: الملف الطبي متاح للإدارة العامة فقط.' : 'غير مصرح: الملف يتبع فرعاً تعليمياً آخر.',
                ], 403);
            }
        }

        $content = $this->vault->retrieveDecrypted($vaultPath);
        if (!$content) {
            return response()->json(['success' => false, 'message' => 'الملف المطلوب غير موجود في الخزنة الرقمية.'], 404);
        }

        $mime = $this->vault->detectMagicMime($content) ?? 'application/octet-stream';

        // The dashboard reads a file in parts (Range), so a slow line never holds one long request.
        $size = strlen($content);
        $part = preg_match('/^bytes=(\d{1,12})-(\d{1,12})$/', (string) $request->header('Range'), $r) === 1 && (int) $r[1] <= (int) $r[2] && (int) $r[1] < $size
            ? [(int) $r[1], min((int) $r[2], $size - 1)] : null;

        // Audit sensitive document read (best-effort: a ledger hiccup must not block an authorised read).
        // The later parts of a read already recorded add no row; a read that starts in the middle is recorded like any other.
        $readKey = 'vault-read:' . $user->id . ':' . hash('sha256', $vaultPath);
        if ($part === null || $part[0] === 0 || !Cache::has($readKey)) {
            $this->recordLedger(
                'SECURE_FILE_ACCESSED',
                "تمت قراءة وتحميل وثيقة من الخزنة الرقمية: [{$vaultPath}] بواسطة [{$user->name}].",
                $user,
                $vaultPath,
                $request
            );
            Cache::put($readKey, true, now()->addHour());
        }

        return response($part ? substr($content, $part[0], $part[1] - $part[0] + 1) : $content, $part ? 206 : 200, ($part ? ['Content-Range' => "bytes {$part[0]}-{$part[1]}/{$size}"] : []) + [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . basename($vaultPath, '.enc') . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    private function recordLedger(string $event, string $description, $user, string $vaultPath, Request $request): void
    {
        try {
            app(AuditLedger::class)->record(new AuditRecord(
                eventType: $event,
                entityType: 'secure_file',
                entityId: substr(hash('sha256', $vaultPath), 0, 16),
                actorId: $user->id,
                branchId: $user->branch_id,
                description: $description,
                payload: ['file_path' => $vaultPath, 'ip' => $request->ip()],
            ));
        } catch (\Throwable $e) {
            Log::warning("Vault audit ({$event}) failed: " . $e->getMessage());
        }
    }
}
