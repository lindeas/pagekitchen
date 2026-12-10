<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Minimal HTTP response value object.
 *
 * Keeping status, headers, and body together lets routing and controllers be
 * tested without depending on the web server environment. `send()` is the
 * only method that crosses back into PHP's global output functions.
 */

final class Response
{
    public function __construct(
        private string $body,
        private int $status = 200,
        private array $headers = []
    ) {}

    public static function redirect(string $location, int $status = 301): self
    {
        return new self('', $status, ['Location' => $location]);
    }

    /** Response body, mainly for tests and non-server rendering pipelines. */
    public function body(): string
    {
        return $this->body;
    }

    /** HTTP status code, mainly for tests and non-server rendering pipelines. */
    public function status(): int
    {
        return $this->status;
    }

    /** Response headers as name => value, mainly for tests. */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Emit the response through PHP's header and output layer.
     * HEAD responses keep their status and headers but omit the body.
     */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $this->body;
        }
    }
}
