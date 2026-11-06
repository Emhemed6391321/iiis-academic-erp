<?php

namespace App\Services\Registration;

use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\StudyYear;

/**
 * Single source of truth for "what is mandatory for THIS student": the wizard calls it through the
 * resolve endpoint and the server calls it on submit and on HQ approval, so UI and server cannot drift.
 */
class RegistrationRequirementResolver
{
    public const CATEGORIES = ['LIBYAN', 'LIBYAN_NO_NATIONAL_ID', 'OTHER'];

    public function __construct(private RegistrationRequirementsRepository $repository)
    {
    }

    /** Context flags computed from raw input (never arbitrary code). */
    public function context(array $input): array
    {
        $category = in_array($input['nationality_category'] ?? null, self::CATEGORIES, true) ? $input['nationality_category'] : 'LIBYAN';
        $hasDisability = filter_var($input['has_disability'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $disabilityType = trim((string) ($input['disability_type'] ?? ''));

        $levelOrder = 0;
        if (! empty($input['current_study_year_id'])) {
            $levelOrder = (int) StudyYear::whereKey($input['current_study_year_id'])->value('level_order');
        }

        return [
            'nationality_category' => $category,
            'studied_abroad' => filter_var($input['studied_abroad'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'has_disability' => $hasDisability,
            'blind' => $hasDisability && in_array($disabilityType, Student::BLIND_DISABILITY_LABELS, true),
            'study_type' => (string) ($input['study_type'] ?? ''),
            'level_order' => $levelOrder,
        ];
    }

    public function contextForStudent(Student $student): array
    {
        return $this->context([
            'nationality_category' => $student->nationality_category,
            'studied_abroad' => $student->studied_abroad,
            'has_disability' => $student->has_disability,
            'disability_type' => $student->disability_type,
            'study_type' => $student->study_type,
            'current_study_year_id' => $student->current_study_year_id,
        ]);
    }

    /** @return array{fields: array, documents: array, steps: array, context: array, version: int} */
    public function resolve(array $input): array
    {
        $context = $this->context($input);
        $req = $this->repository->load();
        $resolved = self::resolveFrom($req, $context);

        return $resolved + ['steps' => $req['steps'] ?? [], 'context' => $context, 'version' => (int) ($req['version'] ?? 1)];
    }

    /** @return array{fields: array, documents: array} */
    public function resolveForContext(array $context): array
    {
        return self::resolveFrom($this->repository->load(), $context);
    }

    /** @return string[] mandatory DOCUMENT_TYPES keys for the context */
    public function requiredDocumentTypes(array $context): array
    {
        $resolved = self::resolveFrom($this->repository->load(), $context);

        return array_values(array_map(
            fn ($d) => $d['type'],
            array_filter($resolved['documents'], fn ($d) => $d['required'])
        ));
    }

    /**
     * Pure evaluation of a requirements document for a context. A key listed several times is the OR of its
     * matching entries (mandatory if any matching entry says so).
     *
     * @return array{fields: array<int,array>, documents: array<int,array>}
     */
    public static function resolveFrom(array $req, array $context): array
    {
        $fields = [];
        foreach ((array) ($req['fields'] ?? []) as $f) {
            if (! isset($f['key']) || ! self::matches($f['when'] ?? null, $context)) {
                continue;
            }
            $key = $f['key'];
            $required = (bool) ($f['required'] ?? false);
            if (isset($fields[$key])) {
                $fields[$key]['required'] = $fields[$key]['required'] || $required;
                continue;
            }
            $fields[$key] = [
                'key' => $key,
                'label' => RegistrationRequirementsRepository::FIELD_CATALOG[$key][0] ?? $key,
                'step' => (int) ($f['step'] ?? (RegistrationRequirementsRepository::FIELD_CATALOG[$key][1] ?? 1)),
                'required' => $required,
                'rules' => (object) ($f['rules'] ?? []),
            ];
        }

        $documents = [];
        foreach ((array) ($req['documents'] ?? []) as $d) {
            if (! isset($d['type']) || ! self::matches($d['when'] ?? null, $context)) {
                continue;
            }
            $type = $d['type'];
            $required = (bool) ($d['required'] ?? false);
            if (isset($documents[$type])) {
                $documents[$type]['required'] = $documents[$type]['required'] || $required;
                continue;
            }
            $documents[$type] = [
                'type' => $type,
                'label' => StudentDocument::DOCUMENT_TYPES[$type] ?? $type,
                'required' => $required,
            ];
        }

        // `rules` is an object for JSON; callers needing arrays cast it.
        return ['fields' => array_values($fields), 'documents' => array_values($documents)];
    }

    private static function matches(mixed $when, array $context): bool
    {
        if (empty($when) || ! is_array($when)) {
            return true;
        }
        foreach ($when as $flag => $allowed) {
            $actual = self::norm($context[$flag] ?? null);
            $ok = false;
            foreach ((array) $allowed as $value) {
                if (self::norm($value) === $actual) {
                    $ok = true;
                    break;
                }
            }
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    private static function norm(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }

        return (string) $v;
    }
}
