<?php

namespace App\Exceptions\Results;

/**
 * A capability that the release state of the (branch, year, round) does not open yet (contracts/results-api.md):
 * 422 `gate_denied` with {capability, release_state, required_state}; an appeal after its deadline is `deadline_passed`.
 */
class GateDenied extends ResultsException
{
    public static function for(string $capability, string $releaseState, string $requiredState): self
    {
        return new self(
            'هذه العملية غير متاحة في حالة الإعلان الحالية للنتائج.',
            'gate_denied',
            422,
            ['capability' => $capability, 'release_state' => $releaseState, 'required_state' => $requiredState],
        );
    }

    public static function deadlinePassed(string $capability, string $releaseState, string $requiredState, string $deadlineAt): self
    {
        return new self(
            'انتهت مهلة تقديم الطعون لهذه النتائج.',
            'deadline_passed',
            422,
            ['capability' => $capability, 'release_state' => $releaseState, 'required_state' => $requiredState, 'appeal_deadline_at' => $deadlineAt],
        );
    }
}
