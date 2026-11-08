<?php

namespace App\Services\Import;

use PDO;

/** Shared-string table: PHP array up to the cap, a temporary SQLite file beyond it. */
final class SharedStrings
{
    /** @var array<int, string> */
    private array $memory = [];

    private int $count = 0;

    private ?PDO $db = null;

    private ?string $dbPath = null;

    private $select = null;

    private $insert = null;

    public function __construct(private readonly int $cap) {}

    public function add(string $text): void
    {
        if ($this->db === null && $this->count >= $this->cap) {
            $this->spill();
        }
        if ($this->db === null) {
            $this->memory[$this->count] = $text;
        } else {
            $this->insert->execute([$this->count, $text]);
        }
        $this->count++;
    }

    public function get(int $index): string
    {
        if ($this->db === null) {
            return $this->memory[$index] ?? '';
        }
        $this->select->execute([$index]);
        $v = $this->select->fetchColumn();

        return $v === false ? '' : (string) $v;
    }

    public function dispose(): void
    {
        $this->select = $this->insert = $this->db = null;
        if ($this->dbPath !== null) {
            @unlink($this->dbPath);
        }
    }

    private function spill(): void
    {
        $this->dbPath = tempnam(sys_get_temp_dir(), 'sst');
        $this->db = new PDO('sqlite:' . $this->dbPath);
        $this->db->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF; CREATE TABLE s (i INTEGER PRIMARY KEY, v TEXT)');
        $this->insert = $this->db->prepare('INSERT INTO s (i, v) VALUES (?, ?)');
        $this->select = $this->db->prepare('SELECT v FROM s WHERE i = ?');
        $this->db->beginTransaction();
        foreach ($this->memory as $i => $v) {
            $this->insert->execute([$i, $v]);
        }
        $this->memory = [];
    }
}
