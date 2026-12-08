<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

final class AuthenticationService
{
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function randomToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function createToken(PDO $pdo, string $userId, string $purpose, int $lifetimeSeconds): string
    {
        $validPurposes = ['verification', 'reset', 'remember'];
        if (!in_array($purpose, $validPurposes, true)) {
            throw new InvalidArgumentException('Invalid authentication token purpose.');
        }

        $token = self::randomToken();
        $hash = self::hashToken($token);
        $expiresAt = (new DateTimeImmutable())
            ->modify(($lifetimeSeconds >= 0 ? '+' : '') . $lifetimeSeconds . ' seconds')
            ->format('Y-m-d H:i:s');

        $invalidate = $pdo->prepare(
            'UPDATE authentication_tokens
             SET used_at = COALESCE(used_at, NOW())
             WHERE user_id = ? AND purpose = ? AND used_at IS NULL'
        );
        $invalidate->execute([$userId, $purpose]);

        $insert = $pdo->prepare(
            'INSERT INTO authentication_tokens (user_id, purpose, token_hash, expires_at)
             VALUES (?, ?, ?, ?)'
        );
        $insert->execute([$userId, $purpose, $hash, $expiresAt]);

        return $token;
    }

    public static function consumeToken(PDO $pdo, string $token, string $purpose): ?array
    {
        $hash = self::hashToken($token);
        $select = $pdo->prepare(
            'SELECT t.id, t.user_id, t.expires_at, t.used_at, u.role, u.status, u.email_verified_at
             FROM authentication_tokens AS t
             INNER JOIN users AS u ON u.id = t.user_id
             WHERE t.purpose = ? AND t.token_hash = ?
             LIMIT 1
             FOR UPDATE'
        );
        $select->execute([$purpose, $hash]);
        $tokenRow = $select->fetch();

        if ($tokenRow === false) {
            return null;
        }
        if ($tokenRow['used_at'] !== null || strtotime((string) $tokenRow['expires_at']) <= time()) {
            return null;
        }
        if ($tokenRow['status'] !== 'Active') {
            return null;
        }

        $markUsed = $pdo->prepare(
            'UPDATE authentication_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL'
        );
        $markUsed->execute([(string) $tokenRow['id']]);
        if ($markUsed->rowCount() !== 1) {
            return null;
        }

        return $tokenRow;
    }

    public static function canResend(PDO $pdo, string $userId, string $purpose, int $windowSeconds, int $maximum): bool
    {
        $query = $pdo->prepare(
            'SELECT COUNT(*)
             FROM authentication_tokens
             WHERE user_id = ? AND purpose = ? AND created_at >= FROM_UNIXTIME(?)'
        );
        $query->execute([$userId, $purpose, time() - $windowSeconds]);
        return ((int) $query->fetchColumn()) < $maximum;
    }

    public static function identifierHash(string $identifier): string
    {
        return hash('sha256', strtolower(trim($identifier)));
    }

    public static function ipHash(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        return hash('sha256', (string) $ip);
    }

    public static function isLoginLimited(PDO $pdo, string $identifier): bool
    {
        $identifierHash = self::identifierHash($identifier);
        $ipHash = self::ipHash();
        $query = $pdo->prepare(
            'SELECT COUNT(*)
             FROM login_attempts
             WHERE attempted_at >= (NOW() - INTERVAL 15 MINUTE)
               AND (identifier_hash = ? OR ip_hash = ?)'
        );
        $query->execute([$identifierHash, $ipHash]);
        return ((int) $query->fetchColumn()) >= 5;
    }

    public static function recordLoginAttempt(PDO $pdo, string $identifier): void
    {
        $query = $pdo->prepare(
            'INSERT INTO login_attempts (identifier_hash, ip_hash) VALUES (?, ?)'
        );
        $query->execute([self::identifierHash($identifier), self::ipHash()]);
        $cleanup = $pdo->prepare(
            'DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)'
        );
        $cleanup->execute();
    }

    public static function clearLoginAttempts(PDO $pdo, string $identifier): void
    {
        $query = $pdo->prepare(
            'DELETE FROM login_attempts
             WHERE identifier_hash = ? OR ip_hash = ?'
        );
        $query->execute([self::identifierHash($identifier), self::ipHash()]);
    }

    public static function invalidateUserSessions(PDO $pdo, string $userId): void
    {
        $query = $pdo->prepare(
            'UPDATE authentication_tokens
             SET used_at = COALESCE(used_at, NOW())
             WHERE user_id = ? AND purpose = ? AND used_at IS NULL'
        );
        $query->execute([$userId, 'remember']);
    }

    public static function verifyPasswordRequirements(string $password): ?string
    {
        if (mb_strlen($password, 'UTF-8') < 12) {
            return 'Password must be at least 12 characters.';
        }
        if (strlen($password) > 72) {
            return 'Password must be no more than 72 bytes.';
        }
        return null;
    }
}
