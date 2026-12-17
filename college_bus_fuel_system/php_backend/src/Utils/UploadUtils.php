<?php

declare(strict_types=1);

namespace App\Utils;

use App\Config\Env;

final class UploadUtils
{
    public static function saveUploadedReceipt(string $fieldName): ?string
    {
        if (!isset($_FILES[$fieldName]) || !is_array($_FILES[$fieldName])) {
            return null;
        }

        $file = $_FILES[$fieldName];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return null;
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath) && !is_file($tmpPath)) {
            return null;
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > Env::maxContentLength()) {
            return null;
        }

        $originalName = (string) ($file['name'] ?? 'receipt.jpg');
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowed = Env::allowedExtensions();
        if ($ext === '' || !in_array($ext, $allowed, true)) {
            $ext = 'jpg';
        }

        $hexCode = bin2hex(random_bytes(6));
        $uniqueName = 'receipt_' . $hexCode . '.' . $ext;
        $destPath = Env::uploadFolder() . DIRECTORY_SEPARATOR . $uniqueName;

        if (is_uploaded_file($tmpPath)) {
            if (!move_uploaded_file($tmpPath, $destPath)) {
                return null;
            }
        } else {
            if (!copy($tmpPath, $destPath)) {
                return null;
            }
        }

        return $uniqueName;
    }
}
