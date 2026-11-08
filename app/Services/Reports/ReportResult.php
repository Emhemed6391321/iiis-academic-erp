<?php

namespace App\Services\Reports;

/**
 * The one shape every report returns (contracts/http-api.md "شكل الاستجابة الموحّد"). The screen, the Excel file and the PDF
 * are all built from THIS array, so their numbers can never differ (SC-005).
 */
final class ReportResult
{
    /**
     * @param  list<array{key: string, label: string, type?: string}>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $totals
     * @param  array<string, mixed>  $meta
     * @param  ?array<string, mixed>  $pagination
     */
    public function __construct(
        public readonly string $report,
        public readonly string $title,
        public readonly array $columns,
        public readonly array $rows,
        public readonly array $totals = [],
        public readonly array $meta = [],
        public readonly ?array $pagination = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'report' => $this->report, 'title' => $this->title, 'columns' => $this->columns, 'rows' => $this->rows,
            'totals' => (object) $this->totals, 'meta' => $this->meta, 'pagination' => $this->pagination,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self($data['report'], $data['title'], $data['columns'], $data['rows'], (array) $data['totals'], $data['meta'], $data['pagination']);
    }
}
