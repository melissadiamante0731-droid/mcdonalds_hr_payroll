<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_name('mcd_spb_session');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/mcdonalds_hr_payroll/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}

function escape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function valid_csrf(): bool
{
    return hash_equals(
        csrf_token(),
        (string) ($_POST['csrf_token'] ?? '')
    );
}

/*
|--------------------------------------------------------------------------
| MFA DATABASE TABLE
|--------------------------------------------------------------------------
*/

function mfa_ensure_table(): void
{
    global $pdo;

    static $ready = false;

    if ($ready) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_mfa (
            user_id INT NOT NULL PRIMARY KEY,
            secret VARCHAR(64) NOT NULL,
            is_enabled TINYINT(1) NOT NULL DEFAULT 0,
            failed_attempts INT NOT NULL DEFAULT 0,
            locked_until DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB
        DEFAULT CHARSET=utf8mb4
        COLLATE=utf8mb4_unicode_ci
    ");

    $ready = true;
}

/*
|--------------------------------------------------------------------------
| BASE32 FUNCTIONS
|--------------------------------------------------------------------------
*/

function mfa_base32_encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $binary = '';

    foreach (str_split($data) as $char) {
        $binary .= str_pad(
            decbin(ord($char)),
            8,
            '0',
            STR_PAD_LEFT
        );
    }

    $encoded = '';

    foreach (str_split($binary, 5) as $chunk) {
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        }

        $encoded .= $alphabet[bindec($chunk)];
    }

    return $encoded;
}

function mfa_base32_decode(string $value): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    $value = strtoupper(
        preg_replace('/[^A-Z2-7]/', '', $value) ?? ''
    );

    $binary = '';

    foreach (str_split($value) as $char) {
        $position = strpos($alphabet, $char);

        if ($position === false) {
            return '';
        }

        $binary .= str_pad(
            decbin($position),
            5,
            '0',
            STR_PAD_LEFT
        );
    }

    $decoded = '';

    foreach (str_split($binary, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $decoded .= chr(bindec($chunk));
        }
    }

    return $decoded;
}

function mfa_generate_secret(): string
{
    return mfa_base32_encode(random_bytes(20));
}

/*
|--------------------------------------------------------------------------
| TOTP FUNCTIONS
|--------------------------------------------------------------------------
*/

function mfa_totp_code(
    string $secret,
    ?int $timestamp = null
): string {
    $key = mfa_base32_decode($secret);

    if ($key === '') {
        return '';
    }

    $counter = (int) floor(($timestamp ?? time()) / 30);

    $high = intdiv($counter, 0x100000000);
    $low = $counter % 0x100000000;

    $message = pack('N2', $high, $low);

    $hash = hash_hmac('sha1', $message, $key, true);

    $offset = ord($hash[19]) & 0x0f;

    $binary =
        ((ord($hash[$offset]) & 0x7f) << 24)
        | ((ord($hash[$offset + 1]) & 0xff) << 16)
        | ((ord($hash[$offset + 2]) & 0xff) << 8)
        | (ord($hash[$offset + 3]) & 0xff);

    return str_pad(
        (string) ($binary % 1000000),
        6,
        '0',
        STR_PAD_LEFT
    );
}

function mfa_verify_code(string $secret, string $code): bool
{
    $code = preg_replace('/\D/', '', $code) ?? '';

    if (strlen($code) !== 6) {
        return false;
    }

    $now = time();

    foreach ([-1, 0, 1] as $window) {
        $expected = mfa_totp_code(
            $secret,
            $now + ($window * 30)
        );

        if (
            $expected !== ''
            && hash_equals($expected, $code)
        ) {
            return true;
        }
    }

    return false;
}

/*
|--------------------------------------------------------------------------
| MFA RECORD
|--------------------------------------------------------------------------
*/

