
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

// LOAD CURRENTLY OPEN POSITIONS
$openings = $pdo->query(
    'SELECT o.id,
            p.position_name,
            d.id AS department_id,
            d.department_name
     FROM job_openings o
     JOIN positions p ON p.id = o.position_id
     JOIN departments d ON d.id = p.department_id
     WHERE o.is_open = 1
       AND d.is_active = 1
     ORDER BY d.department_name, p.position_name'
)->fetchAll();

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

        $lockUntil = (int)($_SESSION['lock_until'] ?? 0);

        if ($lockUntil > time()) {

            $errors[] =
                'Too many attempts. Try again in 15 minutes.';

        } else {

            if ($lockUntil > 0) {
                unset($_SESSION['lock_until']);
                $_SESSION['failed_login'] = 0;
            }

            $stmt = $pdo->prepare(
                'SELECT id, password_hash
                 FROM users
                 WHERE email = ?
                   AND is_active = 1
                 LIMIT 1'
            );

            $stmt->execute([$email]);
            $account = $stmt->fetch();

            if (
                $account &&
                password_verify(
                    $password,
                    $account['password_hash']
                )
            ) {

                unset(
                    $_SESSION['failed_login'],
                    $_SESSION['lock_until']
                );

                sign_in((int)$account['id']);

                header('Location: dashboard.php');
                exit;
            }

            $_SESSION['failed_login'] =
                (int)($_SESSION['failed_login'] ?? 0) + 1;

            if ($_SESSION['failed_login'] >= 5) {

                $_SESSION['lock_until'] = time() + 900;

                $errors[] =
                    'Too many attempts. Try again in 15 minutes.';

            } else {

                $errors[] = 'Invalid email or password.';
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

                // APPLICANT ROLE ONLY

                $stmt = $pdo->prepare(
                    "SELECT id
                     FROM roles
                     WHERE role_name = 'applicant'
                     LIMIT 1"
                );

                $stmt->execute();

                $roleId = $stmt->fetchColumn();

                if (!$roleId) {
                    throw new RuntimeException(
                        'Applicant registration is unavailable.'
                    );
                }

                // CREATE APPLICANT ACCOUNT

                $stmt = $pdo->prepare(
                    'INSERT INTO users
                     (
                        full_name,
                        email,
                        password_hash,
                        role_id,
                        is_active
                     )
                     VALUES (?, ?, ?, ?, 1)'
                );

                $stmt->execute([
                    $fullName,
                    $email,
                    password_hash($password, PASSWORD_DEFAULT),
                    (int)$roleId
                ]);

                $userId = (int)$pdo->lastInsertId();

                // SAVE JOB APPLICATION

                $stmt = $pdo->prepare(
                    'INSERT INTO job_applications
                     (
                        user_id,
                        job_opening_id,
                        position_applied
                     )
                     VALUES (?, ?, ?)'
                );

                $stmt->execute([
                    $userId,
                    (int)$openingId,
                    $position
                ]);

                // RECORD AUDIT EVENT

                $stmt = $pdo->prepare(
                    'INSERT INTO audit_logs
                     (
                        actor_user_id,
                        target_user_id,
                        action,
                        details
                     )
                     VALUES (?, ?, ?, ?)'
                );

                $stmt->execute([
                    $userId,
                    $userId,
                    'APPLICANT_REGISTER',
                    'Applicant submitted an online application.'
                ]);

                $pdo->commit();

                sign_in($userId);

                header('Location: dashboard.php');
                exit;

            } catch (RuntimeException $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $errors[] = $e->getMessage();

            } catch (PDOException $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log($e->getMessage());

                $errors[] = $e->getCode() === '23000'
                    ? 'This email is already registered.'
                    : 'Registration failed. Please try again.';

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log($e->getMessage());

                $errors[] = 'Registration failed. Please try again.';
            }
        }

    } else {

        $errors[] = 'Invalid action.';
    }
}

