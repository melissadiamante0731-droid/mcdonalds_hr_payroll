<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
date_default_timezone_set('Asia/Manila');

if (current_user()) {
    header('Location: dashboard.php');
    exit;
}

$view = ($_GET['view'] ?? 'login') === 'signup' ? 'signup' : 'login';
$errors = [];
$fullName = '';
$email = '';
$selectedOpening = '';
$otpPending = !empty($_SESSION['applicant_signup_email']);
$pendingEmail = (string)($_SESSION['applicant_signup_email'] ?? '');
$googleLoginError = (string)($_SESSION['google_login_error'] ?? '');
unset($_SESSION['google_login_error']);

function applicant_signup_ensure_table(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS applicant_signup_verifications (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        full_name VARCHAR(150) NOT NULL,
        email VARCHAR(150) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        job_opening_id INT NOT NULL,
        otp_hash VARCHAR(255) NOT NULL,
        expires_at DATETIME NOT NULL,
        resend_after DATETIME NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_applicant_signup_email (email),
        KEY idx_applicant_signup_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function applicant_smtp_read($socket): string
{
    $response = '';

    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;

        if (strlen($line) < 4 || $line[3] === ' ') {
            break;
        }
    }

    if ($response === '' || !preg_match('/^[23]/', $response)) {
        throw new RuntimeException('Email service did not accept the request. Please try again later.');
    }

    return $response;
}

function applicant_smtp_command($socket, string $command): string
{
    fwrite($socket, $command . "\r\n");
    return applicant_smtp_read($socket);
}

function applicant_send_otp_email(string $to, string $name, string $otp): void
{
    if (!defined('MFA_SENDER_EMAIL')) {
        define('MFA_SENDER_EMAIL', 'ysahbase@gmail.com');
    }

    if (!defined('MFA_SENDER_NAME')) {
        define('MFA_SENDER_NAME', "McDonald's San Pedro Bayan");
    }

    if (!defined('MFA_SMTP_HOST')) {
        define('MFA_SMTP_HOST', 'smtp.gmail.com');
    }

    if (!defined('MFA_SMTP_PORT')) {
        define('MFA_SMTP_PORT', 587);
    }

    require_once __DIR__ . '/config/mail.php';

    if (!defined('MFA_SMTP_PASSWORD') || trim((string)MFA_SMTP_PASSWORD) === '') {
        throw new RuntimeException('Email verification is not configured. Please contact the administrator.');
    }

    $host = defined('MFA_SMTP_HOST') ? MFA_SMTP_HOST : 'smtp.gmail.com';
    $port = defined('MFA_SMTP_PORT') ? (int)MFA_SMTP_PORT : 587;
    $from = defined('MFA_SENDER_EMAIL') ? MFA_SENDER_EMAIL : '';
    $senderName = defined('MFA_SENDER_NAME') ? MFA_SENDER_NAME : "McDonald's San Pedro Bayan";

    if ($from === '') {
        throw new RuntimeException('Email sender is not configured. Please contact the administrator.');
    }

    $socket = stream_socket_client(
        'tcp://' . $host . ':' . $port,
        $errno,
        $errstr,
        15,
        STREAM_CLIENT_CONNECT
    );

    if (!$socket) {
        error_log('Applicant signup SMTP connection failed: ' . $errstr . ' (' . $errno . ')');
        throw new RuntimeException('Unable to send the verification email. Please try again later.');
    }

    stream_set_timeout($socket, 15);

    try {
        applicant_smtp_read($socket);
        applicant_smtp_command($socket, 'EHLO localhost');
        applicant_smtp_command($socket, 'STARTTLS');

        if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('Could not secure the email connection.');
        }

        applicant_smtp_command($socket, 'EHLO localhost');
        applicant_smtp_command($socket, 'AUTH LOGIN');
        applicant_smtp_command($socket, base64_encode($from));
        applicant_smtp_command(
            $socket,
            base64_encode(str_replace(' ', '', (string)MFA_SMTP_PASSWORD))
        );

        applicant_smtp_command($socket, 'MAIL FROM:<' . $from . '>');
        applicant_smtp_command($socket, 'RCPT TO:<' . $to . '>');
        applicant_smtp_command($socket, 'DATA');

        $safeName = '=?UTF-8?B?' . base64_encode($senderName) . '?=';
        $subject = 'Verify your applicant account - McDonald\'s San Pedro Bayan';

        $body = "Hello " . $name . ",\r\n\r\n";
        $body .= "Your email verification code is: " . $otp . "\r\n\r\n";
        $body .= "This code expires in 5 minutes. If you did not request this, you may ignore this email.\r\n\r\n";
        $body .= "McDonald's San Pedro Bayan HR Team";

        $headers = "From: " . $safeName . " <" . $from . ">\r\n";
        $headers .= "To: <" . $to . ">\r\n";
        $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";

        $message = $headers . "\r\n" . $body;
        $message = preg_replace('/(?m)^\./', '..', $message) ?? $message;

        fwrite($socket, $message . "\r\n.\r\n");
        applicant_smtp_read($socket);
        applicant_smtp_command($socket, 'QUIT');
    } finally {
        fclose($socket);
    }
}

