<?php

namespace Tests\Unit\Load;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Load\LoadGuard;

/** T092: the load harness refuses any database that is not a dedicated load-test file. */
class LoadGuardTest extends TestCase
{
    private string $tmp;

    private string $base;

    protected function setUp(): void
    {
        $this->tmp = str_replace('\\', '/', sys_get_temp_dir());
        $this->base = dirname(__DIR__, 3);
    }

    private function check(?string $path, bool $copy = false): string
    {
        return LoadGuard::check($path, $copy, null, [$this->tmp], $this->base);
    }

    public function test_accepts_a_load_file_in_temp(): void
    {
        $this->assertStringEndsWith('/marks_load_1.sqlite', $this->check($this->tmp . '/marks_load_1.sqlite'));
    }

    public function test_refuses_empty_path(): void
    {
        $this->expectException(RuntimeException::class);
        $this->check('');
    }

    public function test_refuses_name_without_load(): void
    {
        $this->expectException(RuntimeException::class);
        $this->check($this->tmp . '/database.sqlite');
    }

    public function test_refuses_the_default_application_database_even_with_the_copy_flag(): void
    {
        $this->expectException(RuntimeException::class);
        LoadGuard::check($this->base . '/database/database.sqlite', true, null, [$this->tmp], $this->base);
    }

    public function test_refuses_a_protected_path_that_contains_load_in_its_name(): void
    {
        $this->expectException(RuntimeException::class);
        LoadGuard::check($this->tmp . '/live_load.sqlite', true, [$this->tmp . '/sub/../live_load.sqlite'], [$this->tmp], $this->base);
    }

    public function test_refuses_dot_dot_tricks_to_the_default_database(): void
    {
        $this->expectException(RuntimeException::class);
        $this->check($this->tmp . '/load/../../' . basename($this->base) . '/database/database.sqlite');
    }

    public function test_refuses_wrong_extension(): void
    {
        $this->expectException(RuntimeException::class);
        $this->check($this->tmp . '/marks_load.txt');
    }

    public function test_refuses_outside_temp_without_the_copy_flag_and_accepts_with_it(): void
    {
        $outside = $this->base . '/storage/restored_load_copy.sqlite';
        try {
            $this->check($outside);
            $this->fail('should refuse');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertStringEndsWith('restored_load_copy.sqlite', $this->check($outside, true));
    }

    public function test_refuses_the_application_database_directory_without_the_flag(): void
    {
        $this->expectException(RuntimeException::class);
        $this->check($this->base . '/database/my_load.sqlite');
    }
}
