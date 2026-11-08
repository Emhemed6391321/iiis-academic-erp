<?php

namespace App\Services\Import;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** A refusal with a stable code, an Arabic message and an HTTP status; rendered in the project envelope {success,status,code,message,errors?}. */
class ImportException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $errors
     * @param  array<string, mixed>  $data
     */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422, public readonly array $errors = [], public readonly array $data = [])
    {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        $body = ['success' => false, 'status' => 'error', 'code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->errors !== []) {
            $body['errors'] = $this->errors;
        }
        if ($this->data !== []) {
            $body['data'] = $this->data;
        }

        return response()->json($body, $this->httpStatus);
    }
}
