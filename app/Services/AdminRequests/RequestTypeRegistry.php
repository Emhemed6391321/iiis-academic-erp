<?php

namespace App\Services\AdminRequests;

use App\Services\AdminRequests\Handlers\NullHandler;
use App\Services\AdminRequests\Handlers\RequestHandler;

/**
 * Reads config/admin_requests.php. Adding a type = one config entry + one handler class (FR-037).
 * Never touches the permissions table: a type owned by a later feature names a permission that may not exist yet.
 */
class RequestTypeRegistry
{
    public function all(): array
    {
        return (array) config('admin_requests.types', []);
    }

    public function has(string $type): bool
    {
        return isset($this->all()[$type]);
    }

    public function get(string $type): ?array
    {
        return $this->all()[$type] ?? null;
    }

    public function label(string $type): string
    {
        return $this->get($type)['label'] ?? $type;
    }

    public function decidePermission(string $type): ?string
    {
        return $this->get($type)['decide_permission'] ?? null;
    }

    public function handler(string $type): RequestHandler
    {
        $class = $this->get($type)['handler'] ?? NullHandler::class;

        return app($class);
    }

    /** @return string[] types a user may create from the UI */
    public function enabledInUi(): array
    {
        return array_keys(array_filter($this->all(), fn ($t) => ! empty($t['enabled_in_ui'])));
    }

    /** @return array{0:string,1:string} [title, body] with {request_no} {decision_no} {notes} placeholders replaced */
    public function notice(string $type, string $outcome, array $vars): ?array
    {
        $key = $outcome === 'APPROVED' ? 'approved' : 'rejected';
        $template = $this->get($type)['notice'][$key] ?? '';
        if ($template === '' || ! str_contains($template, '|')) {
            return null;
        }
        [$title, $body] = explode('|', $template, 2);
        $replace = [];
        foreach ($vars as $k => $v) {
            $replace['{' . $k . '}'] = (string) $v;
        }

        return [strtr($title, $replace), strtr($body, $replace)];
    }
}
