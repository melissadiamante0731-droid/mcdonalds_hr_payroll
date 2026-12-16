<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

date_default_timezone_set('Asia/Manila');

const MFA_SENDER_EMAIL = 'ysahbase@gmail.com';
const MFA_SENDER_NAME = "McDonald's San Pedro Bayan";
const MFA_SMTP_HOST = 'smtp.gmail.com';
const MFA_SMTP_PORT = 587;
const MFA_RESEND_COOLDOWN = 30;

require_once __DIR__ . '/config/mail.php';

if (!defined('MFA_SMTP_PASSWORD') || MFA_SMTP_PASSWORD === '') {
    http_response_code(500);
    exit('Gmail SMTP is not configured. Please configure config/mail.php.');
}

function mfa_send_otp_email(string $recipient, string $name, string $otp): bool
{
    $password = str_replace(' ', '', (string) MFA_SMTP_PASSWORD);

    $socket = @stream_socket_client(
        'tcp://' . MFA_SMTP_HOST . ':' . MFA_SMTP_PORT,
        $errno,
        $errstr,
        20
    );

    if (!$socket) {
        error_log("MFA SMTP connection failed: {$errstr} ({$errno})");
        return false;
    }

    stream_set_timeout($socket, 20);

    $read = static function () use ($socket): string {
        $response = '';

        while (($line = fgets($socket, 515)) !== false) {
            $response .= $line;

            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }

        return $response;
    };

    $send = static function (string $command) use ($socket, $read): string {
        fwrite($socket, $command . "\r\n");
        return $read();
    };

    try {
        if (substr($read(), 0, 3) !== '220') {
            throw new RuntimeException('SMTP server greeting failed.');
        }

        if (substr($send('EHLO localhost'), 0, 3) !== '250') {
            throw new RuntimeException('SMTP EHLO failed.');
        }

        if (substr($send('STARTTLS'), 0, 3) !== '220') {
            throw new RuntimeException('SMTP STARTTLS failed.');
        }

        if (!stream_socket_enable_crypto(
            $socket,
            true,
            STREAM_CRYPTO_METHOD_TLS_CLIENT
        )) {
            throw new RuntimeException('SMTP TLS encryption failed.');
        }

        if (substr($send('EHLO localhost'), 0, 3) !== '250') {
            throw new RuntimeException('SMTP secure EHLO failed.');
        }

        if (substr($send('AUTH LOGIN'), 0, 3) !== '334') {
            throw new RuntimeException('SMTP authentication initialization failed.');
        }

        if (substr($send(base64_encode(MFA_SENDER_EMAIL)), 0, 3) !== '334') {
            throw new RuntimeException('SMTP email authentication failed.');
        }

        if (substr($send(base64_encode($password)), 0, 3) !== '235') {
            throw new RuntimeException('Gmail authentication failed. Check your App Password.');
        }

        if (substr($send('MAIL FROM:<' . MFA_SENDER_EMAIL . '>'), 0, 3) !== '250') {
            throw new RuntimeException('SMTP sender rejected.');
        }

        if (substr($send('RCPT TO:<' . $recipient . '>'), 0, 3) !== '250') {
            throw new RuntimeException('SMTP recipient rejected.');
        }

        if (substr($send('DATA'), 0, 3) !== '354') {
            throw new RuntimeException('SMTP DATA command failed.');
        }

        $subject = 'Your McDonald\'s HR & Payroll Verification Code';

        $body = "Hello " . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ",\r\n\r\n"
            . "Your verification code is:\r\n\r\n"
            . $otp . "\r\n\r\n"
            . "This code expires in 5 minutes.\r\n\r\n"
            . "If you did not attempt to log in, please ignore this email.\r\n\r\n"
            . "McDonald's San Pedro Bayan\r\n"
            . "HR & Payroll Management System";

        $message =
            "From: " . MFA_SENDER_NAME . " <" . MFA_SENDER_EMAIL . ">\r\n"
            . "To: <{$recipient}>\r\n"
            . "Subject: {$subject}\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $body . "\r\n.";

        fwrite($socket, $message . "\r\n");

        if (substr($read(), 0, 3) !== '250') {
            throw new RuntimeException('SMTP failed to send the verification email.');
        }

        $send('QUIT');
        fclose($socket);

        return true;

    } catch (Throwable $e) {
        error_log('MFA Gmail OTP Error: ' . $e->getMessage());

        if (is_resource($socket)) {
            fclose($socket);
        }

        return false;
    }
}

