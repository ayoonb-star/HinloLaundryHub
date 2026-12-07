<?php

declare(strict_types=1);

final class AdminAuditLog
{
    public static function record(
        PDO $pdo,
        string $administratorId,
        string $action,
        string $entityType,
        ?string $entityId,
        string $details
    ): void {
        $query = $pdo->prepare(
            'INSERT INTO activity_logs
                (user_id, action, entity_type, entity_id, details)
             VALUES (?, ?, ?, ?, ?)'
        );
        $query->execute([
            $administratorId,
            $action,
            $entityType,
            $entityId,
            $details,
        ]);
    }
}
