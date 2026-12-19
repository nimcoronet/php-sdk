<?php

declare(strict_types=1);

namespace Coronet;

use RuntimeException;

class CurlTransport implements HttpTransport
{
    public function send(HttpRequest $request): HttpResponse
    {
        if ($request->url === '') {
            throw new RuntimeException('Cannot send a request with an empty URL.');
        }
        if ($request->method === '') {
            throw new RuntimeException('Cannot send a request with an empty method.');
        }

        $ch = curl_init();
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize curl.');
        }

        /** @var array<string, string> $responseHeaders */
        $responseHeaders = [];

        $headerLines = [];
        foreach ($request->headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $hasExpect = false;
        foreach ($request->headers as $name => $value) {
            if (strcasecmp($name, 'Expect') === 0) {
                $hasExpect = true;
                break;
            }
        }
        if (!$hasExpect) {
            $headerLines[] = 'Expect:';
        }

        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $trimmed = trim($line);
                if ($trimmed === '') {
                    return $length;
                }
                if (stripos($trimmed, 'HTTP/') === 0) {
                    $responseHeaders = [];

                    return $length;
                }
                $pos = strpos($trimmed, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($trimmed, 0, $pos)));
                    $value = trim(substr($trimmed, $pos + 1));
                    $responseHeaders[$name] = $value;
                }

                return $length;
            },
        ];

        if ($request->timeout > 0) {
            $options[CURLOPT_TIMEOUT_MS] = max(1, (int) round($request->timeout * 1000));
            $options[CURLOPT_CONNECTTIMEOUT_MS] = max(1, (int) round($request->timeout * 1000));
        }

        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }

        curl_setopt_array($ch, $options);

        $body = curl_exec($ch);
        if ($body === false) {
            $errorNumber = curl_errno($ch);
            $errorMessage = curl_error($ch);
            curl_close($ch);

            throw new RuntimeException(
                $errorMessage !== '' ? $errorMessage : 'cURL request failed (error ' . $errorNumber . ').',
                $errorNumber,
            );
        }

        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        return new HttpResponse(
            $status,
            is_string($body) ? $body : '',
            $responseHeaders,
            is_string($effectiveUrl) && $effectiveUrl !== '' ? $effectiveUrl : $request->url,
        );
    }

    public function stream(HttpRequest $request, callable $onChunk): HttpResponse
    {
        if ($request->url === '') {
            throw new RuntimeException('Cannot send a request with an empty URL.');
        }
        if ($request->method === '') {
            throw new RuntimeException('Cannot send a request with an empty method.');
        }

        $ch = curl_init();
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize curl.');
        }

        /** @var array<string, string> $responseHeaders */
        $responseHeaders = [];
        $status = 0;
        $aborted = false;
        $errorBody = '';

        $headerLines = [];
        foreach ($request->headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $hasExpect = false;
        foreach ($request->headers as $name => $value) {
            if (strcasecmp($name, 'Expect') === 0) {
                $hasExpect = true;
                break;
            }
        }
        if (!$hasExpect) {
            $headerLines[] = 'Expect:';
        }

        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders, &$status): int {
                $length = strlen($line);
                $trimmed = trim($line);
                if ($trimmed === '') {
                    return $length;
                }
                if (stripos($trimmed, 'HTTP/') === 0) {
                    $responseHeaders = [];
                    if (preg_match('/^HTTP\/\S+\s+(\d{3})/i', $trimmed, $matches) === 1) {
                        $status = (int) $matches[1];
                    }

                    return $length;
                }
                $pos = strpos($trimmed, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($trimmed, 0, $pos)));
                    $value = trim(substr($trimmed, $pos + 1));
                    $responseHeaders[$name] = $value;
                }

                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$status, &$aborted, &$errorBody, $onChunk): int {
                $length = strlen($chunk);
                if ($status >= 400) {
                    $errorBody .= $chunk;

                    return $length;
                }
                $continue = $onChunk($chunk);
                if ($continue === false) {
                    $aborted = true;

                    return 0;
                }

                return $length;
            },
        ];

        if ($request->timeout > 0) {
            $options[CURLOPT_TIMEOUT_MS] = max(1, (int) round($request->timeout * 1000));
            $options[CURLOPT_CONNECTTIMEOUT_MS] = max(1, (int) round($request->timeout * 1000));
        } else {
            $options[CURLOPT_CONNECTTIMEOUT_MS] = 30000;
        }

        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }

        curl_setopt_array($ch, $options);

        $result = curl_exec($ch);
        if ($result === false && !$aborted) {
            $errorNumber = curl_errno($ch);
            $errorMessage = curl_error($ch);
            curl_close($ch);

            throw new RuntimeException(
                $errorMessage !== '' ? $errorMessage : 'cURL request failed (error ' . $errorNumber . ').',
                $errorNumber,
            );
        }

        $infoStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($infoStatus !== 0) {
            $status = $infoStatus;
        }
        $effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        return new HttpResponse(
            $status,
            $status >= 400 ? $errorBody : '',
            $responseHeaders,
            is_string($effectiveUrl) && $effectiveUrl !== '' ? $effectiveUrl : $request->url,
        );
    }
}
