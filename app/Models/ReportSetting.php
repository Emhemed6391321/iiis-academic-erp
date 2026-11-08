<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Editable operational limit of the reports (feature 008). Changes are audited (REPORT_SETTING_CHANGED). */
class ReportSetting extends Model
{
    public const KEYS = ['outlier_threshold', 'export_row_cap', 'periodic_due_days'];

    protected $table = 'report_settings';

    protected $guarded = ['id'];

    protected $casts = ['value' => 'json'];
}
