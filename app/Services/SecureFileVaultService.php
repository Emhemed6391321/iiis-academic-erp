<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class SecureFileVaultService
{
    /** A larger picture cannot be opened within IMAGE_MEMORY, so it is refused with a message. */
    private const MAX_PIXELS = 50_000_000;
    private const IMAGE_MEMORY = '400M';

    protected AntivirusScanService $antivirus;

    public function __construct(AntivirusScanService $antivirus)
    {
        $this->antivirus = $antivirus;
    }

    /**
     * Store and secure an uploaded file or raw binary in the encrypted private vault.
     * 
     * @param UploadedFile|string $file UploadedFile instance or raw base64 string
     * @param string $category Subdirectory (e.g. 'students/photos', 'students/documents')
     * @param int|null $branchId Branch ID for access control segregation
     * @param bool $stripMetadata false keeps the bytes untouched (legacy migration needs a byte-identical copy)
     * @return array{success: bool, path: string|null, mime: string|null, hash: string|null, error: string|null}
     */
    public function storeSecure(mixed $file, string $category, ?int $branchId = null, bool $stripMetadata = true): array
    {
        $binary = null;
        $originalName = 'document';

        if ($file instanceof UploadedFile) {
            $binary = file_get_contents($file->getRealPath());
            $originalName = $file->getClientOriginalName();
        } elseif (is_string($file)) {
            // Process base64
            if (str_contains($file, ';base64,')) {
                $file = substr($file, strpos($file, ';base64,') + 8);
            }
            $binary = base64_decode($file, true);
        }

        if (!$binary || strlen($binary) === 0) {
            return ['success' => false, 'path' => null, 'mime' => null, 'hash' => null, 'error' => 'الملف فارغ أو تعذر قراءته.'];
        }

        // 1. Max size check (10 MB — same limit shown to users in the upload forms)
        if (strlen($binary) > StudentDocumentService::MAX_BYTES) {
            return ['success' => false, 'path' => null, 'mime' => null, 'hash' => null, 'error' => 'حجم الملف يتجاوز الحد الأقصى المسموح به (10 ميغابايت).'];
        }

        // 2. Validate Magic Bytes (True MIME detection)
        $detectedMime = $this->detectMagicMime($binary);
        if (!$detectedMime) {
            return ['success' => false, 'path' => null, 'mime' => null, 'hash' => null, 'error' => 'نوع الملف غير مسموح به. يُسمح فقط بملفات PDF والصور (JPG, PNG, WebP).'];
        }

        // 3. Antivirus & Heuristic Scan
        $scan = $this->antivirus->scanBuffer($binary, $originalName);
        if (!$scan['is_clean']) {
            return ['success' => false, 'path' => null, 'mime' => null, 'hash' => null, 'error' => "تم حظر الملف: تم اكتشاف برمجية مشبوهة ({$scan['threat']})."];
        }

        // a PNG without its IHDR header has no size to trust, and GD does not open it either
        $sized = $detectedMime === 'image/jpeg' || ($detectedMime === 'image/png' && substr($binary, 12, 4) === 'IHDR');
        [$width, $height] = $sized ? (@getimagesizefromstring($binary) ?: [0, 0]) : [0, 0];
        if ($stripMetadata && $width * $height > self::MAX_PIXELS) {
            return ['success' => false, 'path' => null, 'mime' => null, 'hash' => null, 'error' => 'دقة الصورة أكبر من 50 ميجابكسل. أعد التصوير بدقة أقل ثم أرفقها.'];
        }

        // 4. Strip EXIF Metadata from JPEG/PNG images
        $cleanBinary = $stripMetadata ? $this->stripExifMetadata($binary, $detectedMime) : $binary;

        // 5. Encrypt at rest
        $encryptedContent = Crypt::encrypt($cleanBinary, false);

        // 6. Store in private storage outside public
        $uuid = (string) Str::uuid();
        $extension = $this->extensionForMime($detectedMime);
        $branchDir = $branchId ? "branch_{$branchId}" : 'hq';
        $vaultPath = "secure_vault/{$category}/{$branchDir}/{$uuid}.{$extension}.enc";

        Storage::disk('local')->put($vaultPath, $encryptedContent);

        $hash = hash('sha256', $cleanBinary);

        return [
            'success' => true,
            'path' => $vaultPath,
            'mime' => $detectedMime,
            'hash' => $hash,
            'error' => null,
        ];
    }

    /**
     * Store several uploads at once (all-or-nothing): if any file is rejected, the ones already stored are removed.
     *
     * @param array<string,array{file:mixed,category:string}> $items keyed by field name
     * @return array{success: bool, paths: array<string,string>, field: string|null, error: string|null}
     */
    public function storeMany(array $items, ?int $branchId = null): array
    {
        $paths = [];
        foreach ($items as $field => $item) {
            $r = $this->storeSecure($item['file'], $item['category'], $branchId);
            if (!$r['success']) {
                foreach ($paths as $stored) {
                    Storage::disk('local')->delete($stored);
                }

                return ['success' => false, 'paths' => [], 'field' => (string) $field, 'error' => $r['error']];
            }
            $paths[$field] = $r['path'];
        }

        return ['success' => true, 'paths' => $paths, 'field' => null, 'error' => null];
    }

    /** Remove vault files created by this request (used when the request fails after storing). */
    public function discard(array $paths): void
    {
        foreach ($paths as $p) {
            if (is_string($p) && str_starts_with($p, 'secure_vault/')) {
                Storage::disk('local')->delete($p);
            }
        }
    }

    /**
     * URL a browser can open for a stored path: a signed vault URL for vault paths,
     * the public /storage URL for legacy paths (until they are migrated).
     */
    public function urlFor(?string $path): ?string
    {
        if (!$path) {
            return null;
        }
        if (str_starts_with($path, 'secure_vault/')) {
            return $this->generateSignedUrl($path);
        }
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        return '/storage/' . $path;
    }

    /**
     * Retrieve and decrypt a file from the secure vault.
     */
    public function retrieveDecrypted(string $vaultPath): ?string
    {
        if (!Storage::disk('local')->exists($vaultPath)) {
            return null;
        }

        $encrypted = Storage::disk('local')->get($vaultPath);
        if (!$encrypted) {
            return null;
        }

        try {
            return Crypt::decrypt($encrypted, false);
        } catch (\Throwable $e) {
            // Fallback for unencrypted legacy files during migration
            return $encrypted;
        }
    }

    /**
     * A small JPEG of a stored photo as a data URI, for sheets that print many photos (the signed link is limited per minute and
     * writes one audit row per photo). Without the GD extension the photo is printed as stored, up to 1 MB. Null when there is no
     * readable photo.
     */
    public function thumbnail(?string $path, int $width = 200): ?string
    {
        if (!$path) {
            return null;
        }
        $legacy = preg_replace('#^/?storage/#', '', str_replace('\\', '/', $path));
        $binary = str_starts_with($path, 'secure_vault/') ? $this->retrieveDecrypted($path)
            : (Storage::disk('public')->exists($legacy) ? Storage::disk('public')->get($legacy) : null);
        $size = $binary ? @getimagesizefromstring($binary) : false;
        if (!$size || $size[0] * $size[1] > 25_000_000) { // decoding needs 4 bytes a pixel: a larger photo could exhaust the memory
            return null;
        }
        if (!function_exists('imagecreatefromstring')) {
            return strlen($binary) <= 1_048_576 ? 'data:' . $size['mime'] . ';base64,' . base64_encode($binary) : null;
        }
        $image = @imagecreatefromstring($binary);
        $small = $image ? imagescale($image, min($width, $size[0])) : false;
        if (!$small) {
            return null;
        }
        ob_start();
        imagejpeg($small, null, 80);

        return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
    }

    /**
     * Generate a temporary signed download URL for authorized access.
     */
    public function generateSignedUrl(string $vaultPath, int $minutes = 30): string
    {
        return URL::temporarySignedRoute(
            'secure.vault.download',
            now()->addMinutes($minutes),
            ['path' => base64_encode($vaultPath)]
        );
    }

    /**
     * Check magic bytes strictly against binary signatures.
     */
    public function detectMagicMime(string $binary): ?string
    {
        // PDF Magic Bytes: %PDF- (\x25\x50\x44\x46\x2D)
        if (str_starts_with($binary, "%PDF-")) {
            return 'application/pdf';
        }

        // PNG Magic Bytes: \x89PNG\r\n\x1a\n
        if (str_starts_with($binary, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }

        // JPEG Magic Bytes: \xFF\xD8\xFF
        if (str_starts_with($binary, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }

        // WebP Magic Bytes: RIFF....WEBP
        if (str_starts_with($binary, 'RIFF') && substr($binary, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /**
     * Strip EXIF and camera metadata to protect student privacy and remove metadata payloads. The turn that a phone writes in the
     * metadata is applied to the picture first, otherwise it is stored lying on its side.
     */
    private function stripExifMetadata(string $binary, string $mime): string
    {
        if (!str_starts_with($mime, 'image/') || $mime === 'image/webp') {
            return $binary;
        }

        if (function_exists('imagecreatefromstring')) {
            try {
                // GD holds the whole picture, 4 bytes a pixel and twice while turning it: more than a request's 128 MB for a phone photo
                $limit = ini_parse_quantity((string) ini_get('memory_limit'));
                if ($limit > 0 && $limit < ini_parse_quantity(self::IMAGE_MEMORY)) {
                    ini_set('memory_limit', self::IMAGE_MEMORY);
                }
                $image = @imagecreatefromstring($binary);
                if ($image) {
                    if (imagesx($image) * imagesy($image) > 16_000_000) {
                        $scale = 4000 / max(imagesx($image), imagesy($image));
                        $image = imagescale($image, (int) round(imagesx($image) * $scale), (int) round(imagesy($image) * $scale));
                    }
                    $image = $mime === 'image/jpeg' ? $this->upright($image, $binary) : $image;
                    imagesavealpha($image, true); // a signature drawn on the screen has a transparent background; without this it turns black
                    ob_start();
                    if ($mime === 'image/png') {
                        imagepng($image, null, 8);
                    } else {
                        imagejpeg($image, null, 90);
                    }
                    $cleaned = ob_get_clean();
                    imagedestroy($image);

                    if ($cleaned && strlen($cleaned) > 0) {
                        return $cleaned;
                    }
                }
            } catch (\Throwable $e) {
                // Return original if GD fails
            }
        }

        return $binary;
    }

    /** Applies the EXIF orientation of a JPEG; 2, 4, 5 and 7 are the mirrored forms. */
    private function upright(\GdImage $image, string $binary): \GdImage
    {
        $orientation = function_exists('exif_read_data') ? (int) (@exif_read_data('data://image/jpeg;base64,' . base64_encode($binary))['Orientation'] ?? 1) : 1;
        $angle = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        $image = $angle ? imagerotate($image, $angle, 0) : $image;
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    private function extensionForMime(string $mime): string
    {
        return match ($mime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }
}
