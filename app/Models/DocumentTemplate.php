<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;

/**
 * Versioned template of a document type (feature 006). Statuses are validated here (Constitution VIII); one PUBLISHED template per
 * (type, year) is enforced here too. A template that was used is never edited: a new version is created instead.
 */
class DocumentTemplate extends Model
{
    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_PUBLISHED = 'PUBLISHED';
    public const STATUS_RETIRED = 'RETIRED';
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_RETIRED];

    /** Keys and enums allowed by contracts/template-config.schema.json. */
    private const CONFIG_KEYS = ['header', 'title', 'intro_phrase', 'visible_columns', 'show_fields', 'unit_word', 'signature_slots', 'footer_text', 'margins_mm', 'border_color'];
    private const COLUMNS = ['no', 'subject', 'max', 'min', 'coursework', 'round1', 'round2', 'total'];
    private const FIELDS = ['academic_number', 'mother_name', 'nationality', 'birth_date', 'national_or_passport', 'seat_no', 'branch', 'city', 'section'];

    protected $guarded = ['id'];

    protected $casts = ['config' => 'array', 'published_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (self $template): void {
            if (! in_array($template->status, self::STATUSES, true)) {
                throw new LogicException('حالة قالب غير صالحة: ' . $template->status);
            }
            self::assertValidConfig((array) $template->config);

            if ($template->status === self::STATUS_PUBLISHED) {
                $others = self::query()->where('document_type_id', $template->document_type_id)
                    ->where('status', self::STATUS_PUBLISHED)->where('id', '!=', $template->id ?? 0);
                $template->academic_year_id === null ? $others->whereNull('academic_year_id') : $others->where('academic_year_id', $template->academic_year_id);
                if ($others->exists()) {
                    throw new LogicException('يوجد قالب منشور واحد فقط لكل (نوع، عام): أحِل المنشور الحالي إلى مُسحَب أولاً.');
                }
            }
        });
        // Frozen once published: the config of a non-draft template never changes (an edit is a NEW version), and a retired one never returns.
        static::updating(function (self $template): void {
            $was = (string) $template->getOriginal('status');
            if ($was !== self::STATUS_DRAFT && $template->isDirty('config')) {
                throw new LogicException('القالب المنشور مُجمَّد: التعديل يتم بإنشاء إصدار جديد.');
            }
            if ($was === self::STATUS_RETIRED && $template->status !== self::STATUS_RETIRED) {
                throw new LogicException('القالب المسحوب لا يعود إلى الاستعمال.');
            }
            if ($was === self::STATUS_PUBLISHED && $template->status === self::STATUS_DRAFT) {
                throw new LogicException('القالب المنشور لا يعود مسودة.');
            }
        });
        static::deleting(fn () => throw new LogicException('قوالب الوثائق لا تُحذف؛ تُسحَب فقط.'));
    }

    /** Light validation of the template config against contracts/template-config.schema.json. */
    public static function assertValidConfig(array $config): void
    {
        foreach (['header', 'title', 'signature_slots'] as $required) {
            if (! array_key_exists($required, $config)) {
                throw new InvalidArgumentException("إعداد القالب ينقصه الحقل: {$required}");
            }
        }
        if ($unknown = array_diff(array_keys($config), self::CONFIG_KEYS)) {
            throw new InvalidArgumentException('حقول غير معروفة في إعداد القالب: ' . implode(',', $unknown));
        }
        if (! is_string($config['title']) || mb_strlen($config['title']) > 160) {
            throw new InvalidArgumentException('عنوان القالب غير صالح.');
        }
        $slots = $config['signature_slots'];
        if (! is_array($slots) || count($slots) < 1 || count($slots) > 4) {
            throw new InvalidArgumentException('عدد خانات التوقيع يجب أن يكون بين 1 و 4.');
        }
        foreach ($slots as $slot) {
            if (! is_array($slot) || empty($slot['slot_key']) || ! is_string($slot['slot_key'])) {
                throw new InvalidArgumentException('خانة توقيع بلا slot_key.');
            }
        }
        foreach (['visible_columns' => self::COLUMNS, 'show_fields' => self::FIELDS] as $key => $allowed) {
            if (isset($config[$key]) && (! is_array($config[$key]) || array_diff($config[$key], $allowed))) {
                throw new InvalidArgumentException("قيمة غير مسموحة في {$key}.");
            }
        }
        if (isset($config['unit_word']) && ! in_array($config['unit_word'], ['قسم', 'وحدة'], true)) {
            throw new InvalidArgumentException('unit_word غير صالح.');
        }
        if (isset($config['border_color']) && ! preg_match('/^#[0-9a-fA-F]{6}$/', (string) $config['border_color'])) {
            throw new InvalidArgumentException('border_color غير صالح.');
        }
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class, 'document_type_id');
    }
}
