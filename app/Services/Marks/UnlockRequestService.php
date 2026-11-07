<?php

namespace App\Services\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use App\Models\Marks\Mark;
use App\Models\Marks\UnlockRequest;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * The contract surface other features call (INTEGRATION 4.8): the appeal hook of feature 005. Everything else lives in
 * {@see UnlockService}; an appeal-born request follows exactly the same decision path as a branch request.
 */
class UnlockRequestService
{
    public function __construct(private readonly UnlockService $unlocks) {}

    /**
     * An appeal outcome asks for the cell to be corrected: creates a PENDING request with origin APPEAL.
     * The requester is the signed-in user unless given.
     *
     * @throws InvalidMarkInput when the cell is not approved, already has an open request, or the value is illegal
     */
    public function createFromAppeal(int $appealId, int $markId, mixed $requestedValue, string $reason, ?User $requester = null): UnlockRequest
    {
        $requester ??= Auth::user();
        if ($requester === null) {
            throw new InvalidMarkInput('يلزم مستخدم مسجّل لتقديم طلب فك الاعتماد.');
        }
        $mark = Mark::withoutGlobalScopes()->findOrFail($markId);

        return $this->unlocks->create($mark, $requester, $requestedValue, null, $reason, UnlockRequest::ORIGIN_APPEAL, $appealId);
    }
}
