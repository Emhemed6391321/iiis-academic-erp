<?php

namespace App\Services\Teachers;

use App\Models\Branch;
use App\Models\User;
use App\Services\AdminSettingsService;

/** Header, signatures and print line of the department's printed sheets, for views extending teachers.print._sheet. */
class TeacherSheet
{
    /**
     * @param  array<string, mixed>  $data  the sheet's own values
     * @return array<string, mixed> the `$p` payload
     */
    public static function payload(User $user, string $title, ?int $branchId, array $data = [], bool $landscape = false, bool $signed = true): array
    {
        $profile = AdminSettingsService::getInstituteProfile();
        $branch = $branchId ? Branch::query()->find($branchId)?->name : null;
        $slots = AdminSettingsService::getSignatoriesFor('teachers_sheet', $branchId);
        // a sheet of all branches is signed centrally: there is no institute director to sign it
        $keys = $branchId ? ['prepared_by', 'approved_by'] : ['prepared_by', 'central_approved_by'];

        return array_merge($data, [
            'title' => $title,
            'landscape' => $landscape,
            'branch' => $branch ?? 'كل الفروع',
            'header' => [
                'gov' => $profile['state_name'], 'ministry' => $profile['supervising_body'], 'department' => $profile['supervising_department'],
                'institute' => $profile['institute_name'] . ($branch ? ' - ' . $branch : ''),
            ],
            'signatories' => $signed ? array_values(array_map(
                fn ($k) => ['title' => $slots[$k]['title'], 'name' => $slots[$k]['name']],
                array_filter($keys, fn ($k) => isset($slots[$k])),
            )) : [],
            'printed_by' => $user->name,
            'printed_at' => now()->format('Y-m-d H:i'),
        ]);
    }
}
