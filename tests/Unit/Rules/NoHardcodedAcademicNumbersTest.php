<?php

namespace Tests\Unit\Rules;

use PHPUnit\Framework\TestCase;

/**
 * T015 / G20b / SC-002: no academic number literal in app/Domain/Rules.
 * Allowed literals: 0, 1, 100 (mark scale) and 10000 (basis-point scale). Scale constants declared
 * with `const NAME = n;` inside Support/Decimal.php and Support/Rounding.php are the only other exception.
 */
final class NoHardcodedAcademicNumbersTest extends TestCase
{
    private const ALLOWED = ['0', '1', '100', '10000'];
    private const SCALE_FILES = ['Decimal.php', 'Rounding.php'];

    public function test_no_academic_numeric_literal_in_the_pure_engine(): void
    {
        $files = NoDatabaseAccessInEngineTest::engineFiles();
        $this->assertNotEmpty($files, 'app/Domain/Rules must contain the pure engine sources');

        $violations = [];
        foreach ($files as $file) {
            $tokens = token_get_all((string) file_get_contents($file));
            foreach ($tokens as $i => $token) {
                if (! is_array($token) || ! in_array($token[0], [T_LNUMBER, T_DNUMBER], true)) {
                    continue;
                }
                if (in_array($token[1], self::ALLOWED, true)) {
                    continue;
                }
                if (in_array(basename($file), self::SCALE_FILES, true) && self::isScaleConstant($tokens, $i)) {
                    continue;
                }
                $violations[] = basename($file) . ':' . $token[2] . ' literal ' . $token[1];
            }
        }

        $this->assertSame([], $violations);
    }

    private static function isScaleConstant(array $tokens, int $index): bool
    {
        $i = self::previous($tokens, $index);
        if ($i === null || $tokens[$i] !== '=') {
            return false;
        }
        $i = self::previous($tokens, $i);
        if ($i === null || ! is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING) {
            return false;
        }
        $i = self::previous($tokens, $i);

        return $i !== null && is_array($tokens[$i]) && $tokens[$i][0] === T_CONST;
    }

    private static function previous(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $i;
        }

        return null;
    }
}