function mfa_get_record(int $userId): ?array
{
    global $pdo;

    mfa_ensure_table();

    $stmt = $pdo->prepare(
        'SELECT *
         FROM user_mfa
         WHERE user_id = ?
         LIMIT 1'
    );

    $stmt->execute([$userId]);

    $record = $stmt->fetch(PDO::FETCH_ASSOC);

    return $record ?: null;
}

function mfa_record_failure(int $userId): int
{
    global $pdo;

    mfa_ensure_table();

    $stmt = $pdo->prepare("
        UPDATE user_mfa
        SET failed_attempts = failed_attempts + 1,
            locked_until = DATE_ADD(NOW(), INTERVAL 30 SECOND)
        WHERE user_id = ?
    ");

    $stmt->execute([$userId]);

    return 30;
}

function mfa_clear_failures(int $userId): void
{
    global $pdo;

    mfa_ensure_table();

    $stmt = $pdo->prepare("
        UPDATE user_mfa
        SET failed_attempts = 0,
            locked_until = NULL
        WHERE user_id = ?
    ");

    $stmt->execute([$userId]);
}

/*
|--------------------------------------------------------------------------
| MFA SESSION STATUS
|--------------------------------------------------------------------------
*/

function mfa_is_verified(): bool
{
    return !empty($_SESSION['user_id'])
        && !empty($_SESSION['mfa_verified'])
        && !empty($_SESSION['mfa_verified_at']);
}

/*
|--------------------------------------------------------------------------
| SENSITIVE ACTION STEP-UP VERIFICATION
|--------------------------------------------------------------------------
*/

function mfa_require_step_up(): void
{
    if (!mfa_is_verified()) {
        http_response_code(403);
        exit('MFA verification required.');
    }

    $verifiedAt = (int) ($_SESSION['mfa_verified_at'] ?? 0);

    if ($verifiedAt <= 0 || (time() - $verifiedAt) > 300) {
        $userId = (int) ($_SESSION['user_id'] ?? 0);

        if ($userId <= 0) {
            header('Location: /mcdonalds_hr_payroll/index.php');
            exit;
        }

        $_SESSION['mfa_pending_user_id'] = $userId;
        $_SESSION['mfa_step_up_required'] = true;

        $returnTo = (string) ($_SERVER['REQUEST_URI'] ?? '');

        if (
            $returnTo !== ''
            && str_starts_with($returnTo, '/mcdonalds_hr_payroll/')
            && !str_contains($returnTo, "\r")
            && !str_contains($returnTo, "\n")
            && !str_contains($returnTo, '://')
        ) {
            $_SESSION['mfa_step_up_return'] = $returnTo;
        } else {
            unset($_SESSION['mfa_step_up_return']);
        }

        header('Location: /mcdonalds_hr_payroll/mfa.php?step_up=1');
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| COMPLETE MFA LOGIN
|--------------------------------------------------------------------------
*/

function mfa_complete_login(int $userId): void
{
    global $pdo;

    $stmt = $pdo->prepare("
        SELECT
            u.id,
            r.role_name
        FROM users u
        INNER JOIN roles r
            ON r.id = u.role_id
        WHERE u.id = ?
          AND u.is_active = 1
        LIMIT 1
    ");

    $stmt->execute([$userId]);

    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account) {
        throw new RuntimeException('Account is inactive or unavailable.');
    }

    if ((string) $account['role_name'] === 'applicant') {
        throw new RuntimeException('Applicants do not use staff MFA verification.');
    }

    session_regenerate_id(true);

    $_SESSION['user_id'] = $userId;
    $_SESSION['mfa_verified'] = true;
    $_SESSION['mfa_verified_at'] = time();

    unset(
        $_SESSION['mfa_pending_user_id'],
        $_SESSION['mfa_setup_secret'],
        $_SESSION['mfa_step_up_required']
    );

    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/*
|--------------------------------------------------------------------------
| CURRENT USER
|--------------------------------------------------------------------------
| Applicant:
|   Direct access without MFA.
|
| All other active roles:
|   MFA verification is mandatory.
|--------------------------------------------------------------------------
*/

function current_user(): ?array
{
    global $pdo;

    $id = (int) ($_SESSION['user_id'] ?? 0);

    if ($id <= 0) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT
            u.id,
            u.full_name,
            u.email,
            u.role_id,
            u.department_id,
            d.department_name,
            r.role_name
        FROM users u
        INNER JOIN roles r
            ON r.id = u.role_id
        LEFT JOIN departments d
            ON d.id = u.department_id
        WHERE u.id = ?
          AND u.is_active = 1
        LIMIT 1
    ");

    $stmt->execute([$id]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        unset(
            $_SESSION['user_id'],
            $_SESSION['mfa_verified'],
            $_SESSION['mfa_verified_at'],
            $_SESSION['mfa_pending_user_id'],
            $_SESSION['mfa_step_up_required'],
            $_SESSION['mfa_step_up_return']
        );

        return null;
    }

    $role = (string) ($user['role_name'] ?? '');

    /*
    |--------------------------------------------------------------------------
    | APPLICANT EXCEPTION
    |--------------------------------------------------------------------------
    */

    if ($role === 'applicant') {
        unset(
            $_SESSION['mfa_verified'],
            $_SESSION['mfa_verified_at'],
            $_SESSION['mfa_pending_user_id'],
            $_SESSION['mfa_step_up_required'],
            $_SESSION['mfa_step_up_return']
        );

        return $user;
    }

    /*
    |--------------------------------------------------------------------------
    | ALL OTHER ROLES REQUIRE MFA
    |--------------------------------------------------------------------------
    */

    $verified = !empty($_SESSION['mfa_verified'])
        && !empty($_SESSION['mfa_verified_at']);

    if (!$verified) {
        $_SESSION['mfa_pending_user_id'] = $id;

        unset(
            $_SESSION['user_id'],
            $_SESSION['mfa_verified'],
            $_SESSION['mfa_verified_at'],
            $_SESSION['mfa_step_up_required'],
            $_SESSION['mfa_step_up_return']
        );

        header('Location: /mcdonalds_hr_payroll/mfa.php');
        exit;
    }

    return $user;
}

/*
|--------------------------------------------------------------------------
| REQUIRE LOGIN
|--------------------------------------------------------------------------
*/

function require_login(): array
{
    $user = current_user();

    if (!$user) {
        if (!empty($_SESSION['mfa_pending_user_id'])) {
            header('Location: /mcdonalds_hr_payroll/mfa.php');
        } else {
            header('Location: /mcdonalds_hr_payroll/index.php');
        }

        exit;
    }

    return $user;
}

/*
|--------------------------------------------------------------------------
| SIGN IN
|--------------------------------------------------------------------------
| Applicant:
|   Set authenticated session immediately.
|
| All other roles:
|   Create pending MFA session only.
|--------------------------------------------------------------------------
*/

function sign_in(int $userId): void
{
    global $pdo;

    $stmt = $pdo->prepare("
        SELECT
            u.id,
            r.role_name
        FROM users u
        INNER JOIN roles r
            ON r.id = u.role_id
        WHERE u.id = ?
          AND u.is_active = 1
        LIMIT 1
    ");

    $stmt->execute([$userId]);

    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account) {
        throw new RuntimeException('Unable to sign in. Account is inactive or unavailable.');
    }

    session_regenerate_id(true);

    unset(
        $_SESSION['user_id'],
        $_SESSION['mfa_verified'],
        $_SESSION['mfa_verified_at'],
        $_SESSION['mfa_pending_user_id'],
        $_SESSION['mfa_setup_secret'],
        $_SESSION['mfa_step_up_required'],
        $_SESSION['mfa_step_up_return']
    );

    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    $role = (string) ($account['role_name'] ?? '');

    if ($role === 'applicant') {
        $_SESSION['user_id'] = $userId;

        return;
    }

    $_SESSION['mfa_pending_user_id'] = $userId;
}
