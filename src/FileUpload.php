<?php

declare(strict_types=1);

namespace Coronet;

use InvalidArgumentException;

class FileUpload
{
    public string $filename;

    public string $contents;

    public string $contentType;

    /**
     * Creates a file upload from either a file path or raw contents.
     *
     * Examples:
     *   new FileUpload('/path/to/file.txt')
     *   new FileUpload('/path/to/file.txt', contentType: 'text/plain')
     *   new FileUpload('/path/to/file.txt', 'renamed.txt', 'text/plain')
     *   new FileUpload(contents: $bytes, filename: 'file.txt', contentType: 'text/plain')
     */
    public function __construct(
        ?string $path = null,
        ?string $filename = null,
        ?string $contentType = null,
        ?string $contents = null,
    ) {
        if ($path !== null && $contents !== null) {
            throw new InvalidArgumentException('Provide either a file path or contents, not both.');
        }
        if ($path === null && $contents === null) {
            throw new InvalidArgumentException('A file path or contents must be provided.');
        }

        if ($path !== null) {
            if (!is_file($path) || !is_readable($path)) {
                throw new InvalidArgumentException('File is not readable: ' . $path);
            }
            $read = file_get_contents($path);
            if ($read === false) {
                throw new InvalidArgumentException('Failed to read file: ' . $path);
            }
            $this->contents = $read;
            $this->filename = $filename ?? basename($path);
        } else {
            $this->contents = $contents ?? '';
            $this->filename = $filename ?? 'upload';
        }

        $this->contentType = $contentType ?? 'application/octet-stream';
    }
}
