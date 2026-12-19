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
}
