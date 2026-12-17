<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Constants\BusRouteCatalog;
use App\Middleware\AuthMiddleware;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;

final class AuditRoutes
{
    private const AUDIT_BASE_QUERY = '
        SELECT a.*, u.full_name as actor_name
        FROM audit_logs a
        LEFT JOIN users u ON a.actor_id = u.id
    ';

    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'GET' && ($subPath === '' || $subPath === '/')) {
            AuthMiddleware::requireRole(['ADMIN']);

            $where = '1=1';
            $params = [];

            $action = $_GET['action'] ?? null;
            if (is_string($action) && $action !== '') {
                $where .= ' AND a.action = :act';
                $params['act'] = $action;
            }

            $entityType = $_GET['entity_type'] ?? null;
            if (is_string($entityType) && $entityType !== '') {
                $where .= ' AND a.entity_type = :et';
                $params['et'] = strtoupper($entityType);
            }

            $rows = Database::queryRows(
                self::AUDIT_BASE_QUERY . " WHERE {$where} ORDER BY a.created_at DESC, a.id DESC LIMIT 250",
                $params
            );

            $logs = [];
            foreach ($rows as $r) {
                $prev = null;
                if (isset($r['previous_state']) && $r['previous_state'] !== null) {
                    $decodedPrev = json_decode((string) $r['previous_state'], true);
                    $prev = json_last_error() === JSON_ERROR_NONE ? $decodedPrev : $r['previous_state'];
                }
                $next = null;
                if (isset($r['new_state']) && $r['new_state'] !== null) {
                    $decodedNext = json_decode((string) $r['new_state'], true);
                    $next = json_last_error() === JSON_ERROR_NONE ? $decodedNext : $r['new_state'];
                }

                $createdAt = $r['created_at'] ?? null;
                $rawRoute = isset($r['bus_route']) ? (string) $r['bus_route'] : null;
                $routeName = BusRouteCatalog::normalizeRoute($rawRoute)
                    ?? ($rawRoute !== null && trim($rawRoute) !== '' ? trim($rawRoute) : null);

                $logs[] = [
                    'id' => (int) $r['id'],
                    'actor_id' => isset($r['actor_id']) ? (int) $r['actor_id'] : null,
                    'actor_name' => (string) ($r['actor_name'] ?? 'System/Initial Setup'),
                    'actor_role' => (string) ($r['actor_role'] ?? 'SYSTEM'),
                    'action' => (string) ($r['action'] ?? ''),
                    'entity_type' => (string) ($r['entity_type'] ?? ''),
                    'entity_id' => (int) ($r['entity_id'] ?? 0),
                    'module_name' => (string) ($r['module_name'] ?? 'System'),
                    'bus_route' => $routeName,
                    'bus_route_stops' => BusRouteCatalog::stopsFor($routeName),
                    'previous_state' => $prev,
                    'new_state' => $next,
                    'details' => (string) ($r['details'] ?? ''),
                    'created_at' => DateUtils::formatIsoUtc($createdAt),
                    'created_at_ist' => DateUtils::formatIstDateTime($createdAt),
                    'formatted_date' => DateUtils::formatIstDate($createdAt),
                    'formatted_time' => DateUtils::formatIstTime($createdAt),
                    'formatted_datetime' => DateUtils::formatIstDateTime($createdAt),
                ];
            }

            ResponseUtils::json(['audit_logs' => $logs]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
