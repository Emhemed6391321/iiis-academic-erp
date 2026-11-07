<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/** Query counter for the "writes nothing" proofs (SC-011 / FR-064 / FR-078): collects every non-SELECT statement. */
trait CountsWrites
{
    /** @var string[] */
    private array $writes = [];

    protected function startWriteCounter(): void
    {
        $this->writes = [];
        DB::listen(function ($query): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });
    }

    /** @return string[] */
    protected function writes(): array
    {
        return $this->writes;
    }
}
