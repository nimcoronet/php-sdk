<?php

declare(strict_types=1);

namespace App\Support;

use Coronet\ClientResponseError;

final class ClientErrorFormatter
{
    public static function format(ClientResponseError $error): string
    {
        $message = $error->getMessage();
        $fields = $error->data();
        if ($fields === []) {
            return $message;
        }

        $parts = [];
        foreach ($fields as $field => $detail) {
            $text = null;
            if (is_array($detail)) {
                $candidate = $detail['message'] ?? null;
                if (is_string($candidate) && $candidate !== '') {
                    $text = $candidate;
                }
            } elseif (is_string($detail) && $detail !== '') {
                $text = $detail;
            }
            if ($text !== null) {
                $parts[] = $field . ': ' . $text;
            }
        }

        if ($parts === []) {
            return $message;
        }

        return $message . ' (' . implode('; ', $parts) . ')';
    }
}
