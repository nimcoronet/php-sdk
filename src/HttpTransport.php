<?php

declare(strict_types=1);

namespace Coronet;

interface HttpTransport
{
    /**
     * Performs the HTTP request and returns the raw response.
     *
     * Transport failures should throw a Throwable; the client wraps them in a
     * ClientResponseError.
     */
    public function send(HttpRequest $request): HttpResponse;

    /**
     * Performs a streaming HTTP request, invoking $onChunk for every received
     * body chunk. Returning false from $onChunk aborts the transfer early and
     * returns the response received so far.
     *
     * For error responses (status >= 400) the raw body is returned in
     * HttpResponse::$body and $onChunk is not invoked.
     *
     * @param callable(string): (bool|void) $onChunk
     */
    public function stream(HttpRequest $request, callable $onChunk): HttpResponse;
}
