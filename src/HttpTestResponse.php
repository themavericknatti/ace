<?php

namespace Ace;

final class HttpTestResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        private readonly int $statusCode,
        private readonly array $headers,
        private readonly string $content,
    ) {
    }

    public function status(): int
    {
        return $this->statusCode;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function body(): string
    {
        return $this->content;
    }

    public function content(): string
    {
        return $this->content;
    }

    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $headerName => $value) {
            if (strcasecmp($headerName, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    public function json(): mixed
    {
        try {
            return json_decode($this->content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('The HTTP test response does not contain valid JSON.', 0, $exception);
        }
    }

    public function assertStatus(int $expected): self
    {
        if ($this->statusCode !== $expected) {
            throw new \RuntimeException("Expected HTTP status {$expected}, received {$this->statusCode}.");
        }

        return $this;
    }

    public function assertHeader(string $name, string $expected): self
    {
        $actual = $this->header($name);
        if ($actual !== $expected) {
            throw new \RuntimeException("Expected response header {$name}: {$expected}; received " . ($actual ?? 'no header') . '.');
        }

        return $this;
    }

    public function assertJsonPath(string $path, mixed $expected): self
    {
        $value = $this->json();
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                throw new \RuntimeException("Expected JSON path '{$path}' to exist.");
            }
            $value = $value[$segment];
        }

        if ($value !== $expected) {
            throw new \RuntimeException("JSON path '{$path}' did not match the expected value.");
        }

        return $this;
    }

    public function assertJson(array $expectedSubset): self
    {
        $actual = $this->json();
        if (!is_array($actual) || !$this->containsSubset($actual, $expectedSubset)) {
            throw new \RuntimeException('The response JSON does not contain the expected data.');
        }

        return $this;
    }

    public function assertSee(string $text): self
    {
        if (!str_contains($this->content, $text)) {
            throw new \RuntimeException('The response body does not contain the expected text.');
        }

        return $this;
    }

    public function assertDontSee(string $text): self
    {
        if (str_contains($this->content, $text)) {
            throw new \RuntimeException('The response body contains text that was expected to be absent.');
        }

        return $this;
    }

    private function containsSubset(array $actual, array $expected): bool
    {
        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $actual)) {
                return false;
            }
            if (is_array($value) && (!is_array($actual[$key]) || !$this->containsSubset($actual[$key], $value))) {
                return false;
            }
            if (!is_array($value) && $actual[$key] !== $value) {
                return false;
            }
        }

        return true;
    }
}