// BUILD DEPARTMENT DROPDOWN

$availableDepartments = [];
$selectedDepartment = '';

foreach ($openings as $opening) {

    $availableDepartments[
        (int)$opening['department_id']
    ] = $opening['department_name'];

    if ($selectedOpening === (string)$opening['id']) {
        $selectedDepartment = (string)$opening['department_id'];
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1">

<meta name="theme-color" content="#DA291C">

<title>McDonald's San Pedro Bayan | HR & Payroll</title>

<link rel="stylesheet" href="css/style.css">

<style>

/* =====================================
   MCDONALD'S BRAND COLORS
===================================== */

:root {
    --mc-red: #DA291C;
    --mc-red-dark: #B91F16;
    --mc-yellow: #FFC72C;
    --mc-cream: #FFF9ED;
    --mc-white: #FFFFFF;
    --mc-dark: #292929;
    --mc-muted: #777777;
    --mc-border: #E9E1D6;
    --mc-green: #718B75;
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

/* Yellow decorative curves */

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
    font-size: clamp(36px, 4vw, 57px);
    line-height: 1.12;
    font-weight: 900;
    letter-spacing: -1.5px;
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

/* GOLDEN ARCHES */

.auth-page .brand-arches {
    position: relative;
    z-index: 2;
    width: fit-content;
    margin: 40px 0 15px;
    color: var(--mc-yellow);
    font-size: 150px;
    font-weight: 900;
    line-height: 0.9;
    font-family: Arial, sans-serif;
    text-shadow: 0 8px 25px rgba(0,0,0,0.12);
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
    font-size: 13px;
    font-weight: 800;
    letter-spacing: 0.7px;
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
    margin: 12px 0 0;
    color: var(--mc-muted);
    font-size: 14px;
    line-height: 1.6;
}

/* =====================================
   ALERT MESSAGES
===================================== */

.auth-page .error-box {
    margin-bottom: 20px;
    padding: 15px 18px;
    border: 1px solid #F2C5C1;
    border-left: 4px solid var(--mc-red);
    border-radius: 10px;
    background: #FFF1EF;
    color: #A51F18;
    font-size: 13px;
}

.auth-page .error-box p {
    margin: 4px 0;
    line-height: 1.5;
}

.auth-page .success-box {
    margin-bottom: 20px;
    padding: 15px 18px;
    border: 1px solid #C9DDCA;
    border-left: 4px solid var(--mc-green);
    border-radius: 10px;
    background: #EFF7EF;
    color: #426448;
    font-size: 13px;
}

/* =====================================
   FORM LABELS
===================================== */

.auth-page .form-panel form label {
    display: block;
    margin: 18px 0 8px;
    color: #343434;
    font-size: 13px;
    font-weight: 700;
}

/* =====================================
   INPUTS AND SELECTS
===================================== */

.auth-page .form-panel form input:not([type="hidden"]),
.auth-page .form-panel form select {
    display: block;
    width: 100%;
    min-height: 51px;
    padding: 13px 15px;
    border: 1px solid var(--mc-border);
    border-radius: 11px;
    outline: none;
    background: #FFFCF7;
    color: var(--mc-dark);
    font-family: inherit;
    font-size: 14px;
    transition: border-color 0.2s, box-shadow 0.2s, background 0.2s;
}

.auth-page .form-panel form input:focus,
.auth-page .form-panel form select:focus {
    border-color: var(--mc-red);
    background: #FFFFFF;
    box-shadow: 0 0 0 4px rgba(218,41,28,0.09);
}

.auth-page .form-panel form input::placeholder {
    color: #A5A5A5;
}

.auth-page .form-panel form select:disabled {
    cursor: not-allowed;
    opacity: 0.65;
}

.auth-page .input-note {
    margin: 8px 0 0;
    color: #888888;
    font-size: 11px;
    line-height: 1.5;
}

/* =====================================
   PRIMARY BUTTON
===================================== */

.auth-page .primary-btn {
    width: 100%;
    min-height: 53px;
    margin-top: 27px;
    padding: 14px 20px;
    border: none;
    border-radius: 11px;
    background: var(--mc-red);
    color: #FFFFFF;
    font-size: 15px;
    font-weight: 800;
    letter-spacing: 0.3px;
    cursor: pointer;
    box-shadow: 0 6px 15px rgba(218,41,28,0.18);
    transition: background 0.2s, transform 0.2s, box-shadow 0.2s;
}

.auth-page .primary-btn:hover {
    background: var(--mc-red-dark);
    transform: translateY(-2px);
    box-shadow: 0 9px 20px rgba(218,41,28,0.25);
}

.auth-page .primary-btn:active {
    transform: translateY(0);
}

.auth-page .primary-btn:disabled {
    background: #AAAAAA;
    box-shadow: none;
    cursor: not-allowed;
    transform: none;
}

/* =====================================
   FOOTER LINKS
===================================== */

.auth-page .form-footer {
    margin: 25px 0 0;
    text-align: center;
    color: var(--mc-muted);
    font-size: 13px;
}

.auth-page .form-footer a {
    margin-left: 5px;
    color: var(--mc-red);
    font-weight: 800;
    text-decoration: none;
}

.auth-page .form-footer a:hover {
    color: var(--mc-red-dark);
    text-decoration: underline;
}

/* =====================================
   BRAND FOOTER STRIP
===================================== */

.auth-page .brand-footer {
    margin-top: 28px;
    padding: 14px;
    border-radius: 12px;
    background: #FFF3D3;
    color: #9D251C;
    text-align: center;
    font-size: 12px;
    font-weight: 700;
}

.auth-page .brand-footer span {
    color: #D59C00;
    margin-right: 7px;
    font-size: 18px;
}

/* =====================================
   MOBILE RESPONSIVENESS
===================================== */

@media (max-width: 900px) {

    body.auth-page {
        padding: 20px;
        align-items: flex-start;
    }

    .auth-page .auth-wrapper {
        max-width: 600px;
        grid-template-columns: 1fr;
        min-height: auto;
    }

    .auth-page .brand-panel {
        min-height: 270px;
        padding: 35px 35px;
    }

    .auth-page .brand-panel h1 {
        margin: 20px 0 12px;
        font-size: 35px;
    }

    .auth-page .brand-panel > p {
        font-size: 14px;
    }

    .auth-page .brand-arches {
        position: absolute;
        right: 35px;
        bottom: 15px;
        margin: 0;
        font-size: 100px;
        opacity: 0.7;
    }

    .auth-page .brand-note {
        margin-top: 20px;
        padding-top: 12px;
    }

    .auth-page .form-panel {
        padding: 40px 35px;
    }
}

@media (max-width: 480px) {

    body.auth-page {
        padding: 12px;
    }

    .auth-page .auth-wrapper {
        border-radius: 18px;
    }

    .auth-page .brand-panel {
        min-height: 235px;
        padding: 28px 24px;
    }

    .auth-page .brand-panel h1 {
        font-size: 30px;
    }

    .auth-page .brand-panel > p {
        max-width: 260px;
        font-size: 12px;
    }

    .auth-page .brand-arches {
        right: 15px;
        bottom: 20px;
        font-size: 70px;
    }

    .auth-page .form-panel {
        padding: 32px 23px;
    }

    .auth-page .form-heading h2 {
        font-size: 27px;
    }

    .auth-page .form-panel form input:not([type="hidden"]),
    .auth-page .form-panel form select {
        min-height: 48px;
        font-size: 13px;
    }
}

</style>

</head>

<body class="auth-page">

<div class="auth-wrapper">

    <!-- LEFT BRAND PANEL -->

    <section class="brand-panel">

        <div class="brand-tag">
            HR &amp; PAYROLL SYSTEM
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
            M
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

                <input
                    type="password"
                    id="password"
                    name="password"
                    placeholder="Enter your password"
                    autocomplete="current-password"
                    required
                >

                <button
                    type="submit"
                    class="primary-btn"
                >
                    Log In
                </button>

            </form>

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

                <!-- AVAILABLE DEPARTMENTS -->

                <label for="applyDepartment">
                    Department
                </label>

                <select
                    id="applyDepartment"
                    <?= !$openings ? 'disabled' : 'required' ?>
                >

                    <option value="">
                        <?= $openings
                            ? 'Select Department'
                            : 'No hiring departments available' ?>
                    </option>

                    <?php foreach (
                        $availableDepartments as $departmentId => $departmentName
                    ): ?>

                        <option
                            value="<?= (int)$departmentId ?>"
                            <?= $selectedDepartment === (string)$departmentId
                                ? 'selected'
                                : '' ?>
                        >
                            <?= escape($departmentName) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <!-- AVAILABLE POSITIONS -->

                <label for="job_opening_id">
                    Position Applying For
                </label>

                <select
                    id="job_opening_id"
                    name="job_opening_id"
                    required
                    disabled
                >

                    <option value="">
                        Select Department First
                    </option>

                    <?php foreach ($openings as $opening): ?>

                        <option
                            value="<?= (int)$opening['id'] ?>"
                            data-dept="<?= (int)$opening['department_id'] ?>"
                        >
                            <?= escape($opening['position_name']) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <label for="password">
                    Password
                </label>

                <input
                    type="password"
                    id="password"
                    name="password"
                    placeholder="Create a strong password"
                    minlength="12"
                    maxlength="72"
                    autocomplete="new-password"
                    required
                >

                <p class="input-note">
                    12-72 characters with uppercase, lowercase, number and symbol.
                </p>

                <label for="confirm_password">
                    Confirm Password
                </label>

                <input
                    type="password"
                    id="confirm_password"
                    name="confirm_password"
                    placeholder="Confirm your password"
                    autocomplete="new-password"
                    required
                >

                <button
                    type="submit"
                    class="primary-btn"
                    <?= !$openings ? 'disabled' : '' ?>
                >
                    <?= $openings
                        ? 'Create Account & Apply'
                        : 'Applications Currently Closed' ?>
                </button>

            </form>

            <div class="brand-footer">
                <span>✦</span>
                McDonald's. Better Together.
            </div>

            <p class="form-footer">

                Already have an account?

                <a href="index.php">
                    Sign In
                </a>

            </p>

        <?php endif; ?>

    </section>

</div>

<?php if ($view === 'signup'): ?>

<script>

// ONLY CURRENTLY HIRING POSITIONS

const department =
    document.getElementById('applyDepartment');

const position =
    document.getElementById('job_opening_id');

const openings = Array.from(position.options)
    .filter(option => option.value)
    .map(option => ({
        id: option.value,
        name: option.textContent.trim(),
        department: option.dataset.dept
    }));

function updateAvailablePositions(selected = '') {

    position.replaceChildren();

    const placeholder = new Option(
        department.value
            ? 'Select Available Position'
            : 'Select Department First',
        ''
    );

    position.add(placeholder);

    const matching = openings.filter(
        item => item.department === department.value
    );

    matching.forEach(item => {
        position.add(
            new Option(item.name, item.id)
        );
    });

    if (department.value && matching.length === 0) {
        placeholder.textContent = 'No Positions Available';
    }

    position.disabled = matching.length === 0;

    if (matching.some(
        item => item.id === String(selected)
    )) {
        position.value = String(selected);
    }
}

department.addEventListener('change', function () {
    updateAvailablePositions();
});

updateAvailablePositions(
    <?= json_encode(
        $selectedOpening,
        JSON_HEX_TAG |
        JSON_HEX_AMP |
        JSON_HEX_APOS |
        JSON_HEX_QUOT
    ) ?>
);

</script>

<?php endif; ?>

</body>
</html>
