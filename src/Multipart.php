<?php

declare(strict_types=1);

namespace Coronet;

use CURLFile;
use CURLStringFile;
use DateTimeInterface;
use JsonException;
use stdClass;

/**
 * Multipart/form-data builder mirroring the JS SDK conventions:
 * scalar fields are plain parts, non-scalar fields are collected into a
 * single "@jsonPayload" part, and file fields become file parts.
 *
 * @internal
 */
final class Multipart
{
    /**
     * Checks whether a body value contains a file upload.
     */
    public static function hasFiles(mixed $body): bool
    {
        if (!is_array($body)) {
            return self::isFile($body);
        }
        foreach ($body as $value) {
            if (self::isFile($value)) {
                return true;
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (self::isFile($item)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public static function isFile(mixed $value): bool
    {
        if ($value instanceof FileUpload || $value instanceof CURLFile) {
            return true;
        }

        return class_exists('CURLStringFile') && $value instanceof CURLStringFile;
    }

    /**
     * Builds the multipart body and returns the raw body plus content type.
     *
     * @param array<string, mixed> $body
     * @param array<mixed, mixed> $explicitFiles
     * @return array{body: string, contentType: string}
     * @throws JsonException
     */
    public static function prepare(array $body, array $explicitFiles = []): array
    {
        $boundary = '----coronet-' . bin2hex(random_bytes(12));
        $plain = [];
        $jsonPayload = [];
        $hasJsonPayload = false;
        /** @var list<array{field: string, file: array{filename: string, contents: string, contentType: string}}> $files */
        $files = [];

        foreach ($body as $field => $value) {
            $fieldName = (string) $field;
            if (self::isFile($value)) {
                $files[] = ['field' => $fieldName, 'file' => self::describeFile($value)];
                continue;
            }
            if (is_array($value)) {
                $allFiles = $value !== [] && self::allFiles($value);
                if ($allFiles) {
                    foreach ($value as $item) {
                        $files[] = ['field' => $fieldName, 'file' => self::describeFile($item)];
                    }
                    continue;
                }
                $fileItems = [];
                $nonFileItems = [];
                foreach ($value as $item) {
                    if (self::isFile($item)) {
                        $fileItems[] = $item;
                    } else {
                        $nonFileItems[] = $item;
                    }
                }
                if ($fileItems !== []) {
                    $jsonPayload[$fieldName] = $nonFileItems;
                    $hasJsonPayload = true;
                    $fileField = $fieldName;
                    if (!str_starts_with($fileField, '+') && !str_ends_with($fileField, '+')) {
                        $fileField .= '+';
                    }
                    foreach ($fileItems as $item) {
                        $files[] = ['field' => $fileField, 'file' => self::describeFile($item)];
                    }
                    continue;
                }
                $jsonPayload[$fieldName] = $value;
                $hasJsonPayload = true;
                continue;
            }
            if ($value === null) {
                $jsonPayload[$fieldName] = null;
                $hasJsonPayload = true;
                continue;
            }
            if ($value instanceof DateTimeInterface) {
                $jsonPayload[$fieldName] = Util::formatDateIso($value);
                $hasJsonPayload = true;
                continue;
            }
            if (is_bool($value)) {
                $plain[] = [$fieldName, $value ? 'true' : 'false'];
            } elseif (is_int($value) || is_float($value)) {
                $plain[] = [$fieldName, Util::numberToString($value)];
            } elseif (is_string($value)) {
                $plain[] = [$fieldName, $value];
            } elseif (is_object($value)) {
                $jsonPayload[$fieldName] = $value;
                $hasJsonPayload = true;
            } else {
                $plain[] = [$fieldName, (string) $value];
            }
        }

        // Explicit files are keyed by field name; list entries are ignored
        // unless they carry a string key.
        foreach ($explicitFiles as $field => $fileValue) {
            if (is_string($field)) {
                $entries = is_array($fileValue) && !self::isFile($fileValue) ? $fileValue : [$fileValue];
                foreach ($entries as $entry) {
                    if (self::isFile($entry)) {
                        $files[] = ['field' => $field, 'file' => self::describeFile($entry)];
                    }
                }
            }
        }

        $bodyString = '';
        foreach ($plain as [$name, $value]) {
            $bodyString .= '--' . $boundary . "\r\n";
            $bodyString .= 'Content-Disposition: form-data; name="' . self::escapeName($name) . "\"\r\n\r\n";
            $bodyString .= $value . "\r\n";
        }
        if ($hasJsonPayload && $jsonPayload !== []) {
            $encoded = Util::jsonEncode($jsonPayload, false);
            $bodyString .= '--' . $boundary . "\r\n";
            $bodyString .= 'Content-Disposition: form-data; name="@jsonPayload"' . "\r\n\r\n";
            $bodyString .= $encoded . "\r\n";
        }
        foreach ($files as $entry) {
            $file = $entry['file'];
            $bodyString .= '--' . $boundary . "\r\n";
            $bodyString .= 'Content-Disposition: form-data; name="' . self::escapeName($entry['field']) . '"; filename="' . self::escapeName($file['filename']) . "\"\r\n";
            $bodyString .= 'Content-Type: ' . $file['contentType'] . "\r\n\r\n";
            $bodyString .= $file['contents'] . "\r\n";
        }
        $bodyString .= '--' . $boundary . "--\r\n";

        return [
            'body' => $bodyString,
            'contentType' => 'multipart/form-data; boundary=' . $boundary,
        ];
    }

    /**
     * @param array<mixed, mixed> $values
     */
    private static function allFiles(array $values): bool
    {
        foreach ($values as $value) {
            if (!self::isFile($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{filename: string, contents: string, contentType: string}
     */
    private static function describeFile(mixed $value): array
    {
        if ($value instanceof FileUpload) {
            return [
                'filename' => $value->filename,
                'contents' => $value->contents,
                'contentType' => $value->contentType,
            ];
        }
        if ($value instanceof CURLFile) {
            $path = $value->getFilename();
            $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
            if ($contents === false) {
                $contents = '';
            }
            $postName = $value->getPostFilename();
            $filename = $postName !== '' ? $postName : basename($path);
            $mime = $value->getMimeType();

            return [
                'filename' => $filename,
                'contents' => $contents,
                'contentType' => $mime !== '' ? $mime : 'application/octet-stream',
            ];
        }
        if (class_exists('CURLStringFile') && $value instanceof CURLStringFile) {
            $filename = $value->postname !== '' ? $value->postname : 'upload';
            $mime = $value->mime !== '' ? $value->mime : 'application/octet-stream';

            return [
                'filename' => $filename,
                'contents' => $value->data,
                'contentType' => $mime,
            ];
        }

        return [
            'filename' => 'upload',
            'contents' => (string) $value,
            'contentType' => 'application/octet-stream',
        ];
    }

    private static function escapeName(string $value): string
    {
        return str_replace(['"', "\r", "\n"], ['_', '', ''], $value);
    }
}