function mfa_ensure_otp_columns(PDO $pdo): void
{
    $columns = [
        'otp_hash' => 'VARCHAR(255) NULL',
        'otp_expires_at' => 'DATETIME NULL',
        'otp_sent_at' => 'DATETIME NULL',
        'otp_failed_attempts' => 'INT NOT NULL DEFAULT 0',
        'otp_locked_until' => 'DATETIME NULL'
    ];

    $stmt = $pdo->query('SHOW COLUMNS FROM user_mfa');
    $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($columns as $column => $definition) {
        if (!in_array($column, $existing, true)) {
            $pdo->exec(
                "ALTER TABLE user_mfa ADD COLUMN `{$column}` {$definition}"
            );
        }
    }
}

function mfa_ensure_user_record(PDO $pdo, int $userId): void
{
    $stmt = $pdo->prepare("
        INSERT INTO user_mfa (
            user_id,
            secret,
            is_enabled
        )
        VALUES (?, '', 0)
        ON DUPLICATE KEY UPDATE
            user_id = VALUES(user_id)
    ");

    $stmt->execute([$userId]);
}

function mfa_send_new_code(
    PDO $pdo,
    int $userId,
    string $email,
    string $name
): bool {
    $otp = (string) random_int(100000, 999999);
    $hash = password_hash($otp, PASSWORD_DEFAULT);
    $expiresAt = date('Y-m-d H:i:s', time() + 300);
    $sentAt = date('Y-m-d H:i:s');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        error_log('MFA OTP not sent: invalid registered email for user ID ' . $userId);
        return false;
    }

    if (!mfa_send_otp_email($email, $name, $otp)) {
        return false;
    }

    $stmt = $pdo->prepare("
        UPDATE user_mfa
        SET otp_hash = ?,
            otp_expires_at = ?,
            otp_sent_at = ?,
            otp_failed_attempts = 0,
            otp_locked_until = NULL
        WHERE user_id = ?
    ");

    $stmt->execute([$hash, $expiresAt, $sentAt, $userId]);

    return true;
}

function mfa_valid_return_url(string $url): bool
{
    return $url !== ''
        && str_starts_with($url, '/mcdonalds_hr_payroll/')
        && !str_contains($url, "\r")
        && !str_contains($url, "\n")
        && !str_contains($url, '://');
}

function mfa_get_resend_cooldown(?array $record): int
{
    if (!$record) {
        return 0;
    }

    $now = time();
    $remaining = 0;

    if (!empty($record['otp_sent_at'])) {
        $lastSent = strtotime((string) $record['otp_sent_at']);

        if ($lastSent !== false) {
            $remaining = max(
                $remaining,
                ($lastSent + MFA_RESEND_COOLDOWN) - $now
            );
        }
    }

    if (!empty($record['otp_locked_until'])) {
        $lockedUntil = strtotime((string) $record['otp_locked_until']);

        if ($lockedUntil !== false) {
            $remaining = max(
                $remaining,
                $lockedUntil - $now
            );
        }
    }

    return max(0, (int) $remaining);
}

function mfa_get_verification_lock(?array $record): int
{
    if (!$record || empty($record['otp_locked_until'])) {
        return 0;
    }

    $lockedUntil = strtotime((string) $record['otp_locked_until']);

    if ($lockedUntil === false) {
        return 0;
    }

    return max(0, $lockedUntil - time());
}

mfa_ensure_table();
mfa_ensure_otp_columns($pdo);

/*
|--------------------------------------------------------------------------
| DETERMINE MFA MODE
|--------------------------------------------------------------------------
*/

if (
    empty($_SESSION['mfa_pending_user_id'])
    && !empty($_SESSION['user_id'])
    && empty($_SESSION['mfa_verified'])
) {
    $_SESSION['mfa_pending_user_id'] = (int) $_SESSION['user_id'];
    unset($_SESSION['user_id']);
}

$userId = (int) ($_SESSION['mfa_pending_user_id'] ?? 0);

if ($userId <= 0) {
    header('Location: index.php');
    exit;
}

$isStepUp = !empty($_SESSION['mfa_step_up_required'])
    && !empty($_SESSION['user_id'])
    && (int) $_SESSION['user_id'] === $userId;

/*
|--------------------------------------------------------------------------
| LOAD ACCOUNT AND ROLE
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        u.id,
        u.full_name,
        u.email,
        r.role_name
    FROM users u
    INNER JOIN roles r
        ON r.id = u.role_id
    WHERE u.id = ?
      AND u.is_active = 1
    LIMIT 1
");

$stmt->execute([$userId]);
$pendingUser = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$pendingUser) {
    unset(
        $_SESSION['mfa_pending_user_id'],
        $_SESSION['mfa_step_up_required'],
        $_SESSION['mfa_step_up_return']
    );

    header('Location: index.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| MFA ELIGIBLE ROLES
|--------------------------------------------------------------------------
| All active roles require MFA except applicants.
|--------------------------------------------------------------------------
*/

$role = (string) ($pendingUser['role_name'] ?? '');

if ($role === 'applicant') {
    unset(
        $_SESSION['mfa_pending_user_id'],
        $_SESSION['mfa_step_up_required'],
        $_SESSION['mfa_step_up_return']
    );

    if (!empty($_SESSION['user_id'])) {
        unset(
            $_SESSION['user_id'],
            $_SESSION['mfa_verified'],
            $_SESSION['mfa_verified_at']
        );
    }

    header('Location: index.php');
    exit;
}

if (!filter_var((string) $pendingUser['email'], FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    exit('A valid registered email address is required for MFA.');
}

/*
|--------------------------------------------------------------------------
| ENSURE USER MFA RECORD EXISTS
|--------------------------------------------------------------------------
*/

mfa_ensure_user_record($pdo, $userId);

$record = mfa_get_record($userId);

if (!$record) {
    http_response_code(500);
    exit('Unable to create MFA account record. Please check the database.');
}

$error = '';
$success = '';

$remainingCooldown = mfa_get_resend_cooldown($record);
$remainingLock = mfa_get_verification_lock($record);

/*
|--------------------------------------------------------------------------
| FORM ACTIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf()) {
        http_response_code(419);
        exit('Invalid security token. Refresh the page and try again.');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'cancel') {
        if ($isStepUp) {
            $returnTo = (string) ($_SESSION['mfa_step_up_return'] ?? '');

            unset(
                $_SESSION['mfa_pending_user_id'],
                $_SESSION['mfa_step_up_required'],
                $_SESSION['mfa_step_up_return']
            );

            if (mfa_valid_return_url($returnTo)) {
                header('Location: ' . $returnTo);
            } else {
                header('Location: dashboard.php');
            }

            exit;
        }

        unset(
            $_SESSION['mfa_pending_user_id'],
            $_SESSION['mfa_setup_secret'],
            $_SESSION['user_id'],
            $_SESSION['mfa_verified'],
            $_SESSION['mfa_verified_at'],
            $_SESSION['mfa_step_up_required'],
            $_SESSION['mfa_step_up_return']
        );

        header('Location: index.php');
        exit;
    }

    if ($action === 'resend') {
        $record = mfa_get_record($userId);

        $remainingCooldown = mfa_get_resend_cooldown($record);
        $remainingLock = mfa_get_verification_lock($record);

        if ($remainingCooldown > 0) {
            $error = 'Please wait before requesting another code.';
        } elseif (mfa_send_new_code(
            $pdo,
            $userId,
            (string) $pendingUser['email'],
            (string) $pendingUser['full_name']
        )) {
            $success = 'A new verification code has been sent to your email.';

            $record = mfa_get_record($userId);
            $remainingCooldown = mfa_get_resend_cooldown($record);
            $remainingLock = mfa_get_verification_lock($record);
        } else {
            $error = 'Unable to send the verification email. Check your Gmail SMTP configuration.';
        }
    }

    if ($action === 'verify') {
        $record = mfa_get_record($userId);

        $remainingLock = mfa_get_verification_lock($record);
        $remainingCooldown = mfa_get_resend_cooldown($record);

        if ($remainingLock > 0) {
            $error = 'Too many failed attempts. Please wait before trying again.';
        } else {
            $otp = trim((string) ($_POST['otp'] ?? ''));

            if (!preg_match('/^[0-9]{6}$/', $otp)) {
                $error = 'Enter a valid 6-digit verification code.';
            } elseif (
                empty($record['otp_hash'])
                || empty($record['otp_expires_at'])
                || strtotime((string) $record['otp_expires_at']) < time()
            ) {
                $error = 'Your verification code has expired. Request a new code.';
            } elseif (!password_verify($otp, (string) $record['otp_hash'])) {
                $attempts = (int) $record['otp_failed_attempts'] + 1;
                $lockedUntil = date('Y-m-d H:i:s', time() + 30);

                $stmt = $pdo->prepare("
                    UPDATE user_mfa
                    SET otp_failed_attempts = ?,
                        otp_locked_until = ?
                    WHERE user_id = ?
                ");

                $stmt->execute([$attempts, $lockedUntil, $userId]);

                $record = mfa_get_record($userId);
                $remainingLock = mfa_get_verification_lock($record);
                $remainingCooldown = mfa_get_resend_cooldown($record);

                $error = 'Incorrect verification code. Please wait before trying again.';
            } else {
                $returnTo = $isStepUp
                    ? (string) ($_SESSION['mfa_step_up_return'] ?? '')
                    : '';

                $stmt = $pdo->prepare("
                    UPDATE user_mfa
                    SET otp_hash = NULL,
                        otp_expires_at = NULL,
                        otp_failed_attempts = 0,
                        otp_locked_until = NULL,
                        is_enabled = 1
                    WHERE user_id = ?
                ");

                $stmt->execute([$userId]);

                mfa_complete_login($userId);

                if ($isStepUp && mfa_valid_return_url($returnTo)) {
                    unset($_SESSION['mfa_step_up_return']);

                    header('Location: ' . $returnTo);
                    exit;
                }

                unset($_SESSION['mfa_step_up_return']);

                header('Location: dashboard.php');
                exit;
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| REFRESH OTP RECORD
|--------------------------------------------------------------------------
*/

$record = mfa_get_record($userId);

if (!$record) {
    http_response_code(500);
    exit('MFA account record is unavailable.');
}

$remainingCooldown = mfa_get_resend_cooldown($record);
$remainingLock = mfa_get_verification_lock($record);

/*
|--------------------------------------------------------------------------
| AUTOMATIC FIRST OTP
|--------------------------------------------------------------------------
*/

if (
    empty($record['otp_hash'])
    && $remainingCooldown <= 0
    && $_SERVER['REQUEST_METHOD'] !== 'POST'
) {
    if (mfa_send_new_code(
        $pdo,
        $userId,
        (string) $pendingUser['email'],
        (string) $pendingUser['full_name']
    )) {
        $success = 'A verification code has been sent to your registered email.';

        $record = mfa_get_record($userId);
        $remainingCooldown = mfa_get_resend_cooldown($record);
        $remainingLock = mfa_get_verification_lock($record);
    } else {
        $error = 'Unable to send OTP. Please check the Gmail SMTP configuration.';
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Email Verification | McDonald's San Pedro Bayan</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background: #F5F5F5;
            color: #252525;
            font-family: Arial, Helvetica, sans-serif;
        }

        .mfa-card {
            width: 100%;
            max-width: 460px;
            padding: 34px;
            background: #FFFFFF;
            border: 1px solid #E5E5E5;
            border-radius: 16px;
            box-shadow: 0 12px 35px rgba(0, 0, 0, .08);
        }

        .brand {
            text-align: center;
            margin-bottom: 26px;
        }

        .brand-mark {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 58px;
            height: 58px;
            border-radius: 15px;
            background: #DA291C;
            color: #FFC72C;
            font-size: 28px;
            font-weight: 900;
        }

        .brand h1 {
            margin: 14px 0 5px;
            font-size: 20px;
            font-weight: 800;
        }

        .brand p {
            margin: 0;
            color: #777777;
            font-size: 13px;
        }

        h2 {
            margin: 0 0 10px;
            font-size: 21px;
        }

        .description {
            margin: 0 0 22px;
            color: #666666;
            font-size: 14px;
            line-height: 1.6;
        }

        .account {
            padding: 12px 14px;
            margin-bottom: 20px;
            background: #FFF8E5;
            border: 1px solid #FFE3A0;
            border-radius: 9px;
            font-size: 13px;
            overflow-wrap: anywhere;
        }

        .account strong {
            display: block;
            margin-bottom: 4px;
        }

        .message {
            padding: 12px 14px;
            margin-bottom: 18px;
            border-radius: 8px;
            font-size: 13px;
            line-height: 1.5;
        }

        .error {
            color: #8A1710;
            background: #FDECEA;
            border: 1px solid #F5C2BE;
        }

        .success {
            color: #176B37;
            background: #EAF7EE;
            border: 1px solid #B9E3C5;
        }

        label {
            display: block;
            margin-bottom: 8px;
            font-size: 13px;
            font-weight: 700;
        }

        input[type="text"] {
            width: 100%;
            height: 54px;
            padding: 10px 14px;
            border: 1px solid #CCCCCC;
            border-radius: 9px;
            outline: none;
            font-size: 23px;
            font-weight: 800;
            letter-spacing: 9px;
            text-align: center;
        }

        input:focus {
            border-color: #DA291C;
            box-shadow: 0 0 0 3px rgba(218, 41, 28, .12);
        }

        button {
            width: 100%;
            min-height: 48px;
            margin-top: 16px;
            border: 0;
            border-radius: 9px;
            background: #DA291C;
            color: #FFFFFF;
            font-size: 14px;
            font-weight: 800;
            cursor: pointer;
        }

        button:hover:not(:disabled) {
            background: #B51F16;
        }

        button:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .secondary {
            background: #252525;
        }

        .secondary:hover:not(:disabled) {
            background: #444444;
        }

        .cooldown {
            margin-top: 12px;
            color: #B51F16;
            font-size: 13px;
            font-weight: 700;
            text-align: center;
            min-height: 18px;
        }

        .cooldown.finished {
            color: #176B37;
        }

        .security-note {
            margin-top: 20px;
            color: #888888;
            font-size: 11px;
            line-height: 1.5;
            text-align: center;
        }

        @media (max-width: 480px) {
            .mfa-card {
                padding: 25px 20px;
            }
        }
    </style>
</head>

<body>

<div
    class="mfa-card"
    id="mfaCard"
    data-resend-cooldown="<?= (int) $remainingCooldown ?>"
    data-verification-lock="<?= (int) $remainingLock ?>"
>

    <div class="brand">
        <div class="brand-mark">M</div>
        <h1>McDonald's San Pedro Bayan</h1>
        <p>HR &amp; Payroll Management System</p>
    </div>

    <h2>
        <?= $isStepUp ? 'Additional Security Verification' : 'Email Verification' ?>
    </h2>

    <p class="description">
        <?php if ($isStepUp): ?>
            For your account security, verify your identity using the 6-digit code sent to your registered email before continuing.
        <?php else: ?>
            A 6-digit verification code has been sent to your registered email address. Enter the code below to continue to your dashboard.
        <?php endif; ?>
    </p>

    <div class="account">
        <strong>Registered account</strong>
        <?= escape($pendingUser['full_name']) ?><br>
        <?= escape($pendingUser['email']) ?>
    </div>

    <?php if ($error !== ''): ?>
        <div class="message error"><?= escape($error) ?></div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="message success"><?= escape($success) ?></div>
    <?php endif; ?>

    <form method="POST" action="mfa.php" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
        <input type="hidden" name="action" value="verify">

        <label for="otp">6-Digit Email Verification Code</label>

        <input
            type="text"
            id="otp"
            name="otp"
            inputmode="numeric"
            autocomplete="one-time-code"
            pattern="[0-9]{6}"
            maxlength="6"
            minlength="6"
            placeholder="000000"
            required
            autofocus
            <?= $remainingLock > 0 ? 'disabled' : '' ?>
        >

        <button
            type="submit"
            id="verifyButton"
            <?= $remainingLock > 0 ? 'disabled' : '' ?>
        >
            Verify &amp; Continue
        </button>
    </form>

    <form method="POST" action="mfa.php" id="resendForm">
        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
        <input type="hidden" name="action" value="resend">

        <button
            type="submit"
            class="secondary"
            id="resendButton"
            <?= $remainingCooldown > 0 ? 'disabled' : '' ?>
        >
            Resend Verification Code
        </button>
    </form>

    <div
        class="cooldown"
        id="cooldownMessage"
        aria-live="polite"
        <?= $remainingCooldown <= 0 ? 'hidden' : '' ?>
    >
        Try again in <span id="countdownSeconds"><?= (int) $remainingCooldown ?></span> seconds.
    </div>

    <form method="POST" action="mfa.php">
        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
        <input type="hidden" name="action" value="cancel">

        <button type="submit" class="secondary">
            <?= $isStepUp ? 'Cancel Verification' : 'Cancel and Return to Login' ?>
        </button>
    </form>

    <div class="security-note">
        Your verification code expires after 5 minutes.
        Never share your verification code with anyone.
    </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const card = document.getElementById('mfaCard');

    if (!card) {
        return;
    }

    const resendButton = document.getElementById('resendButton');
    const verifyButton = document.getElementById('verifyButton');
    const otpInput = document.getElementById('otp');
    const countdownMessage = document.getElementById('cooldownMessage');
    const countdownSeconds = document.getElementById('countdownSeconds');

    let resendRemaining = Math.max(
        0,
        parseInt(card.dataset.resendCooldown || '0', 10)
    );

    let lockRemaining = Math.max(
        0,
        parseInt(card.dataset.verificationLock || '0', 10)
    );

    function updateCountdown() {
        if (resendButton) {
            resendButton.disabled = resendRemaining > 0;
        }

        if (verifyButton) {
            verifyButton.disabled = lockRemaining > 0;
        }

        if (otpInput) {
            otpInput.disabled = lockRemaining > 0;
        }

        if (resendRemaining > 0) {
            countdownMessage.hidden = false;
            countdownMessage.classList.remove('finished');
            countdownSeconds.textContent = resendRemaining;
        } else {
            countdownMessage.hidden = true;
        }
    }

    updateCountdown();

    if (resendRemaining <= 0 && lockRemaining <= 0) {
        return;
    }

    const countdownTimer = window.setInterval(function () {
        if (resendRemaining > 0) {
            resendRemaining--;
        }

        if (lockRemaining > 0) {
            lockRemaining--;
        }

        updateCountdown();

        if (resendRemaining <= 0 && lockRemaining <= 0) {
            window.clearInterval(countdownTimer);
        }
    }, 1000);
});
</script>

</body>
</html>