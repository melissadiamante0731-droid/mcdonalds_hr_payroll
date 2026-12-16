<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

global $pdo;

date_default_timezone_set('Asia/Manila');

$user = require_login();
$userId = (int)$user['id'];

$errors = [];
$success = '';
$notice = '';

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

if (
    $isPost
    && (
        !mfa_is_verified()
        || (time() - (int)($_SESSION['mfa_verified_at'] ?? 0)) > 300
    )
) {
    $_SESSION['password_change_notice'] =
        'Your security verification expired. Verify your Gmail OTP, then enter your passwords again.';
}

mfa_require_step_up();

if (!empty($_SESSION['password_change_notice'])) {
    $notice = (string)$_SESSION['password_change_notice'];
    unset($_SESSION['password_change_notice']);
}

if ($isPost) {
    if (!valid_csrf()) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');

        if (
            $currentPassword === ''
            || $newPassword === ''
            || $confirmPassword === ''
        ) {
            $errors[] = 'Please complete all password fields.';
        }

        if (!$errors) {
            $stmt = $pdo->prepare("
                SELECT password_hash
                FROM users
                WHERE id = ?
                  AND is_active = 1
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $account = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$account
                || !password_verify(
                    $currentPassword,
                    (string)$account['password_hash']
                )
            ) {
                $errors[] = 'Your current password is incorrect.';
            }
        }

        if (!$errors && strlen($newPassword) < 12) {
            $errors[] = 'New password must contain at least 12 characters.';
        }

        if (!$errors && strlen($newPassword) > 72) {
            $errors[] = 'New password must not exceed 72 characters.';
        }

        if (
            !$errors
            && (
                !preg_match('/[A-Z]/', $newPassword)
                || !preg_match('/[a-z]/', $newPassword)
                || !preg_match('/[0-9]/', $newPassword)
                || !preg_match('/[^A-Za-z0-9]/', $newPassword)
            )
        ) {
            $errors[] = 'Password must include uppercase, lowercase, number, and special character.';
        }

        if (!$errors && $newPassword !== $confirmPassword) {
            $errors[] = 'New password and confirmation do not match.';
        }

        if (
            !$errors
            && password_verify(
                $newPassword,
                (string)$account['password_hash']
            )
        ) {
            $errors[] = 'Your new password must be different from your current password.';
        }

        if (!$errors) {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

            $update = $pdo->prepare("
                UPDATE users
                SET password_hash = ?
                WHERE id = ?
                  AND is_active = 1
            ");
            $update->execute([$newHash, $userId]);

            session_regenerate_id(true);
            $_SESSION['mfa_verified_at'] = time();
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            $success = 'Your password has been changed successfully.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password | McDonald's San Pedro Bayan</title>
    <link rel="stylesheet" href="../css/style.css">
    <style>
        .password-page {
            max-width: 760px;
            margin: 30px auto;
            padding: 25px;
        }

        .password-card {
            background: #fff;
            border: 1px solid #e5e5e5;
            border-radius: 12px;
            padding: 28px;
            box-shadow: 0 4px 18px rgba(0, 0, 0, .06);
        }

        .password-card h2 {
            margin: 0 0 8px;
            color: #252525;
        }

        .password-description {
            color: #666;
            margin-bottom: 24px;
        }

        .password-field {
            margin-bottom: 18px;
        }

        .password-field label {
            display: block;
            margin-bottom: 7px;
            font-weight: 600;
            color: #252525;
        }

        .password-field input {
            width: 100%;
            box-sizing: border-box;
            padding: 12px 14px;
            border: 1px solid #ccc;
            border-radius: 7px;
            font-size: 15px;
        }

        .password-field input:focus {
            outline: none;
            border-color: #DA291C;
            box-shadow: 0 0 0 3px rgba(218, 41, 28, .12);
        }

        .password-requirements {
            background: #fff8e5;
            border-left: 4px solid #FFC72C;
            padding: 13px 16px;
            margin: 20px 0;
            color: #51451f;
            border-radius: 5px;
        }

        .password-requirements ul {
            margin: 8px 0 0;
            padding-left: 20px;
        }

        .password-alert {
            padding: 13px 16px;
            border-radius: 7px;
            margin-bottom: 18px;
        }

        .password-alert.error {
            background: #fdecea;
            color: #9d2118;
            border: 1px solid #f5c2bd;
        }

        .password-alert.success {
            background: #eaf6ed;
            color: #216b35;
            border: 1px solid #b9dfc2;
        }

        .password-alert.notice {
            background: #fff8e5;
            color: #6c5410;
            border: 1px solid #f0d98d;
        }

        .password-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-top: 24px;
        }

        .password-button {
            display: inline-block;
            border: 0;
            border-radius: 7px;
            padding: 12px 20px;
            background: #DA291C;
            color: #fff;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            font-size: 14px;
        }

        .password-button:hover {
            background: #B51F16;
        }

        .password-button.secondary {
            background: #252525;
        }

        .password-button.secondary:hover {
            background: #444;
        }

        @media (max-width: 600px) {
            .password-page {
                margin: 15px auto;
                padding: 12px;
            }

            .password-card {
                padding: 20px;
            }
        }
    </style>
</head>
<body>

<div class="password-page">
    <div class="password-card">
        <h2>Change Password</h2>
        <p class="password-description">
            Update your account password. A fresh Gmail OTP verification is required for security.
        </p>

        <?php if ($notice !== ''): ?>
            <div class="password-alert notice">
                <?= escape($notice) ?>
            </div>
        <?php endif; ?>

        <?php if ($errors): ?>
            <div class="password-alert error">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= escape($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <div class="password-alert success">
                <?= escape($success) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <div class="password-field">
                <label for="current_password">Current Password</label>
                <input
                    type="password"
                    id="current_password"
                    name="current_password"
                    autocomplete="current-password"
                    required
                >
            </div>

            <div class="password-field">
                <label for="new_password">New Password</label>
                <input
                    type="password"
                    id="new_password"
                    name="new_password"
                    autocomplete="new-password"
                    minlength="12"
                    maxlength="72"
                    required
                >
            </div>

            <div class="password-field">
                <label for="confirm_password">Confirm New Password</label>
                <input
                    type="password"
                    id="confirm_password"
                    name="confirm_password"
                    autocomplete="new-password"
                    minlength="12"
                    maxlength="72"
                    required
                >
            </div>

            <div class="password-requirements">
                **Password requirements**
                <ul>
                    <li>At least 12 characters</li>
                    <li>At least one uppercase letter</li>
                    <li>At least one lowercase letter</li>
                    <li>At least one number</li>
                    <li>At least one special character</li>
                </ul>
            </div>

            <div class="password-actions">
                <button type="submit" class="password-button">
                    Change Password
                </button>

                <a
                    href="../dashboard.php"
                    class="password-button secondary"
                >
                    Back to Dashboard
                </a>
            </div>
        </form>
    </div>
</div>

</body>
</html>