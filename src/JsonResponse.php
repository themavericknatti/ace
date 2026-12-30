<?php

namespace Ace;

class JsonResponse
{
    protected string $encodedBody;
    protected int $responseStatus;
    protected array $responseHeaders;

    public function __construct(
        mixed $data,
        int $statusCode = 200,
        int $options = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        array $headers = []
    ) {
        $body = json_encode($data, $options);
        if ($body === false) {
            $body = json_encode([
                'success' => false,
                'status' => 'error',
                'message' => 'Unable to encode JSON response.',
                'code' => 500,
            ]);
            $statusCode = 500;
        }

        $this->encodedBody = $body;
        $this->responseStatus = $statusCode;
        $this->responseHeaders = ['Content-Type' => 'application/json; charset=utf-8'];

        foreach ($headers as $name => $value) {
            foreach (array_keys($this->responseHeaders) as $defaultName) {
                if (strcasecmp((string) $name, $defaultName) === 0) {
                    unset($this->responseHeaders[$defaultName]);
                }
            }
            $this->responseHeaders[(string) $name] = (string) $value;
        }
    }

    public function body(): string
    {
        return $this->encodedBody;
    }

    public function statusCode(): int
    {
        return $this->responseStatus;
    }

    public function headers(): array
    {
        return $this->responseHeaders;
    }
}