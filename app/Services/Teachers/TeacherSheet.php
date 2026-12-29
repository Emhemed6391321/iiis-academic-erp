<?php

namespace App\Services\Teachers;

use App\Models\Branch;
use App\Models\User;
use App\Services\AdminSettingsService;
use App\Support\InstituteClock;

/** Header, signatures and print line of the department's printed sheets, for views extending documents._print_layout. */
class TeacherSheet
{
    /**
     * @param  array<string, mixed>  $data  the sheet's own values
     * @param  string  $directory  the signature directory (the textbook store prints through here too)
     * @param  list<string>|null  $slotKeys  the slots to print, when they are not the usual two
     * @return array<string, mixed> the `$p` payload
     */
    public static function payload(User $user, string $title, ?int $branchId, array $data = [], bool $landscape = false, bool $signed = true, string $directory = 'teachers_sheet', ?array $slotKeys = null): array
    {
        $branch = $branchId ? Branch::query()->find($branchId)?->name : null;
        $slots = AdminSettingsService::getSignatoriesFor($directory, $branchId);
        // a sheet of all branches is signed centrally: there is no institute director to sign it
        $keys = $slotKeys ?? ($branchId ? ['prepared_by', 'approved_by'] : ['prepared_by', 'central_approved_by']);

        return array_merge($data, [
            'title' => $title,
            'landscape' => $landscape,
            'branch' => $branch ?? 'كل الفروع',
            'header' => AdminSettingsService::letterhead($branch),
            'signatories' => $signed ? array_values(array_map(
                fn ($k) => ['title' => $slots[$k]['title'], 'name' => $slots[$k]['name']],
                array_filter($keys, fn ($k) => isset($slots[$k])),
            )) : [],
            'printed_by' => $user->name,
            'printed_at' => InstituteClock::show(now()),
        ]);
    }
}
