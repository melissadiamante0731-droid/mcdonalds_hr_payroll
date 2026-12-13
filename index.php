<?php
require_once __DIR__ . '/includes/auth.php';

if (current_user()) {
    header('Location: dashboard.php');
    exit;
}

$view = ($_GET['view'] ?? 'login') === 'signup'
    ? 'signup'
    : 'login';

$errors = [];
$fullName = '';
$email = '';
$selectedOpening = '';

$googleLoginError = (string)($_SESSION['google_login_error'] ?? '');
unset($_SESSION['google_login_error']);

try {
    $stmt = $pdo->query(
        "SELECT
            o.id,
            p.position_name,
            d.department_name
         FROM job_openings o
         JOIN positions p ON p.id = o.position_id
         JOIN departments d ON d.id = p.department_id
         WHERE o.is_open = 1
           AND d.is_active = 1
         ORDER BY d.department_name, p.position_name"
    );

    $openings = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $openings = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = (string)($_POST['action'] ?? '');

    $view = $action === 'signup' ? 'signup' : 'login';

    $email = strtolower(trim(
        (string)($_POST['email'] ?? '')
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

                $stmt = $pdo->prepare(
                    'SELECT
                        u.id,
                        u.email,
                        u.password_hash,
                        u.is_active,
                        r.role_name
                     FROM users u
                     JOIN roles r ON r.id = u.role_id
                     WHERE u.email = ?
                     LIMIT 1'
                );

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

                    session_regenerate_id(true);

                    $_SESSION['user_id'] = (int)$account['id'];

                    header('Location: dashboard.php');
                    exit;
                }

            } catch (Throwable $e) {
                $errors[] = 'Unable to sign in. Please try again.';
            }
        }

    } elseif ($action === 'signup') {

        $fullName = trim(
            (string)($_POST['full_name'] ?? '')
        );

        $password = (string)($_POST['password'] ?? '');

        $confirm = (string)($_POST['confirm_password'] ?? '');

        $selectedOpening = (string)($_POST['job_opening_id'] ?? '');

        $openingId = filter_var(
            $selectedOpening,
            FILTER_VALIDATE_INT
        );

        // VALIDATION

        if (strlen($fullName) < 2 || strlen($fullName) > 150) {
            $errors[] = 'Enter a valid full name.';
        }

        if (
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            strlen($email) > 150
        ) {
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
            $errors[] =
                'Use 12-72 password characters with uppercase, lowercase, number and symbol.';
        }

        if ($password !== $confirm) {
            $errors[] = 'Passwords do not match.';
        }

        if (!$errors) {

            try {

                $pdo->beginTransaction();

                // CHECK IF POSITION IS STILL OPEN

                $stmt = $pdo->prepare(
                    'SELECT p.position_name
                     FROM job_openings o
                     JOIN positions p ON p.id = o.position_id
                     JOIN departments d ON d.id = p.department_id
                     WHERE o.id = ?
                       AND o.is_open = 1
                       AND d.is_active = 1
                     FOR UPDATE'
                );

                $stmt->execute([(int)$openingId]);

                $position = $stmt->fetchColumn();

                if (!$position) {
                    throw new RuntimeException(
                        'This position is no longer open. Choose another.'
                    );
                }

                // CHECK DUPLICATE EMAIL

                $stmt = $pdo->prepare(
                    'SELECT id FROM users WHERE email = ? LIMIT 1'
                );

                $stmt->execute([$email]);

                if ($stmt->fetch()) {
                    throw new RuntimeException(
                        'An account with this email already exists.'
                    );
                }

                // GET APPLICANT ROLE

                $stmt = $pdo->prepare(
                    "SELECT id FROM roles WHERE role_name = 'applicant' LIMIT 1"
                );

                $stmt->execute();

                $roleId = $stmt->fetchColumn();

                if (!$roleId) {
                    throw new RuntimeException(
                        'Applicant role is not configured.'
                    );
                }

                // CREATE USER ACCOUNT

                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $stmt = $pdo->prepare(
                    'INSERT INTO users
                        (email, password_hash, role_id, is_active, created_at)
                     VALUES (?, ?, ?, 1, NOW())'
                );

                $stmt->execute([
                    $email,
                    $passwordHash,
                    (int)$roleId
                ]);

                $userId = (int)$pdo->lastInsertId();

                // CREATE APPLICANT RECORD

                $stmt = $pdo->prepare(
                    'INSERT INTO applicants
                        (user_id, full_name, email, job_opening_id, application_status, created_at)
                     VALUES (?, ?, ?, ?, ?, NOW())'
                );

                $stmt->execute([
                    $userId,
                    $fullName,
                    $email,
                    (int)$openingId,
                    'Pending'
                ]);

                $pdo->commit();

                header('Location: index.php?registered=1');
                exit;

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $errors[] = $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Unable to create your account. Please try again.';
            }
        }
    }
}

if (isset($_GET['registered'])) {
    $view = 'login';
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

        /* =====================================
           MCDONALD'S BRAND FONT
        ===================================== */

        @font-face {
            font-family: 'McLawsuit';
            src: url('assets/fonts/mclawsui.ttf') format('truetype');
            font-weight: normal;
            font-style: normal;
            font-display: swap;
        }

        /* =====================================
           GLOBAL AUTHENTICATION PAGE
        ===================================== */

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

        /* =====================================
           MAIN WRAPPER
        ===================================== */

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

        /* =====================================
           LEFT BRAND PANEL
        ===================================== */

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

        /* =====================================
           GOLDEN ARCHES
        ===================================== */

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

        /* =====================================
           RIGHT FORM PANEL
        ===================================== */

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

        /* =====================================
           FORM HEADING
        ===================================== */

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

        /* =====================================
           FORM ELEMENTS
        ===================================== */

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

        /* =====================================
           PRIMARY BUTTON
        ===================================== */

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

        /* =====================================
           GOOGLE SIGN-IN BUTTON
        ===================================== */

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

        /* =====================================
           FOOTER
        ===================================== */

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

        /* =====================================
           ALERTS
        ===================================== */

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
            border: 1px solid #F2D98C;
            border-radius: 10px;
            background: #FFF8DF;
            color: #765600;
            font-size: 13px;
        }

        /* =====================================
           RESPONSIVE
        ===================================== */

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

        <!-- LEFT BRAND PANEL -->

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

        <!-- RIGHT FORM PANEL -->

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

                <!-- LOGIN FORM -->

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

                <!-- APPLICANT SIGN UP -->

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
