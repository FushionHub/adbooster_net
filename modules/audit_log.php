<?php
declare(strict_types=1);

/**
 * Unified audit writer (master prompt §6: `audit_logs`, append-only).
 *
 * One row per security-relevant action with an explicit actor model
 * (user / admin / ai_autopilot / system). The historical team_audit_log
 * and admin_audit_log tables keep their own writers; this helper is the
 * single path for NEW audit writers (step-up, impersonation, autopilot).
 *
 * Never throws and never blocks the caller's flow: if the audit_logs
 * table does not exist yet (deployments one migration behind — the
 * SchemaGuard creates it on boot) the write is skipped silently.
 */
if (!function_exists('audit_write')) {
    function audit_write(
        string $actorType,
        ?int $actorId,
        ?int $userId,
        string $action,
        ?string $entityType = null,
        mixed $entityId = null,
        array $diff = []
    ): void {
        static $tableKnown = null;
        try {
            if ($tableKnown === null) {
                $tableKnown = (bool)db()->fetchOne(
                    "SELECT TABLE_NAME FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs'"
                );
            }
            if (!$tableKnown) {
                return;
            }
            db()->insert('audit_logs', [
                'actor_type'  => in_array($actorType, ['user', 'admin', 'ai_autopilot', 'system'], true) ? $actorType : 'system',
                'actor_id'    => $actorId,
                'user_id'     => $userId,
                'action'      => $action,
                'entity_type' => $entityType,
                'entity_id'   => $entityId === null ? null : (string)$entityId,
                'ip_address'  => $_SERVER['REMOTE_ADDR'] ?? null,
                'user_agent'  => isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
                'diff_json'   => $diff !== [] ? json_encode($diff) : null,
            ]);
        } catch (\Throwable $e) {
            error_log('[audit] write failed action=' . $action . ': ' . $e->getMessage());
        }
    }
}
