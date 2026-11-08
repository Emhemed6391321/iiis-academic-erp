<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Reference row of an official document type (feature 006). Seeded by migration; never deleted (issued documents point at it). */
class DocumentType extends Model
{
    public const SCOPE_BRANCH = 'BRANCH';
    public const SCOPE_CENTRAL = 'CENTRAL';

    protected $guarded = ['id'];

    protected $casts = [
        'requires_results_approval' => 'boolean',
        'requires_central_approval' => 'boolean',
        'requires_signatories' => 'array',
        'is_active' => 'boolean',
    ];

    public function templates(): HasMany
    {
        return $this->hasMany(DocumentTemplate::class);
    }

    /** The permission an issuer needs for this type. */
    public function issuePermission(): string
    {
        return $this->scope === self::SCOPE_CENTRAL ? 'documents.issue_central' : 'documents.issue_branch';
    }

    /** Template fallback (FR edge): the PUBLISHED template of the year, else the type default (year NULL), else null. */
    public function publishedTemplate(?int $academicYearId): ?DocumentTemplate
    {
        $published = $this->templates()->where('status', DocumentTemplate::STATUS_PUBLISHED);
        if ($academicYearId !== null) {
            $forYear = (clone $published)->where('academic_year_id', $academicYearId)->orderByDesc('version')->first();
            if ($forYear) {
                return $forYear;
            }
        }

        return (clone $published)->whereNull('academic_year_id')->orderByDesc('version')->first();
    }
}
