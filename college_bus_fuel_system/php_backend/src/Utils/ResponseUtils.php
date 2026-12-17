<?php

declare(strict_types=1);

namespace App\Utils;

final class ResponseUtils
{
    public static function json(mixed $data, int $statusCode = 200): never
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
        exit;
    }

    public static function error(string $message, int $statusCode = 400): never
    {
        self::json(['error' => $message], $statusCode);
    }

    /**
     * Reads and parses JSON body. If $strict is true, responds with 400 on malformed JSON.
     *
     * @return array<string, mixed>
     */
    public static function readJsonBody(bool $strict = false): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            if ($strict) {
                self::error('Malformed JSON body.', 400);
            }
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            if ($strict) {
                self::error('Malformed JSON body.', 400);
            }
            return [];
        }

        return $decoded;
    }
}
