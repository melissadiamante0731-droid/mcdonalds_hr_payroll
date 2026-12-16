<?php
declare(strict_types=1);

/**
 * McDonald's San Pedro Bayan
 * Shared Notification Helpers
 *
 * Requires an existing PDO connection.
 * Every notification read and update is scoped to the logged-in user's ID.
 */

if (!function_exists('notification_unread_count')) {
    function notification_unread_count(PDO $pdo, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM notifications
             WHERE user_id = :user_id
               AND is_read = 0'
        );

        $stmt->execute(['user_id' => $userId]);

        return (int) $stmt->fetchColumn();
    }
}

if (!function_exists('notification_recent')) {
    function notification_recent(PDO $pdo, int $userId, int $limit = 8): array
    {
        if ($userId <= 0) {
            return [];
        }

        $limit = max(1, min($limit, 30));

        $stmt = $pdo->prepare(
            "SELECT
                id,
                title,
                message,
                type,
                related_type,
                related_id,
                link,
                is_read,
                created_at,
                read_at
             FROM notifications
             WHERE user_id = :user_id
             ORDER BY created_at DESC, id DESC
             LIMIT {$limit}"
        );

        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('notification_mark_read')) {
    function notification_mark_read(PDO $pdo, int $notificationId, int $userId): bool
    {
        if ($notificationId <= 0 || $userId <= 0) {
            return false;
        }

        $stmt = $pdo->prepare(
            'UPDATE notifications
             SET is_read = 1,
                 read_at = COALESCE(read_at, NOW())
             WHERE id = :id
               AND user_id = :user_id'
        );

        $stmt->execute([
            'id' => $notificationId,
            'user_id' => $userId
        ]);

        return $stmt->rowCount() > 0;
    }
}

if (!function_exists('notification_mark_all_read')) {
    function notification_mark_all_read(PDO $pdo, int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        $stmt = $pdo->prepare(
            'UPDATE notifications
             SET is_read = 1,
                 read_at = NOW()
             WHERE user_id = :user_id
               AND is_read = 0'
        );

        $stmt->execute(['user_id' => $userId]);

        return $stmt->rowCount();
    }
}

if (!function_exists('notification_create')) {
    function notification_create(
        PDO $pdo,
        int $userId,
        string $title,
        string $message,
        string $type = 'general',
        ?string $link = null,
        ?string $relatedType = null,
        ?int $relatedId = null
    ): int {
        $title = trim($title);
        $message = trim($message);
        $type = trim($type);

        if ($userId <= 0 || $title === '' || $message === '') {
            return 0;
        }

        if ($relatedType !== null) {
            $relatedType = trim($relatedType);

            if ($relatedType === '') {
                $relatedType = null;
                $relatedId = null;
            }
        }

        if ($relatedId !== null && $relatedId <= 0) {
            $relatedId = null;
        }

        if ($relatedType === null) {
            $relatedId = null;
        }

        // New hire notifications are display-only.
        // They must not redirect to an employee page.
        if (in_array($type, ['new_hire', 'new-hire'], true)) {
            $link = null;
        }

        if ($link !== null) {
            $link = trim($link);
            $parts = parse_url($link);

            $validLink = (
                $link !== ''
                && $parts !== false
                && !str_starts_with($link, '//')
                && !preg_match('/[\r\n]/', $link)
                && !isset($parts['scheme'])
                && !isset($parts['host'])
                && !isset($parts['user'])
                && !isset($parts['pass'])
                && isset($parts['path'])
                && str_starts_with(
                    (string) $parts['path'],
                    '/mcdonalds_hr_payroll/'
                )
            );

            if (!$validLink) {
                $link = null;
            }
        }

        $stmt = $pdo->prepare(
            'INSERT INTO notifications
                (
                    user_id,
                    title,
                    message,
                    type,
                    related_type,
                    related_id,
                    link
                )
             VALUES
                (
                    :user_id,
                    :title,
                    :message,
                    :type,
                    :related_type,
                    :related_id,
                    :link
                )'
        );

        $stmt->execute([
            'user_id' => $userId,
            'title' => mb_substr($title, 0, 150),
            'message' => mb_substr($message, 0, 500),
            'type' => mb_substr($type !== '' ? $type : 'general', 0, 50),
            'related_type' => $relatedType,
            'related_id' => $relatedId,
            'link' => $link
        ]);

        return (int) $pdo->lastInsertId();
    }
}

if (!function_exists('notification_delete_related')) {
    function notification_delete_related(PDO $pdo, string $relatedType, int $relatedId): int
    {
        $relatedType = trim($relatedType);

        if ($relatedType === '' || $relatedId <= 0) {
            return 0;
        }

        $stmt = $pdo->prepare(
            'DELETE FROM notifications
             WHERE related_type = :related_type
               AND related_id = :related_id'
        );

        $stmt->execute([
            'related_type' => $relatedType,
            'related_id' => $relatedId
        ]);

        return $stmt->rowCount();
    }
}