function applicant_start_signup(
    PDO $pdo,
    string $fullName,
    string $email,
    string $password,
    int $openingId
): void {
    applicant_signup_ensure_table($pdo);

    $opening = $pdo->prepare("
        SELECT o.id
        FROM job_openings o
        JOIN positions p ON p.id = o.position_id
        JOIN departments d ON d.id = p.department_id
        WHERE o.id = ?
          AND o.is_open = 1
          AND d.is_active = 1
        LIMIT 1
    ");

    $opening->execute([$openingId]);

    if (!$opening->fetchColumn()) {
        throw new RuntimeException('This position is no longer open. Choose another.');
    }

    $exists = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $exists->execute([$email]);

    if ($exists->fetchColumn()) {
        throw new RuntimeException('An account with this email already exists.');
    }

    $otp = (string)random_int(100000, 999999);
    $hash = password_hash($otp, PASSWORD_DEFAULT);
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $pdo->prepare("
        INSERT INTO applicant_signup_verifications
            (full_name, email, password_hash, job_opening_id, otp_hash, expires_at, resend_after, attempts, created_at)
        VALUES
            (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 5 MINUTE), DATE_ADD(NOW(), INTERVAL 30 SECOND), 0, NOW())
        ON DUPLICATE KEY UPDATE
            full_name = VALUES(full_name),
            password_hash = VALUES(password_hash),
            job_opening_id = VALUES(job_opening_id),
            otp_hash = VALUES(otp_hash),
            expires_at = VALUES(expires_at),
            resend_after = VALUES(resend_after),
            attempts = 0,
            created_at = NOW()
    ");

    $stmt->execute([
        $fullName,
        $email,
        $passwordHash,
        $openingId,
        $hash
    ]);

    try {
        applicant_send_otp_email($email, $fullName, $otp);
    } catch (Throwable $e) {
        $delete = $pdo->prepare('DELETE FROM applicant_signup_verifications WHERE email = ?');
        $delete->execute([$email]);
        throw $e;
    }

    $_SESSION['applicant_signup_email'] = $email;
}

function applicant_verify_signup(PDO $pdo, string $email, string $otp): void
{
    applicant_signup_ensure_table($pdo);

    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare("
            SELECT *
            FROM applicant_signup_verifications
            WHERE email = ?
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->execute([$email]);
        $pending = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pending) {
            throw new RuntimeException('No pending registration was found. Please sign up again.');
        }

        if (strtotime((string)$pending['expires_at']) < time()) {
            throw new RuntimeException('Your verification code expired. Please sign up again to receive a new code.');
        }

        if ((int)$pending['attempts'] >= 5) {
            throw new RuntimeException('Too many incorrect codes. Please start registration again.');
        }

        if (!preg_match('/^[0-9]{6}$/', $otp) || !password_verify($otp, (string)$pending['otp_hash'])) {
            $pdo->prepare("
                UPDATE applicant_signup_verifications
                SET attempts = attempts + 1
                WHERE id = ?
            ")->execute([(int)$pending['id']]);

            $pdo->commit();

            throw new RuntimeException('Incorrect verification code. Please check your email and try again.');
        }

        $roleStmt = $pdo->prepare("
            SELECT id
            FROM roles
            WHERE role_name = 'applicant'
            LIMIT 1
        ");

        $roleStmt->execute();
        $roleId = (int)$roleStmt->fetchColumn();

        if ($roleId <= 0) {
            throw new RuntimeException('Applicant role is not configured.');
        }

        $duplicate = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $duplicate->execute([$email]);

        if ($duplicate->fetchColumn()) {
            throw new RuntimeException('An account with this email already exists. Please log in.');
        }

        $createUser = $pdo->prepare("
            INSERT INTO users
                (full_name, email, password_hash, role_id, is_active, created_at)
            VALUES
                (?, ?, ?, ?, 1, NOW())
        ");

        $createUser->execute([
            $pending['full_name'],
            $email,
            $pending['password_hash'],
            $roleId
        ]);

        $userId = (int)$pdo->lastInsertId();

        $openingStmt = $pdo->prepare("
            SELECT p.position_name
            FROM job_openings o
            JOIN positions p ON p.id = o.position_id
            JOIN departments d ON d.id = p.department_id
            WHERE o.id = ?
              AND o.is_open = 1
              AND d.is_active = 1
            LIMIT 1
        ");

        $openingStmt->execute([(int)$pending['job_opening_id']]);
        $positionName = $openingStmt->fetchColumn();

        if (!$positionName) {
            throw new RuntimeException('The selected job opening is no longer available. Please register again.');
        }

        $application = $pdo->prepare("
            INSERT INTO job_applications
                (user_id, job_opening_id, position_applied, application_status, applied_at)
            VALUES
                (?, ?, ?, 'submitted', NOW())
        ");

        $application->execute([
            $userId,
            (int)$pending['job_opening_id'],
            $positionName
        ]);

        $applicationId = (int)$pdo->lastInsertId();

        $hrUsers = $pdo->prepare("
            SELECT u.id
            FROM users u
            INNER JOIN roles r ON r.id = u.role_id
            WHERE r.role_name = 'hr_officer'
              AND u.is_active = 1
              AND (u.deleted_at IS NULL OR u.deleted_at = '0000-00-00 00:00:00')
        ");

        $hrUsers->execute();
        $hrIds = $hrUsers->fetchAll(PDO::FETCH_COLUMN);

        if ($hrIds) {
            $notify = $pdo->prepare("
                INSERT INTO notifications
                    (user_id, title, message, type, related_type, related_id, link, is_read, created_at)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, 0, NOW())
            ");

            $applicantName = (string)$pending['full_name'];
            $notificationTitle = 'New Job Application';
            $notificationMessage = $applicantName . ' submitted an application for ' . $positionName . '.';

            foreach ($hrIds as $hrId) {
                $notify->execute([
                    (int)$hrId,
                    $notificationTitle,
                    $notificationMessage,
                    'recruitment',
                    'job_application',
                    $applicationId,
                    'pages/recruitment.php'
                ]);
            }
        }

        $pdo->prepare("
            DELETE FROM applicant_signup_verifications
            WHERE id = ?
        ")->execute([(int)$pending['id']]);

        $pdo->commit();

        unset($_SESSION['applicant_signup_email']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

try {
    $stmt = $pdo->query("
        SELECT
            o.id,
            p.position_name,
            d.department_name
        FROM job_openings o
        JOIN positions p ON p.id = o.position_id
        JOIN departments d ON d.id = p.department_id
        WHERE o.is_open = 1
          AND d.is_active = 1
        ORDER BY d.department_name, p.position_name
    ");

    $openings = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $openings = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    $view = in_array(
        $action,
        ['signup', 'verify_signup', 'resend_signup_otp'],
        true
    ) ? 'signup' : 'login';

    $email = strtolower(trim(
        (string)($_POST['email'] ?? $_SESSION['applicant_signup_email'] ?? '')
    ));

    if (!valid_csrf()) {
        $errors[] = 'Invalid request. Refresh the page.';

    } elseif ($action === 'login') {
        $password = (string)($_POST['password'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        }

        if ($password === '') {
            $errors[] = 'Enter your password.';
        }

        if (!$errors) {
            try {
                $stmt = $pdo->prepare("
                    SELECT
                        u.id,
                        u.email,
                        u.password_hash,
                        u.is_active,
                        r.role_name
                    FROM users u
                    JOIN roles r ON r.id = u.role_id
                    WHERE u.email = ?
                    LIMIT 1
                ");

                $stmt->execute([$email]);
                $account = $stmt->fetch(PDO::FETCH_ASSOC);

                if (
                    !$account ||
                    !password_verify($password, $account['password_hash'])
                ) {
                    $errors[] = 'Incorrect email or password.';

                } elseif ((int)$account['is_active'] !== 1) {
                    $errors[] = 'This account is inactive. Contact the administrator.';

                } else {
                    sign_in((int)$account['id']);

                    // APPLICANT ONLY: direct dashboard access.
                    // ALL OTHER ROLES: MFA verification required.
                    if ((string)$account['role_name'] === 'applicant') {
                        header('Location: dashboard.php');
                    } else {
                        header('Location: mfa.php');
                    }

                    exit;
                }

            } catch (Throwable $e) {
                error_log('Login error: ' . $e->getMessage());
                $errors[] = 'Unable to sign in. Please try again.';
            }
        }

    } elseif ($action === 'signup') {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $selectedOpening = (string)($_POST['job_opening_id'] ?? '');

        $openingId = filter_var($selectedOpening, FILTER_VALIDATE_INT);

        if (strlen($fullName) < 2 || strlen($fullName) > 150) {
            $errors[] = 'Enter a valid full name.';
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $errors[] = 'Enter a valid email address.';
        }

        if (!$openingId || $openingId < 1) {
            $errors[] = 'Select an available hiring position.';
        }

        if (
            strlen($password) < 12 ||
            strlen($password) > 72 ||
            !preg_match('/[A-Z]/', $password) ||
            !preg_match('/[a-z]/', $password) ||
            !preg_match('/[0-9]/', $password) ||
            !preg_match('/[^A-Za-z0-9]/', $password)
        ) {
            $errors[] = 'Use 12-72 password characters with uppercase, lowercase, number and symbol.';
        }

        if ($password !== $confirm) {
            $errors[] = 'Passwords do not match.';
        }

        if (!$errors) {
            try {
                applicant_start_signup(
                    $pdo,
                    $fullName,
                    $email,
                    $password,
                    (int)$openingId
                );

                $otpPending = true;
                $pendingEmail = $email;
                $successMessage = 'A verification code has been sent to your email.';

            } catch (Throwable $e) {
                $errors[] = $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Unable to start registration. Please try again.';

                error_log('Applicant signup: ' . $e->getMessage());
            }
        }

    } elseif ($action === 'verify_signup') {
        $otp = trim((string)($_POST['otp'] ?? ''));
        $pendingEmail = (string)($_SESSION['applicant_signup_email'] ?? '');

        if ($pendingEmail === '') {
            $errors[] = 'Your registration session expired. Please sign up again.';

        } else {
            try {
                applicant_verify_signup($pdo, $pendingEmail, $otp);

                header('Location: index.php?registered=1');
                exit;

            } catch (Throwable $e) {
                $errors[] = $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Unable to verify your email. Please try again.';

                error_log('Applicant verification: ' . $e->getMessage());
                $otpPending = true;
            }
        }

    } elseif ($action === 'resend_signup_otp') {
        $pendingEmail = (string)($_SESSION['applicant_signup_email'] ?? '');

        if ($pendingEmail === '') {
            $errors[] = 'Your registration session expired. Please sign up again.';

        } else {
            try {
                applicant_signup_ensure_table($pdo);

                $stmt = $pdo->prepare("
                    SELECT
                        full_name,
                        email,
                        password_hash,
                        job_opening_id,
                        resend_after
                    FROM applicant_signup_verifications
                    WHERE email = ?
                    LIMIT 1
                ");

                $stmt->execute([$pendingEmail]);
                $pending = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$pending) {
                    throw new RuntimeException('No pending registration was found. Please sign up again.');
                }

                if (strtotime((string)$pending['resend_after']) > time()) {
                    throw new RuntimeException('Please wait 30 seconds before requesting another code.');
                }

                $otp = (string)random_int(100000, 999999);
                $hash = password_hash($otp, PASSWORD_DEFAULT);

                $update = $pdo->prepare("
                    UPDATE applicant_signup_verifications
                    SET
                        otp_hash = ?,
                        expires_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE),
                        resend_after = DATE_ADD(NOW(), INTERVAL 30 SECOND),
                        attempts = 0
                    WHERE email = ?
                ");

                $update->execute([$hash, $pendingEmail]);

                applicant_send_otp_email(
                    $pendingEmail,
                    (string)$pending['full_name'],
                    $otp
                );

                $successMessage = 'A new verification code has been sent.';
                $otpPending = true;

            } catch (Throwable $e) {
                $errors[] = $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Unable to resend the verification code.';

                error_log('Applicant OTP resend: ' . $e->getMessage());
                $otpPending = true;
            }
        }
    }
}

if (isset($_GET['registered'])) {
    $view = 'login';
}

if (isset($_GET['registered'])) {
    $successMessage = 'Your email is verified and your Applicant account has been created. You may now log in.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>McDonald's San Pedro Bayan | HR &amp; Payroll</title>

    <style>
        :root {
            --mc-red: #DA291C;
            --mc-dark-red: #B51F16;
            --mc-yellow: #FFC72C;
            --mc-dark: #292929;
            --mc-muted: #777777;
            --mc-border: #E9E1D6;
            --mc-green: #718B75;
            --mc-white: #FFFFFF;
            --mc-cream: #F8F5F0;
        }

        @font-face {
            font-family: 'McLawsuit';
            src: url('assets/fonts/mclawsui.ttf') format('truetype');
            font-weight: normal;
            font-style: normal;
            font-display: swap;
        }

        body.auth-page {
            margin: 0;
            min-height: 100vh;
            background: var(--mc-cream);
            color: var(--mc-dark);
            font-family: Arial, Helvetica, sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 35px;
            box-sizing: border-box;
        }

        .auth-page *,
        .auth-page *::before,
        .auth-page *::after {
            box-sizing: border-box;
        }

        .auth-page .auth-wrapper {
            width: 100%;
            max-width: 1250px;
            min-height: 730px;
            display: grid;
            grid-template-columns: 1fr 0.88fr;
            background: var(--mc-white);
            border-radius: 26px;
            overflow: hidden;
            box-shadow: 0 20px 65px rgba(80, 40, 20, 0.13);
        }

        .auth-page .brand-panel {
            position: relative;
            overflow: hidden;
            padding: 75px 65px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            color: var(--mc-white);
            background:
                radial-gradient(
                    circle at 85% 15%,
                    rgba(255, 199, 44, 0.23),
                    transparent 32%
                ),
                linear-gradient(
                    145deg,
                    #E52A1B 0%,
                    #C91E17 55%,
                    #8F1714 100%
                );
        }

        .auth-page .brand-panel::before {
            content: "";
            position: absolute;
            width: 430px;
            height: 430px;
            right: -180px;
            top: -170px;
            border: 55px solid rgba(255, 199, 44, 0.95);
            border-radius: 50%;
        }

        .auth-page .brand-panel::after {
            content: "";
            position: absolute;
            width: 500px;
            height: 500px;
            left: -250px;
            bottom: -350px;
            border: 45px solid rgba(255, 199, 44, 0.9);
            border-radius: 50%;
        }

        .auth-page .brand-tag {
            position: relative;
            z-index: 2;
            width: fit-content;
            padding: 10px 18px;
            border: 1px solid rgba(255,255,255,0.4);
            border-radius: 30px;
            background: rgba(255,255,255,0.12);
            color: var(--mc-yellow);
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 2px;
        }

        .auth-page .brand-panel h1 {
            position: relative;
            z-index: 2;
            margin: 30px 0 20px;
            font-family: Arial, Helvetica, sans-serif;
            font-size: clamp(36px, 4vw, 57px);
            line-height: 1.12;
            font-weight: normal;
            letter-spacing: 0;
            color: #FFFFFF;
        }

        .auth-page .brand-panel > p {
            position: relative;
            z-index: 2;
            max-width: 430px;
            margin: 0;
            color: rgba(255,255,255,0.9);
            font-size: 17px;
            line-height: 1.8;
        }

        .auth-page .brand-arches {
            position: relative;
            z-index: 2;
            width: 150px;
            height: 125px;
            margin: 40px 0 15px;
            display: flex;
            align-items: center;
            justify-content: center;
            filter: drop-shadow(0 8px 12px rgba(0,0,0,0.12));
        }

        .auth-page .brand-arches span {
            display: block;
            font-family: 'McLawsuit', Arial, sans-serif;
            font-size: 145px;
            line-height: 1;
            font-weight: normal;
            color: var(--mc-yellow);
        }

        .auth-page .brand-note {
            position: relative;
            z-index: 2;
            margin-top: 45px;
            padding-top: 20px;
            border-top: 1px solid rgba(255,255,255,0.25);
            color: rgba(255,255,255,0.75);
            font-size: 12px;
            letter-spacing: 0.5px;
        }

        .auth-page .form-panel {
            padding: 55px 65px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            background:
                radial-gradient(
                    circle at 100% 0%,
                    rgba(255,199,44,0.12),
                    transparent 30%
                ),
                #FFFFFF;
        }

        .auth-page .form-heading {
            margin-bottom: 30px;
        }

        .auth-page .small-brand {
            margin-bottom: 12px;
            color: var(--mc-red);
            font-family: Arial, Helvetica, sans-serif;
            font-size: 19px;
            font-weight: normal;
            letter-spacing: 0.5px;
        }

        .auth-page .form-heading h2 {
            margin: 0 0 10px;
            color: var(--mc-dark);
            font-size: 32px;
            font-weight: 800;
            letter-spacing: -0.8px;
        }

        .auth-page .form-heading h2::after {
            content: "";
            display: block;
            width: 65px;
            height: 5px;
            margin-top: 15px;
            border-radius: 5px;
            background: var(--mc-yellow);
        }

        .auth-page .form-heading p {
            margin: 0;
            color: var(--mc-muted);
            font-size: 14px;
            line-height: 1.7;
        }

        .auth-page form {
            width: 100%;
        }

        .auth-page label {
            display: block;
            margin: 17px 0 8px;
            color: var(--mc-dark);
            font-size: 13px;
            font-weight: 700;
        }

        .auth-page input,
        .auth-page select {
            width: 100%;
            min-height: 49px;
            padding: 13px 15px;
            border: 1px solid var(--mc-border);
            border-radius: 10px;
            background: #FFFFFF;
            color: var(--mc-dark);
            font-family: Arial, Helvetica, sans-serif;
            font-size: 14px;
            outline: none;
            transition: 0.2s ease;
        }

        .auth-page input:focus,
        .auth-page select:focus {
            border-color: var(--mc-red);
            box-shadow: 0 0 0 3px rgba(218,41,28,0.1);
        }

        .auth-page input::placeholder {
            color: #A5A5A5;
        }

        .auth-page .password-field {
            position: relative;
        }

        .auth-page .password-field input {
            padding-right: 55px;
        }

        .auth-page .toggle-password {
            position: absolute;
            top: 50%;
            right: 14px;
            transform: translateY(-50%);
            width: 30px;
            height: 30px;
            padding: 5px;
            border: 0;
            background: transparent;
            color: #777777;
            cursor: pointer;
        }

        .auth-page .toggle-password svg {
            width: 100%;
            height: 100%;
        }

        .auth-page .primary-btn {
            width: 100%;
            min-height: 51px;
            margin-top: 25px;
            padding: 13px 20px;
            border: 0;
            border-radius: 10px;
            background: var(--mc-red);
            color: #FFFFFF;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 15px;
            font-weight: 800;
            letter-spacing: 0.3px;
            cursor: pointer;
            transition: 0.2s ease;
        }

        .auth-page .primary-btn:hover {
            background: var(--mc-dark-red);
            transform: translateY(-1px);
            box-shadow: 0 7px 18px rgba(218,41,28,0.2);
        }

        .auth-page .google-divider {
            display: flex;
            align-items: center;
            gap: 13px;
            margin: 22px 0 17px;
            color: #999999;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1.5px;
        }

        .auth-page .google-divider::before,
        .auth-page .google-divider::after {
            content: "";
            flex: 1;
            height: 1px;
            background: var(--mc-border);
        }

        .auth-page .google-btn {
            width: 100%;
            min-height: 51px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            padding: 12px 18px;
            border: 1px solid #DADCE0;
            border-radius: 10px;
            background: #FFFFFF;
            color: #3C4043;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 14px;
            font-weight: 700;
            text-decoration: none;
            transition: 0.2s ease;
        }

        .auth-page .google-btn:hover {
            background: #F8F9FA;
            border-color: #BFC4CA;
            box-shadow: 0 3px 10px rgba(0,0,0,0.08);
            transform: translateY(-1px);
        }

        .auth-page .google-btn svg {
            width: 20px;
            height: 20px;
            flex-shrink: 0;
        }

        .auth-page .brand-footer {
            margin-top: 28px;
            color: #777777;
            text-align: center;
            font-size: 12px;
        }

        .auth-page .brand-footer span {
            color: var(--mc-yellow);
            margin-right: 5px;
        }

        .auth-page .form-footer {
            margin-top: 20px;
            color: #777777;
            text-align: center;
            font-size: 13px;
        }

        .auth-page .form-footer a {
            margin-left: 5px;
            color: var(--mc-red);
            font-weight: 800;
            text-decoration: none;
        }

        .auth-page .form-footer a:hover {
            text-decoration: underline;
        }

        .auth-page .error-box {
            margin-bottom: 20px;
            padding: 13px 16px;
            border: 1px solid #F2B8B5;
            border-radius: 10px;
            background: #FFF0EF;
            color: #A51F17;
            font-size: 13px;
        }

        .auth-page .error-box p {
            margin: 4px 0;
        }

        .auth-page .success-box {
            margin-bottom: 20px;
            padding: 13px 16px;
            border: 1px solid #A7D7B2;
            border-left: 5px solid #278348;
            border-radius: 10px;
            background: #EAF7EE;
            color: #176534;
            font-size: 13px;
        }

        @media (max-width: 1050px) {
            .auth-page .auth-wrapper {
                grid-template-columns: 1fr 1fr;
            }

            .auth-page .brand-panel {
                padding: 60px 45px;
            }

            .auth-page .form-panel {
                padding: 45px;
            }

            .auth-page .brand-panel h1 {
                font-size: 43px;
            }

            .auth-page .brand-arches {
                margin-top: 30px;
            }
        }

        @media (max-width: 760px) {
            body.auth-page {
                padding: 15px;
                align-items: flex-start;
            }

            .auth-page .auth-wrapper {
                grid-template-columns: 1fr;
                min-height: auto;
                border-radius: 18px;
            }

            .auth-page .brand-panel {
                min-height: 360px;
                padding: 45px 35px;
            }

            .auth-page .brand-panel h1 {
                font-size: 38px;
            }

            .auth-page .brand-arches {
                width: 110px;
                height: 90px;
                margin: 25px 0 5px;
            }

            .auth-page .brand-arches span {
                font-size: 110px;
            }

            .auth-page .brand-note {
                margin-top: 25px;
            }

            .auth-page .form-panel {
                padding: 40px 30px;
            }
        }
    </style>
</head>

<body class="auth-page">

    <main class="auth-wrapper">

        <section class="brand-panel">

            <div class="brand-tag">
                PEOPLE • SERVICE • EXCELLENCE
            </div>

            <h1>
                McDonald's<br>
                San Pedro Bayan
            </h1>

            <p>
                HR &amp; Payroll Management System.
                Manage people, develop talent, and
                build a stronger team together.
            </p>

            <div class="brand-arches" aria-hidden="true">
                <span>M</span>
            </div>

            <div class="brand-note">
                Branch Management Portal · Academic Prototype
            </div>

        </section>

        <section class="form-panel">

            <div class="form-heading">

                <div class="small-brand">
                    McDonald's San Pedro Bayan
                </div>

                <?php if ($view === 'login'): ?>

                    <h2>Welcome Back!</h2>

                    <p>
                        Sign in to access your HR &amp; Payroll dashboard.
                    </p>

                <?php else: ?>

                    <h2>Apply With Us</h2>

                    <p>
                        Create an account and apply for an available position.
                    </p>

                <?php endif; ?>

            </div>

            <?php if (isset($_GET['logged_out'])): ?>

                <div class="success-box">
                    You have successfully logged out.
                </div>

            <?php endif; ?>

            <?php if (isset($_GET['registered'])): ?>

                <div class="success-box">
                    Your account has been created successfully. You may now log in.
                </div>

            <?php endif; ?>

            <?php if (!empty($successMessage)): ?>
                <div class="success-box">
                    <p><?= escape($successMessage) ?></p>
                </div>
            <?php endif; ?>

            <?php if ($googleLoginError !== '' && $view === 'login'): ?>

                <div class="error-box">
                    <p><?= escape($googleLoginError) ?></p>
                </div>

            <?php endif; ?>

            <?php if ($errors): ?>

                <div class="error-box">

                    <?php foreach ($errors as $error): ?>

                        <p><?= escape($error) ?></p>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

            <?php if ($view === 'login'): ?>

                <form method="POST" action="index.php">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= escape(csrf_token()) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="login"
                    >

                    <label for="email">
                        Email Address
                    </label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        value="<?= escape($email) ?>"
                        placeholder="Enter your email"
                        autocomplete="username"
                        required
                    >

                    <label for="password">
                        Password
                    </label>

                    <div class="password-field">

                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            onclick="togglePassword('password', this)"
                            aria-label="Show password"
                        >
                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                        </button>

                    </div>

                    <button
                        type="submit"
                        class="primary-btn"
                    >
                        Log In
                    </button>

                </form>

                <div class="google-divider">
                    OR
                </div>

                <a
                    href="google_login.php"
                    class="google-btn"
                >
                    <svg viewBox="0 0 48 48" aria-hidden="true">
                        <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5Z" transform="translate(0 4)"/>
                        <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.25 5.47-4.73 7.16l7.27 5.64c4.24-3.91 7.5-9.68 7.5-17.27Z"/>
                        <path fill="#FBBC05" d="M10.53 28.59A14.4 14.4 0 0 1 9.75 24c0-1.59.27-3.13.75-4.59l-7.98-6.19A23.9 23.9 0 0 0 0 24c0 3.88.93 7.55 2.56 10.78l7.97-6.19Z" transform="translate(0 4)"/>
                        <path fill="#34A853" d="M24 48c6.47 0 11.9-2.13 15.87-5.79l-7.27-5.64c-2.02 1.36-4.61 2.18-8.6 2.18-6.26 0-11.57-4.22-13.46-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48Z"/>
                    </svg>

                    Continue with Google
                </a>

                <div class="brand-footer">
                    <span>✦</span>
                    McDonald's. Better Together.
                </div>

                <p class="form-footer">
                    Want to apply for a job?

                    <a href="index.php?view=signup">
                        Sign Up
                    </a>
                </p>

            <?php else: ?>

                <?php if ($otpPending): ?>

                    <h2>Verify Your Email</h2>

                    <p>
                        We sent a 6-digit verification code to
                        <strong><?= escape($pendingEmail) ?></strong>.
                        The code expires in 5 minutes.
                    </p>

                    <form method="POST" action="index.php">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= escape(csrf_token()) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="verify_signup"
                        >

                        <label for="signup_otp">
                            Email Verification Code
                        </label>

                        <input
                            type="text"
                            id="signup_otp"
                            name="otp"
                            inputmode="numeric"
                            pattern="[0-9]{6}"
                            maxlength="6"
                            placeholder="Enter 6-digit code"
                            autocomplete="one-time-code"
                            required
                        >

                        <button type="submit" class="primary-btn">
                            Verify Email &amp; Create Account
                        </button>

                    </form>

                    <form
                        method="POST"
                        action="index.php"
                        style="margin-top:12px"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= escape(csrf_token()) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="resend_signup_otp"
                        >

                        <button
                            type="submit"
                            class="primary-btn"
                            style="background:#555"
                        >
                            Resend Code
                        </button>

                    </form>

                <?php else: ?>

                    <form method="POST" action="index.php">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= escape(csrf_token()) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="signup"
                        >

                        <label for="full_name">
                            Full Name
                        </label>

                        <input
                            type="text"
                            id="full_name"
                            name="full_name"
                            value="<?= escape($fullName) ?>"
                            maxlength="150"
                            placeholder="Enter full name"
                            autocomplete="name"
                            required
                        >

                        <label for="email">
                            Email Address
                        </label>

                        <input
                            type="email"
                            id="email"
                            name="email"
                            value="<?= escape($email) ?>"
                            placeholder="Enter your email"
                            autocomplete="email"
                            required
                        >

                        <label for="job_opening_id">
                            Available Position
                        </label>

                        <select
                            id="job_opening_id"
                            name="job_opening_id"
                            required
                        >

                            <option value="">
                                Select a position
                            </option>

                            <?php foreach ($openings as $opening): ?>

                                <option
                                    value="<?= (int)$opening['id'] ?>"
                                    <?= $selectedOpening == $opening['id'] ? 'selected' : '' ?>
                                >
                                    <?= escape($opening['position_name']) ?>
                                    -
                                    <?= escape($opening['department_name']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <label for="password">
                            Password
                        </label>

                        <div class="password-field">

                            <input
                                type="password"
                                id="password"
                                name="password"
                                placeholder="Create a password"
                                autocomplete="new-password"
                                required
                            >

                            <button
                                type="button"
                                class="toggle-password"
                                onclick="togglePassword('password', this)"
                                aria-label="Show password"
                            >
                                <svg
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                >
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                            </button>

                        </div>

                        <label for="confirm_password">
                            Confirm Password
                        </label>

                        <div class="password-field">

                            <input
                                type="password"
                                id="confirm_password"
                                name="confirm_password"
                                placeholder="Confirm your password"
                                autocomplete="new-password"
                                required
                            >

                            <button
                                type="button"
                                class="toggle-password"
                                onclick="togglePassword('confirm_password', this)"
                                aria-label="Show password"
                            >
                                <svg
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                >
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                            </button>

                        </div>

                        <button
                            type="submit"
                            class="primary-btn"
                        >
                            Create Account
                        </button>

                    </form>

                <?php endif; ?>

                <p class="form-footer">
                    Already have an account?

                    <a href="index.php">
                        Log In
                    </a>
                </p>

            <?php endif; ?>

        </section>

    </main>

    <script>
        function togglePassword(inputId, button) {
            const input = document.getElementById(inputId);

            if (!input) {
                return;
            }

            if (input.type === 'password') {
                input.type = 'text';
                button.setAttribute('aria-label', 'Hide password');
            } else {
                input.type = 'password';
                button.setAttribute('aria-label', 'Show password');
            }
        }
    </script>

</body>
</html>