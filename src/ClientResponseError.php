<?php

declare(strict_types=1);

namespace Coronet;

use RuntimeException;
use Throwable;

class ClientResponseError extends RuntimeException
{
    public string $url;

    public int $status;

    /** @var array<string, mixed> */
    public array $response;

    public bool $isAbort;

    public ?Throwable $originalError;

    /**
     * @param array<string, mixed> $response
     */
    public function __construct(
        string $url = '',
        int $status = 0,
        array $response = [],
        bool $isAbort = false,
        ?Throwable $originalError = null,
        ?string $message = null,
    ) {
        $this->url = $url;
        $this->status = $status;
        $this->response = $response;
        $this->isAbort = $isAbort;
        $this->originalError = $originalError;

        if ($message === null || $message === '') {
            $responseMessage = $response['message'] ?? null;
            if (is_string($responseMessage) && $responseMessage !== '') {
                $message = $responseMessage;
            } elseif ($isAbort) {
                $message = 'The request was aborted.';
            } elseif ($originalError !== null && $originalError->getMessage() !== '') {
                $message = $originalError->getMessage();
            } else {
                $message = 'Something went wrong.';
            }
        }

        parent::__construct($message, $status);
    }

    /**
     * Field-level validation errors (the server response "data" object).
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $data = $this->response['data'] ?? [];

        return is_array($data) ? $data : [];
    }
}
