<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Config\Env;
use App\Middleware\AuthMiddleware;
use App\Utils\ResponseUtils;

final class BillRoutes
{
    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'GET' && preg_match('#^/([^/]+)$#', $subPath, $m) === 1) {
            $filename = urldecode($m[1]);
            $cleanName = basename($filename);
            if ($cleanName === '' || str_contains($cleanName, '..') || str_contains($cleanName, '/') || str_contains($cleanName, '\\')) {
                ResponseUtils::error('Invalid file path requested', 400);
            }

            $user = AuthMiddleware::requireRole(['ADMIN', 'DRIVER']);

            if ($user->role === 'DRIVER') {
                $rec = Database::queryOne(
                    'SELECT id FROM fuel_records WHERE bill_image_filename = :fn AND driver_id = :did',
                    ['fn' => $cleanName, 'did' => $user->id]
                );
                if ($rec === null) {
                    ResponseUtils::error('Forbidden: You do not have permission to view this receipt.', 403);
                }
            }

            $targetPath = Env::uploadFolder() . DIRECTORY_SEPARATOR . $cleanName;
            if (!is_file($targetPath)) {
                ResponseUtils::error('Receipt image file not found on server.', 404);
            }

            $ext = strtolower(pathinfo($targetPath, PATHINFO_EXTENSION));
            $mimeType = match ($ext) {
                'png' => 'image/png',
                'webp' => 'image/webp',
                'pdf' => 'application/pdf',
                default => 'image/jpeg',
            };

            http_response_code(200);
            header('Content-Type: ' . $mimeType);
            header('Cache-Control: public, max-age=86400');
            header('Content-Length: ' . filesize($targetPath));
            readfile($targetPath);
            exit;
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
