
<?php
require_once __DIR__ . '/../includes/auth.php';

$user = require_login();
$role = (string) ($user['role_name'] ?? '');

if (!in_array($role, [
    'administrator',
    'hr_officer',
    'payroll_officer'
], true)) {
    http_response_code(403);
    exit('403 Forbidden: Payroll access denied.');
}

// ==========================================
// HELPERS
// ==========================================

function payDate(string $value): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

function payRedirect(
    string $kind,
    string $message,
    int $periodId = 0
): void {
    $_SESSION['payroll_flash'] = [
        'kind' => $kind,
        'message' => $message
    ];

    $url = 'payroll.php';

    if ($periodId > 0) {
        $url .= '?period_id=' . $periodId;
    }

    header('Location: ' . $url, true, 303);
    exit;
}

function payAudit(
    PDO $pdo,
    int $actor,
    string $action,
    string $details
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs
         (actor_user_id, action, details)
         VALUES (?, ?, ?)'
    );

    $stmt->execute([
        $actor,
        $action,
        $details
    ]);
}

function payCents(string $value): int
{
    $value = trim($value);
    $negative = str_starts_with($value, '-');

    if ($negative) {
        $value = substr($value, 1);
    }

    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
        throw new RuntimeException('Invalid money amount.');
    }

    $parts = explode('.', $value, 2);
    $whole = (int) $parts[0];

    $fraction = (int) str_pad(
        $parts[1] ?? '',
        2,
        '0'
    );

    return ($negative ? -1 : 1) *
        ($whole * 100 + $fraction);
}

function payDecimal(int $cents): string
{
    $abs = abs($cents);

    return ($cents < 0 ? '-' : '') .
        intdiv($abs, 100) .
        '.' .
        str_pad(
            (string) ($abs % 100),
            2,
            '0',
            STR_PAD_LEFT
        );
}

function payPeso($value): string
{
    return '₱' . number_format((float) $value, 2);
}

function payHours($minutes): string
{
    return number_format(
        (int) $minutes / 60,
        2
    ) . ' hrs';
}

function payPositiveAmount(string $value): string
{
    $value = trim($value);

    if (!preg_match(
        '/^(?:0|[1-9]\d{0,8})(?:\.\d{1,2})?$/',
        $value
    )) {
        throw new RuntimeException(
            'Amount must be a positive number with up to two decimals.'
        );
    }

    $cents = payCents($value);

    if ($cents < 1) {
        throw new RuntimeException(
            'Amount must be greater than zero.'
        );
    }

    return payDecimal($cents);
}

function payShiftTime(
    string $date,
    string $value
): int|false {
    $value = trim($value);

    if (preg_match(
        '/^\d{2}:\d{2}(?::\d{2})?$/',
        $value
    )) {
        $value = $date . ' ' . $value;
    }

    return strtotime($value);
}

// ==========================================
// RECALCULATE TOTALS
// ==========================================

function payRefreshTotals(
    PDO $pdo,
    int $recordId
): void {
    $stmt = $pdo->prepare(
        "SELECT
            COALESCE(
                SUM(
                    CASE
                        WHEN adjustment_type = 'Allowance'
                        THEN amount
                        ELSE 0
                    END
                ),
                0
            ) AS allowances,

            COALESCE(
                SUM(
                    CASE
                        WHEN adjustment_type = 'Deduction'
                        THEN amount
                        ELSE 0
                    END
                ),
                0
            ) AS deductions

         FROM payroll_adjustments
         WHERE payroll_record_id = ?"
    );

    $stmt->execute([$recordId]);

    $sum = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare(
        'SELECT basic_pay, paid_leave_pay, overtime_pay
         FROM payroll_records
         WHERE id = ?
         FOR UPDATE'
    );

    $stmt->execute([$recordId]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$r) {
        throw new RuntimeException(
            'Payroll record not found.'
        );
    }

    $base =
        payCents((string) $r['basic_pay']) +
        payCents((string) $r['paid_leave_pay']) +
        payCents((string) $r['overtime_pay']);

    $allowances = payCents(
        (string) $sum['allowances']
    );

    $deductions = payCents(
        (string) $sum['deductions']
    );

    $gross = $base + $allowances;
    $net = $gross - $deductions;

    if ($net < 0) {
        throw new RuntimeException(
            'Total deductions cannot exceed the employee’s gross pay.'
        );
    }

    $stmt = $pdo->prepare(
        'UPDATE payroll_records
         SET
            total_allowances = ?,
            total_deductions = ?,
            gross_pay = ?,
            net_pay = ?
         WHERE id = ?'
    );

    $stmt->execute([
        payDecimal($allowances),
        payDecimal($deductions),
        payDecimal($gross),
        payDecimal($net),
        $recordId
    ]);
}

// ==========================================
// PAYROLL CALCULATION
// ==========================================

function payCalculate(
    PDO $pdo,
    array $entries,
    string $startDate,
    string $endDate
): array {
    // Get approved leave requests.

    $leaveStmt = $pdo->prepare(
        "SELECT
            employee_id,
            id,
            start_date,
            end_date,
            is_paid,
            leave_type

         FROM leave_requests

         WHERE status = 'Approved'
           AND deleted_at IS NULL
           AND start_date <= ?
           AND end_date >= ?"
    );

    $leaveStmt->execute([
        $endDate,
        $startDate
    ]);

    $leavesByDay = [];

    foreach (
        $leaveStmt->fetchAll(PDO::FETCH_ASSOC)
        as $leave
    ) {
        $a = max(
            $startDate,
            $leave['start_date']
        );

        $b = min(
            $endDate,
            $leave['end_date']
        );

        for (
            $day = $a;
            $day <= $b;
            $day = date(
                'Y-m-d',
                strtotime($day . ' +1 day')
            )
        ) {
            $key =
                (int) $leave['employee_id'] .
                '|' . $day;

            $leavesByDay[$key][] = $leave;
        }
    }

    $grouped = [];
    $issues = [];
    $seen = [];

    $today = (
        new DateTimeImmutable(
            'today',
            new DateTimeZone('Asia/Manila')
        )
    )->format('Y-m-d');

    foreach ($entries as $e) {
        $id = (int) $e['id'];

        if (!isset($grouped[$id])) {
            $grouped[$id] = [
                'id' => $id,
                'code' => $e['employee_code'],
                'type' => $e['pay_type'],
                'rate' => (float) $e['basic_rate'],
                'hours' => (float) $e['standard_hours_per_day'],
                'multiplier' => $e['overtime_multiplier'],
                'regular' => 0,
                'paid' => 0,
                'unpaid' => 0,
                'absent' => 0,
                'ot' => 0
            ];
        }

        if ($e['shift_id'] === null) {
            continue;
        }

        $shiftId = (int) $e['shift_id'];
        $day = (string) $e['shift_date'];

        if (isset($seen[$shiftId])) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': duplicate shift / attendance / approved OT';

            continue;
        }

        $seen[$shiftId] = true;

        $key = $id . '|' . $day;
        $leaveSet = $leavesByDay[$key] ?? [];

        $inRaw = $e['time_in'];
        $outRaw = $e['time_out'];

        $hasIn = $inRaw !== null;
        $hasOut = $outRaw !== null;

        $confirmedAbsent =
            $e['absence_reason'] !== null;

        // Validate shift.

        $start = payShiftTime(
            $day,
            (string) $e['starts_at']
        );

        $end = payShiftTime(
            $day,
            (string) $e['ends_at']
        );

        if (
            $start === false ||
            $end === false
        ) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': invalid shift times';

            continue;
        }

        // Overnight time-only schedules.

        if (
            $end <= $start &&
            preg_match(
                '/^\d{2}:\d{2}/',
                (string) $e['ends_at']
            )
        ) {
            $end += 86400;
        }

        if (
            $end <= $start ||
            $end - $start > 86400
        ) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': invalid shift duration';

            continue;
        }

        if ($day >= $today) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': cutoff includes an unfinished/current shift';

            continue;
        }

        // Check leave conflicts.

        if (count($leaveSet) > 1) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': overlapping approved leave requests';

            continue;
        }

        if (
            $confirmedAbsent &&
            (
                $hasIn ||
                $hasOut ||
                count($leaveSet)
            )
        ) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': absence review conflicts with punches/leave';

            continue;
        }

        if (
            count($leaveSet) &&
            ($hasIn || $hasOut)
        ) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': approved leave conflicts with actual attendance';

            continue;
        }

        if ($hasIn xor $hasOut) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': incomplete Time In/Out';

            continue;
        }

        // Scheduled paid/unpaid leave minutes.
        // Provisional full-day calculation.

        $expected = min(
            (int) floor(
                ($end - $start) / 60
            ),
            (int) round(
                $grouped[$id]['hours'] * 60
            )
        );

        if (count($leaveSet)) {
            if ($leaveSet[0]['is_paid'] === null) {
                $issues[] =
                    $e['employee_code'] .
                    ' ' . $day .
                    ': leave pay classification missing';

                continue;
            }

            if (
                (int) $leaveSet[0]['is_paid'] === 1
            ) {
                $grouped[$id]['paid'] += $expected;
            } else {
                $grouped[$id]['unpaid'] += $expected;
            }

            continue;
        }

        if ($confirmedAbsent) {
            $grouped[$id]['absent'] += $expected;
            continue;
        }

        // Do not automatically mark absence.

        if (!$hasIn && !$hasOut) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': unverified absence (mark Absent or correct attendance)';

            continue;
        }

        // Validate actual attendance.

        $in = payShiftTime(
            $day,
            (string) $inRaw
        );

        $out = payShiftTime(
            $day,
            (string) $outRaw
        );

        if (
            $in === false ||
            $out === false ||
            $out <= $in
        ) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': invalid attendance times';

            continue;
        }

        if (
            $in < $start - 86400 ||
            $out > $end + 86400
        ) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': attendance out of expected range';

            continue;
        }

        // Actual regular minutes.

        $regularMinutes = max(
            0,
            (int) floor(
                (
                    min($out, $end) -
                    max($in, $start)
                ) / 60
            )
        );

        $grouped[$id]['regular'] +=
            $regularMinutes;

        // Prevent duplicate approved OT.

        if (
            (int) ($e['ot_count'] ?? 0) > 1
        ) {
            $issues[] =
                $e['employee_code'] .
                ' ' . $day .
                ': multiple approved overtime requests';

            continue;
        }

        // Approved and actually worked OT.

        if (
            $e['requested_minutes'] !== null
        ) {
            $actualOT = max(
                0,
                (int) floor(
                    (
                        $out -
                        max($end, $in)
                    ) / 60
                )
            );

            $requestedOT = max(
                0,
                min(
                    240,
                    (int) $e['requested_minutes']
                )
            );

            $grouped[$id]['ot'] += min(
                $actualOT,
                $requestedOT
            );
        }
    }

    // Block generation on validation issues.

    if ($issues) {
        throw new RuntimeException(
            'Payroll validation failed (' .
            count($issues) .
            ' issues). First: ' .
            $issues[0]
        );
    }

    // Calculate employee earnings.

    $result = [];

    foreach ($grouped as $g) {
        if (
            $g['hours'] <= 0 ||
            $g['rate'] <= 0 ||
            !in_array(
                $g['type'],
                ['Hourly', 'Daily'],
                true
            )
        ) {
            throw new RuntimeException(
                'Invalid Salary Settings for ' .
                $g['code']
            );
        }

        if (
            $g['ot'] > 0 &&
            (
                $g['multiplier'] === null ||
                (float) $g['multiplier'] < 1
            )
        ) {
            throw new RuntimeException(
                'Set an approved overtime multiplier for ' .
                $g['code']
            );
        }

        $hourly = $g['type'] === 'Daily'
            ? $g['rate'] / $g['hours']
            : $g['rate'];

        $basic = round(
            $hourly * $g['regular'] / 60,
            2
        );

        $leavePay = round(
            $hourly * $g['paid'] / 60,
            2
        );

        $otPay = round(
            $hourly *
            $g['ot'] / 60 *
            (float) ($g['multiplier'] ?? 1),
            2
        );

        $result[] = [
            'id' => $g['id'],
            'type' => $g['type'],
            'rate' => $g['rate'],
            'hours' => $g['hours'],
            'multiplier' => $g['multiplier'],
            'regular' => $g['regular'],
            'paid' => $g['paid'],
            'unpaid' => $g['unpaid'],
            'absent' => $g['absent'],
            'ot' => $g['ot'],
            'basic' => $basic,
            'leave_pay' => $leavePay,
            'ot_pay' => $otPay,
            'gross' => round(
                $basic + $leavePay + $otPay,
                2
            )
        ];
    }

    return $result;
}

// ==========================================
// POST HANDLERS
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $periodId = filter_var(
        $_POST['period_id'] ?? 0,
        FILTER_VALIDATE_INT
    );

    $periodId = $periodId === false
        ? 0
        : max(0, (int) $periodId);

    try {
        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh the page.'
            );
        }

        $action = (string) (
            $_POST['action'] ?? ''
        );

        $actor = (int) $user['id'];

        // ==================================
        // CREATE PAYROLL PERIOD
        // ==================================

        if ($action === 'create_period') {
            $label = trim(
                (string) ($_POST['period_name'] ?? '')
            );

            $start = (string) (
                $_POST['start_date'] ?? ''
            );

            $end = (string) (
                $_POST['end_date'] ?? ''
            );

            if (
                strlen($label) < 3 ||
                strlen($label) > 100
            ) {
                throw new RuntimeException(
                    'Period name must contain 3–100 characters.'
                );
            }

            if (
                !payDate($start) ||
                !payDate($end) ||
                $start > $end
            ) {
                throw new RuntimeException(
                    'Choose valid start and end dates.'
                );
            }

            $days = (int) (
                new DateTimeImmutable($start)
            )->diff(
                new DateTimeImmutable($end)
            )->days;

            if ($days > 30) {
                throw new RuntimeException(
                    'Payroll period is limited to 31 calendar days.'
                );
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT id
                 FROM payroll_periods
                 WHERE start_date <= ?
                   AND end_date >= ?
                 LIMIT 1
                 FOR UPDATE'
            );

            $stmt->execute([$end, $start]);

            if ($stmt->fetchColumn()) {
                throw new RuntimeException(
                    'This period overlaps an existing payroll cutoff.'
                );
            }

            $stmt = $pdo->prepare(
                'INSERT INTO payroll_periods
                 (
                    period_name,
                    start_date,
                    end_date,
                    status,
                    created_by
                 )
                 VALUES (?, ?, ?, ?, ?)'
            );

            $stmt->execute([
                $label,
                $start,
                $end,
                'Draft',
                $actor
            ]);

            $periodId = (int) $pdo->lastInsertId();

            payAudit(
                $pdo,
                $actor,
                'PAYROLL_PERIOD_CREATE',
                'Created payroll period #' .
                $periodId
            );

            $pdo->commit();

            payRedirect(
                'success',
                'Payroll period created. You can now generate its draft.',
                $periodId
            );
        }

        // ==================================
        // GENERATE DRAFT
        // ==================================

        if ($action === 'generate_draft') {
            if ($periodId < 1) {
                throw new RuntimeException(
                    'Select a valid payroll period.'
                );
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT *
                 FROM payroll_periods
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$periodId]);

            $period = $stmt->fetch(
                PDO::FETCH_ASSOC
            );

            if (
                !$period ||
                $period['status'] !== 'Draft'
            ) {
                throw new RuntimeException(
                    'Only an existing Draft period can be generated.'
                );
            }

            // Protect saved adjustments.

            $stmt = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM payroll_adjustments pa
                 JOIN payroll_records pr
                    ON pr.id = pa.payroll_record_id
                 WHERE pr.payroll_period_id = ?'
            );

            $stmt->execute([$periodId]);

            if (
                (int) $stmt->fetchColumn() !== 0
            ) {
                throw new RuntimeException(
                    'This draft has allowances/deductions. Remove them before recalculating so they are not lost.'
                );
            }

            // Verify Salary Settings.

            $stmt = $pdo->prepare(
                'SELECT e.employee_code
                 FROM employee_shifts sh

                 JOIN employees e
                    ON e.id = sh.employee_id

                 LEFT JOIN employee_pay_settings ps
                    ON ps.employee_id = e.id

                 WHERE sh.shift_date BETWEEN ? AND ?
                   AND e.deleted_at IS NULL
                   AND ps.employee_id IS NULL

                 LIMIT 1'
            );

            $stmt->execute([
                $period['start_date'],
                $period['end_date']
            ]);

            if ($stmt->fetchColumn()) {
                throw new RuntimeException(
                    'A scheduled employee has no Salary Settings. Configure the missing rate first.'
                );
            }

            // Get shifts, attendance,
            // absence reviews, and approved OT.

            $stmt = $pdo->prepare(
                "SELECT
                    e.id,
                    e.employee_code,

                    ps.pay_type,
                    ps.basic_rate,
                    ps.standard_hours_per_day,
                    ps.overtime_multiplier,

                    sh.id AS shift_id,
                    sh.shift_date,
                    sh.starts_at,
                    sh.ends_at,

                    ar.time_in,
                    ar.time_out,

                    ab.reason AS absence_reason,

                    ot.requested_minutes,
                    ot.ot_count

                 FROM employees e

                 JOIN employee_pay_settings ps
                    ON ps.employee_id = e.id

                 LEFT JOIN employee_shifts sh
                    ON sh.employee_id = e.id
                   AND sh.shift_date BETWEEN ? AND ?

                 LEFT JOIN attendance_records ar
                    ON ar.shift_id = sh.id

                 LEFT JOIN payroll_absence_reviews ab
                    ON ab.shift_id = sh.id

                 LEFT JOIN (
                    SELECT
                        employee_id,
                        requested_date,
                        MAX(requested_minutes)
                            AS requested_minutes,
                        COUNT(*) AS ot_count

                    FROM overtime_requests

                    WHERE status = 'Approved'
                      AND deleted_at IS NULL

                    GROUP BY
                        employee_id,
                        requested_date
                 ) ot
                    ON ot.employee_id = e.id
                   AND ot.requested_date = sh.shift_date

                 WHERE e.deleted_at IS NULL
                   AND e.hire_date <= ?

                 ORDER BY e.id, sh.shift_date"
            );

            $stmt->execute([
                $period['start_date'],
                $period['end_date'],
                $period['end_date']
            ]);

            $calculated = payCalculate(
                $pdo,
                $stmt->fetchAll(PDO::FETCH_ASSOC),
                $period['start_date'],
                $period['end_date']
            );

            if (!$calculated) {
                throw new RuntimeException(
                    'No employee with salary settings found for this period.'
                );
            }

            // Replace Draft rows.

            $stmt = $pdo->prepare(
                'DELETE FROM payroll_records
                 WHERE payroll_period_id = ?'
            );

            $stmt->execute([$periodId]);

            $insert = $pdo->prepare(
                'INSERT INTO payroll_records
                 (
                    payroll_period_id,
                    employee_id,
                    pay_type,
                    basic_rate,
                    standard_hours_per_day,
                    overtime_multiplier,
                    regular_minutes,
                    paid_leave_minutes,
                    absent_minutes,
                    unpaid_leave_minutes,
                    overtime_minutes,
                    basic_pay,
                    paid_leave_pay,
                    overtime_pay,
                    total_allowances,
                    total_deductions,
                    gross_pay,
                    net_pay,
                    calculated_at
                 )
                 VALUES
                 (
                    ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?, ?,
                    0, 0, ?, ?,
                    NOW()
                 )'
            );

            foreach ($calculated as $c) {
                $insert->execute([
                    $periodId,
                    $c['id'],
                    $c['type'],
                    $c['rate'],
                    $c['hours'],
                    $c['multiplier'],
                    $c['regular'],
                    $c['paid'],
                    $c['absent'],
                    $c['unpaid'],
                    $c['ot'],
                    $c['basic'],
                    $c['leave_pay'],
                    $c['ot_pay'],
                    $c['gross'],
                    $c['gross']
                ]);
            }

            payAudit(
                $pdo,
                $actor,
                'PAYROLL_DRAFT_GENERATE',
                'Calculated draft for period #' .
                $periodId .
                ' (' . count($calculated) .
                ' employees)'
            );

            $pdo->commit();

            payRedirect(
                'success',
                'Draft generated with validated paid leave and confirmed absences. Review break, premium and deduction policies before payout.',
                $periodId
            );
        }

        // ==================================
        // MARK / CLEAR ABSENT
        // ==================================

        if (
            $action === 'mark_absent' ||
            $action === 'clear_absent'
        ) {
            if ($periodId < 1) {
                throw new RuntimeException(
                    'Select a payroll period.'
                );
            }

            $shiftId = filter_var(
                $_POST['shift_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$shiftId || $shiftId < 1) {
                throw new RuntimeException(
                    'Invalid shift.'
                );
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT start_date, end_date, status
                 FROM payroll_periods
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$periodId]);

            $period = $stmt->fetch(
                PDO::FETCH_ASSOC
            );

            if (
                !$period ||
                $period['status'] !== 'Draft'
            ) {
                throw new RuntimeException(
                    'Only Draft payroll can be reviewed.'
                );
            }

            $stmt = $pdo->prepare(
                'SELECT
                    sh.id,
                    sh.employee_id,
                    sh.shift_date,
                    e.employee_code,
                    ar.time_in,
                    ar.time_out

                 FROM employee_shifts sh

                 JOIN employees e
                    ON e.id = sh.employee_id

                 LEFT JOIN attendance_records ar
                    ON ar.shift_id = sh.id

                 WHERE sh.id = ?
                   AND sh.shift_date BETWEEN ? AND ?

                 FOR UPDATE'
            );

            $stmt->execute([
                $shiftId,
                $period['start_date'],
                $period['end_date']
            ]);

            $shift = $stmt->fetch(
                PDO::FETCH_ASSOC
            );

            if (!$shift) {
                throw new RuntimeException(
                    'Shift not found in this cutoff.'
                );
            }

            if ($action === 'mark_absent') {
                $today = (
                    new DateTimeImmutable(
                        'today',
                        new DateTimeZone('Asia/Manila')
                    )
                )->format('Y-m-d');

                if ($shift['shift_date'] >= $today) {
                    throw new RuntimeException(
                        'Cannot mark a current/future shift as absent.'
                    );
                }

                if (
                    $shift['time_in'] !== null ||
                    $shift['time_out'] !== null
                ) {
                    throw new RuntimeException(
                        'Attendance punches exist. Correct them in Attendance instead.'
                    );
                }

                $stmt = $pdo->prepare(
                    "SELECT id
                     FROM leave_requests

                     WHERE employee_id = ?
                       AND status = 'Approved'
                       AND deleted_at IS NULL
                       AND start_date <= ?
                       AND end_date >= ?

                     LIMIT 1"
                );

                $stmt->execute([
                    $shift['employee_id'],
                    $shift['shift_date'],
                    $shift['shift_date']
                ]);

                if ($stmt->fetchColumn()) {
                    throw new RuntimeException(
                        'Approved leave already covers this day.'
                    );
                }

                $reason = trim(
                    (string) ($_POST['reason'] ?? '')
                );

                if (
                    strlen($reason) < 5 ||
                    strlen($reason) > 255
                ) {
                    throw new RuntimeException(
                        'Enter an absence review reason (5–255 characters).'
                    );
                }

                $stmt = $pdo->prepare(
                    'INSERT INTO payroll_absence_reviews
                     (
                        shift_id,
                        reason,
                        reviewed_by
                     )
                     VALUES (?, ?, ?)

                     ON DUPLICATE KEY UPDATE
                        reason = VALUES(reason),
                        reviewed_by = VALUES(reviewed_by),
                        reviewed_at = NOW()'
                );

                $stmt->execute([
                    $shiftId,
                    $reason,
                    $actor
                ]);

                $event = 'PAYROLL_ABSENCE_CONFIRM';

                $message =
                    'Absence confirmed. Recalculate the Draft to update payroll.';

            } else {
                $stmt = $pdo->prepare(
                    'DELETE FROM payroll_absence_reviews
                     WHERE shift_id = ?'
                );

                $stmt->execute([$shiftId]);

                $event = 'PAYROLL_ABSENCE_CLEAR';

                $message =
                    'Absence review cleared. Recalculate the Draft after correcting attendance or leave.';
            }

            payAudit(
                $pdo,
                $actor,
                $event,
                'Period #' . $periodId .
                ', shift #' . $shiftId .
                ', employee ' .
                $shift['employee_code']
            );

            $pdo->commit();

            payRedirect(
                'success',
                $message,
                $periodId
            );
        }

        // ==================================
        // ALLOWANCES AND DEDUCTIONS
        // ==================================

        if (
            $action === 'add_adjustment' ||
            $action === 'delete_adjustment'
        ) {
            if ($periodId < 1) {
                throw new RuntimeException(
                    'Select a payroll period first.'
                );
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT id, status
                 FROM payroll_periods
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$periodId]);

            $period = $stmt->fetch(
                PDO::FETCH_ASSOC
            );

            if (
                !$period ||
                $period['status'] !== 'Draft'
            ) {
                throw new RuntimeException(
                    'Only Draft payroll periods can be edited.'
                );
            }

            // ADD ADJUSTMENT

            if ($action === 'add_adjustment') {
                $recordId = filter_var(
                    $_POST['record_id'] ?? 0,
                    FILTER_VALIDATE_INT
                );

                if (!$recordId || $recordId < 1) {
                    throw new RuntimeException(
                        'Choose a valid employee payroll row.'
                    );
                }

                $stmt = $pdo->prepare(
                    'SELECT id, employee_id
                     FROM payroll_records
                     WHERE id = ?
                       AND payroll_period_id = ?
                     FOR UPDATE'
                );

                $stmt->execute([
                    $recordId,
                    $periodId
                ]);

                $record = $stmt->fetch(
                    PDO::FETCH_ASSOC
                );

                if (!$record) {
                    throw new RuntimeException(
                        'Payroll record not found in the selected period.'
                    );
                }

                $type = (string) (
                    $_POST['adjustment_type'] ?? ''
                );

                $name = trim(
                    (string) (
                        $_POST['adjustment_name'] ?? ''
                    )
                );

                $remarks = trim(
                    (string) (
                        $_POST['remarks'] ?? ''
                    )
                );

                $amount = payPositiveAmount(
                    (string) (
                        $_POST['amount'] ?? ''
                    )
                );

                if (!in_array(
                    $type,
                    ['Allowance', 'Deduction'],
                    true
                )) {
                    throw new RuntimeException(
                        'Select Allowance or Deduction.'
                    );
                }

                if (
                    strlen($name) < 2 ||
                    strlen($name) > 150
                ) {
                    throw new RuntimeException(
                        'Enter a valid adjustment name (2–150 characters).'
                    );
                }

                if (strlen($remarks) > 255) {
                    throw new RuntimeException(
                        'Remarks cannot exceed 255 characters.'
                    );
                }

                $stmt = $pdo->prepare(
                    'INSERT INTO payroll_adjustments
                     (
                        payroll_record_id,
                        adjustment_type,
                        adjustment_name,
                        amount,
                        remarks,
                        created_by
                     )
                     VALUES (?, ?, ?, ?, ?, ?)'
                );

                $stmt->execute([
                    $recordId,
                    $type,
                    $name,
                    $amount,
                    $remarks !== ''
                        ? $remarks
                        : null,
                    $actor
                ]);

                payRefreshTotals(
                    $pdo,
                    (int) $recordId
                );

                payAudit(
                    $pdo,
                    $actor,
                    'PAYROLL_ADJUSTMENT_ADD',
                    'Period #' . $periodId .
                    ', employee #' .
                    $record['employee_id'] .
                    ': ' . $type .
                    ' ' . $name .
                    ' (' . $amount . ')'
                );

                $message =
                    $type .
                    ' saved. Draft gross and net pay were recalculated.';

            // DELETE ADJUSTMENT

            } else {
                $adjustmentId = filter_var(
                    $_POST['adjustment_id'] ?? 0,
                    FILTER_VALIDATE_INT
                );

                if (
                    !$adjustmentId ||
                    $adjustmentId < 1
                ) {
                    throw new RuntimeException(
                        'Invalid adjustment.'
                    );
                }

                $stmt = $pdo->prepare(
                    'SELECT
                        pa.id,
                        pa.payroll_record_id,
                        pa.adjustment_type,
                        pa.adjustment_name,
                        pa.amount,
                        pr.employee_id

                     FROM payroll_adjustments pa

                     JOIN payroll_records pr
                        ON pr.id = pa.payroll_record_id

                     WHERE pa.id = ?
                       AND pr.payroll_period_id = ?

                     FOR UPDATE'
                );

                $stmt->execute([
                    $adjustmentId,
                    $periodId
                ]);

                $adjustment = $stmt->fetch(
                    PDO::FETCH_ASSOC
                );

                if (!$adjustment) {
                    throw new RuntimeException(
                        'Adjustment not found in this payroll period.'
                    );
                }

                $stmt = $pdo->prepare(
                    'DELETE FROM payroll_adjustments
                     WHERE id = ?'
                );

                $stmt->execute([
                    $adjustmentId
                ]);

                payRefreshTotals(
                    $pdo,
                    (int) $adjustment['payroll_record_id']
                );

                payAudit(
                    $pdo,
                    $actor,
                    'PAYROLL_ADJUSTMENT_DELETE',
                    'Period #' . $periodId .
                    ', employee #' .
                    $adjustment['employee_id'] .
                    ': removed ' .
                    $adjustment['adjustment_type'] .
                    ' ' .
                    $adjustment['adjustment_name'] .
                    ' (' .
                    $adjustment['amount'] .
                    ')'
                );

                $message =
                    'Adjustment removed. Draft pay totals were recalculated.';
            }

            $pdo->commit();

            payRedirect(
                'success',
                $message,
                $periodId
            );
        }

        throw new RuntimeException(
            'Unknown payroll action.'
        );

    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        payRedirect(
            'error',
            $e->getMessage(),
            $periodId
        );

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Payroll module: ' .
            $e->getMessage()
        );

        payRedirect(
            'error',
            'Unable to save. Check the payroll database and attendance/overtime table fields.',
            $periodId
        );
    }
}

// ==========================================
// LOAD PAGE DATA
// ==========================================

$flash = $_SESSION['payroll_flash'] ?? null;
unset($_SESSION['payroll_flash']);

try {
    $periods = $pdo->query(
        'SELECT
            pp.*,
            COUNT(pr.id) AS employee_count,

            COALESCE(
                SUM(pr.gross_pay),
                0
            ) AS gross_total,

            COALESCE(
                SUM(pr.net_pay),
                0
            ) AS net_total,

            COALESCE(
                SUM(pr.total_allowances),
                0
            ) AS allowances_total,

            COALESCE(
                SUM(pr.total_deductions),
                0
            ) AS deductions_total

         FROM payroll_periods pp

         LEFT JOIN payroll_records pr
            ON pr.payroll_period_id = pp.id

         GROUP BY
            pp.id,
            pp.period_name,
            pp.start_date,
            pp.end_date,
            pp.status,
            pp.created_by,
            pp.created_at,
            pp.updated_at

         ORDER BY
            pp.start_date DESC,
            pp.id DESC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $chosenId = filter_var(
        $_GET['period_id'] ?? 0,
        FILTER_VALIDATE_INT
    );

    $chosenId = $chosenId === false
        ? 0
        : (int) $chosenId;

    if (!$chosenId && $periods) {
        $chosenId = (int) $periods[0]['id'];
    }

    $selected = null;

    foreach ($periods as $p) {
        if ((int) $p['id'] === $chosenId) {
            $selected = $p;
            break;
        }
    }

    $records = [];
    $adjustments = [];
    $reviewItems = [];

    if ($selected) {
        // Payroll records.

        $stmt = $pdo->prepare(
            'SELECT
                pr.*,
                e.employee_code,
                e.full_name,
                d.department_name

             FROM payroll_records pr

             JOIN employees e
                ON e.id = pr.employee_id

             LEFT JOIN departments d
                ON d.id = e.department_id

             WHERE pr.payroll_period_id = ?

             ORDER BY e.full_name'
        );

        $stmt->execute([$chosenId]);

        $records = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );

        // Adjustments.

        $stmt = $pdo->prepare(
            'SELECT
                pa.*,
                e.full_name,
                e.employee_code

             FROM payroll_adjustments pa

             JOIN payroll_records pr
                ON pr.id = pa.payroll_record_id

             JOIN employees e
                ON e.id = pr.employee_id

             WHERE pr.payroll_period_id = ?

             ORDER BY
                e.full_name,
                pa.id DESC'
        );

        $stmt->execute([$chosenId]);

        $adjustments = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );

        // Get shifts needing review.

        $stmt = $pdo->prepare(
            'SELECT
                sh.id AS shift_id,
                sh.employee_id,
                sh.shift_date,
                e.full_name,
                e.employee_code,
                ar.time_in,
                ar.time_out,
                ab.reason AS absence_reason

             FROM employee_shifts sh

             JOIN employees e
                ON e.id = sh.employee_id

             LEFT JOIN attendance_records ar
                ON ar.shift_id = sh.id

             LEFT JOIN payroll_absence_reviews ab
                ON ab.shift_id = sh.id

             WHERE sh.shift_date BETWEEN ? AND ?
               AND e.deleted_at IS NULL

             ORDER BY
                sh.shift_date,
                e.full_name'
        );

        $stmt->execute([
            $selected['start_date'],
            $selected['end_date']
        ]);

        $reviewShifts = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );

        // Approved leave for validation.

        $stmt = $pdo->prepare(
            "SELECT
                employee_id,
                start_date,
                end_date,
                is_paid

             FROM leave_requests

             WHERE status = 'Approved'
               AND deleted_at IS NULL
               AND start_date <= ?
               AND end_date >= ?"
        );

        $stmt->execute([
            $selected['end_date'],
            $selected['start_date']
        ]);

        $reviewLeaves = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );

        $today = (
            new DateTimeImmutable(
                'today',
                new DateTimeZone('Asia/Manila')
            )
        )->format('Y-m-d');

        foreach ($reviewShifts as $shift) {
            $leaveCount = 0;
            $leavePaid = false;

            foreach ($reviewLeaves as $leave) {
                if (
                    (int) $leave['employee_id'] ===
                        (int) $shift['employee_id'] &&
                    $leave['start_date'] <=
                        $shift['shift_date'] &&
                    $leave['end_date'] >=
                        $shift['shift_date']
                ) {
                    $leaveCount++;

                    $leavePaid =
                        (int) $leave['is_paid'] === 1;
                }
            }

            $hasIn =
                $shift['time_in'] !== null;

            $hasOut =
                $shift['time_out'] !== null;

            $reviewed =
                $shift['absence_reason'] !== null;

            $status = 'Completed';

            if (
                $leaveCount > 1 ||
                (
                    $leaveCount &&
                    ($hasIn || $hasOut)
                ) ||
                (
                    $reviewed &&
                    (
                        $hasIn ||
                        $hasOut ||
                        $leaveCount
                    )
                )
            ) {
                $status =
                    'Conflict — correct records';

            } elseif ($hasIn xor $hasOut) {
                $status = 'Incomplete punch';

            } elseif ($leaveCount) {
                $status = $leavePaid
                    ? 'Approved paid leave'
                    : 'Approved unpaid leave';

            } elseif ($reviewed) {
                $status = 'Confirmed absent';

            } elseif (!$hasIn && !$hasOut) {
                $status =
                    $shift['shift_date'] >= $today
                        ? 'Shift not finished'
                        : 'Unverified absence';
            }

            if ($status !== 'Completed') {
                $shift['review_status'] = $status;

                $reviewItems[] = $shift;
            }
        }
    }

} catch (Throwable $e) {
    error_log(
        'Payroll data load: ' .
        $e->getMessage()
    );

    http_response_code(500);

    exit(
        'Unable to load payroll. Confirm that the payroll tables and absence-review migration exist.'
    );
}

$roleLabel = ucwords(
    str_replace('_', ' ', $role)
);
?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<title>Payroll | McDonald's San Pedro Bayan</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.pay-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin: 25px 0 18px;
}

.pay-heading h1 {
    margin: 0 0 6px;
    font-size: 30px;
}

.pay-muted {
    color: #718077;
    font-size: 14px;
    line-height: 1.55;
}

.pay-button {
    border: 0;
    border-radius: 10px;
    background: #718b75;
    color: #fff;
    padding: 11px 16px;
    font: inherit;
    font-weight: 700;
    cursor: pointer;
}

.pay-button:hover {
    background: #526d57;
}

.pay-button.secondary {
    background: #e9f0e9;
    color: #526d57;
}

.pay-button.danger {
    background: #fff0f0;
    color: #9d3b3b;
    border: 1px solid #efcaca;
}

.pay-cards {
    display: grid;
    grid-template-columns:
        repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin: 15px 0;
}

.pay-cards strong {
    display: block;
    font-size: 25px;
    color: #526d57;
    margin-top: 7px;
}

.pay-section {
    margin-bottom: 18px;
}

.pay-section h2 {
    margin: 0 0 14px;
}

.pay-table-scroll {
    overflow: auto;
}

.pay-table {
    border-collapse: collapse;
    width: 100%;
    min-width: 850px;
}

.pay-table th,
.pay-table td {
    padding: 12px 10px;
    text-align: left;
    border-bottom: 1px solid #e3e9e1;
    font-size: 14px;
    vertical-align: middle;
}

.pay-table th {
    color: #718077;
}

.pay-table small {
    display: block;
    color: #718077;
    margin-top: 5px;
}

.pay-note {
    background: #f4f7f4;
    border: 1px solid #e3e9e1;
    padding: 13px 16px;
    border-radius: 10px;
    color: #526d57;
    line-height: 1.6;
    font-size: 14px;
    margin-bottom: 15px;
}

.pay-alert {
    padding: 12px 16px;
    border-radius: 10px;
    margin: 15px 0;
}

.pay-alert.success {
    background: #e4f0e5;
    color: #2f663d;
}

.pay-alert.error {
    background: #fae6e6;
    color: #943e3e;
}

.pay-status {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 30px;
    background: #f4ede0;
    color: #776039;
    font-size: 12px;
    font-weight: 700;
}

.pay-actions {
    display: flex;
    gap: 12px;
    align-items: center;
    flex-wrap: wrap;
    margin: 15px 0;
}

.pay-dialog {
    border: 1px solid #e3e9e1;
    border-radius: 17px;
    background: #fff;
    padding: 24px;
    width: min(520px, 94vw);
    max-height: 90vh;
    overflow: auto;
    color: #26332a;
}

.pay-dialog::backdrop {
    background: rgba(15, 25, 18, .55);
}

.pay-dialog h2 {
    margin: 0 0 8px;
}

.pay-form-grid {
    display: grid;
    grid-template-columns:
        repeat(2, minmax(0, 1fr));
    gap: 14px;
    margin-top: 17px;
}

.pay-form-grid .full {
    grid-column: 1 / -1;
}

.pay-form-grid label {
    display: block;
    font-weight: 600;
    font-size: 14px;
    margin-bottom: 5px;
}

.pay-form-grid input,
.pay-form-grid select,
.pay-form-grid textarea {
    border: 1px solid #e3e9e1;
    border-radius: 9px;
    padding: 11px;
    width: 100%;
    font: inherit;
    background: #fff;
}

.pay-dialog-buttons {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 22px;
    flex-wrap: wrap;
}

.pay-adjustment-table {
    min-width: 680px;
}

.pay-tag {
    font-size: 12px;
    padding: 5px 9px;
    border-radius: 20px;
    background: #e5f2e7;
    color: #386444;
    font-weight: 700;
}

.pay-tag.deduction {
    background: #faebeb;
    color: #984444;
}

.pay-amount.minus {
    color: #ae4545;
}

.pay-amount.plus {
    color: #356c43;
}

.pay-review {
    border-radius: 10px;
    border: 1px solid #e3e9e1;
    background: #f7faf7;
    padding: 12px;
    margin-top: 14px;
    line-height: 1.9;
}

@media (max-width: 720px) {
    .pay-cards {
        grid-template-columns: 1fr;
    }

    .pay-form-grid {
        grid-template-columns: 1fr;
    }

    .pay-form-grid .full {
        grid-column: 1;
    }
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <!-- SHARED SIDEBAR -->
    <?php
    $sharedSidebar =
        __DIR__ . '/../includes/sidebar.php';

    if (is_file($sharedSidebar)) {
        require $sharedSidebar;
    } else {
        echo '<aside class="sidebar">';
        echo '<div class="sidebar-brand">HR &amp; Payroll</div>';
        echo '<a class="sidebar-item" href="../dashboard.php">Dashboard</a>';
        echo '<a class="sidebar-item" href="pay_settings.php">Salary Settings</a>';
        echo '<a class="sidebar-item active" href="payroll.php">Payroll</a>';
        echo '</aside>';
    }
    ?>

    <main class="dashboard-main">

        <header class="topbar">
            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>
        </header>

        <div class="pay-heading">
            <div>
                <h1>Payroll Management</h1>
                <p class="pay-muted">
                    Payroll periods, attendance-based drafts,
                    allowances and deductions.
                </p>
            </div>

            <button
                class="pay-button"
                type="button"
                id="newPeriod"
            >
                + New Payroll Period
            </button>
        </div>

        <?php if ($flash): ?>
            <div class="pay-alert <?= escape($flash['kind']) ?>">
                <?= escape($flash['message']) ?>
            </div>
        <?php endif; ?>

        <div class="pay-note">
            <strong>Preliminary payroll only.</strong>

            Regular pay uses completed attendance.
            Approved full-day paid leave is paid for
            scheduled shifts, while approved unpaid leave
            and confirmed absences earn no pay.

            Overtime requires approved, actually worked minutes.

            Unpaid breaks, holiday/rest-day premiums,
            night differential and statutory contributions
            are NOT computed yet.

            <strong>Do not use this as a final payslip.</strong>
        </div>

        <!-- SUMMARY CARDS -->
        <div class="pay-cards">

            <div class="dashboard-card">
                <span class="pay-muted">
                    Payroll Periods
                </span>
                <strong><?= count($periods) ?></strong>
            </div>

            <div class="dashboard-card">
                <span class="pay-muted">
                    Employees in Period
                </span>
                <strong>
                    <?= $selected
                        ? (int) $selected['employee_count']
                        : 0 ?>
                </strong>
            </div>

            <div class="dashboard-card">
                <span class="pay-muted">
                    Preliminary Net
                </span>
                <strong>
                    <?= payPeso(
                        $selected['net_total'] ?? 0
                    ) ?>
                </strong>
            </div>

        </div>

        <!-- PAYROLL PERIODS -->
        <section class="dashboard-card pay-section">

            <h2>Payroll Periods</h2>

            <?php if (!$periods): ?>

                <p class="pay-muted">
                    No payroll cutoff yet.
                    Click New Payroll Period.
                </p>

            <?php else: ?>

                <div class="pay-table-scroll">

                    <table class="pay-table">

                        <thead>
                            <tr>
                                <th>Period</th>
                                <th>Dates</th>
                                <th>Status</th>
                                <th>Employees</th>
                                <th>Gross</th>
                                <th>Net</th>
                                <th>View</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($periods as $p): ?>
                            <tr>
                                <td>
                                    <strong>
                                        <?= escape($p['period_name']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= escape($p['start_date']) ?>
                                    to
                                    <?= escape($p['end_date']) ?>
                                </td>

                                <td>
                                    <span class="pay-status">
                                        <?= escape($p['status']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= (int) $p['employee_count'] ?>
                                </td>

                                <td>
                                    <?= payPeso($p['gross_total']) ?>
                                </td>

                                <td>
                                    <?= payPeso($p['net_total']) ?>
                                </td>

                                <td>
                                    <a href="payroll.php?period_id=<?= (int) $p['id'] ?>">
                                        View
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        </tbody>
                    </table>
                </div>

            <?php endif; ?>

        </section>

        <!-- SELECTED PAYROLL -->
        <?php if ($selected): ?>

            <section class="dashboard-card pay-section">

                <h2>
                    <?= escape($selected['period_name']) ?>

                    <span class="pay-status">
                        <?= escape($selected['status']) ?>
                    </span>
                </h2>

                <p class="pay-muted">
                    <?= escape($selected['start_date']) ?>
                    to
                    <?= escape($selected['end_date']) ?>
                </p>

                <?php if ($selected['status'] === 'Draft'): ?>

                    <div class="pay-actions">

                        <button
                            class="pay-button"
                            type="button"
                            id="showDraftConfirm"
                        >
                            Generate / Recalculate Draft
                        </button>

                        <a href="pay_settings.php">
                            Manage Salary Settings
                        </a>

                    </div>

                <?php endif; ?>

                <!-- FINANCIAL SUMMARY -->
                <div class="pay-cards">

                    <div class="dashboard-card">
                        <span class="pay-muted">
                            Total Allowances
                        </span>
                        <strong>
                            <?= payPeso(
                                $selected['allowances_total']
                            ) ?>
                        </strong>
                    </div>

                    <div class="dashboard-card">
                        <span class="pay-muted">
                            Total Deductions
                        </span>
                        <strong>
                            <?= payPeso(
                                $selected['deductions_total']
                            ) ?>
                        </strong>
                    </div>

                    <div class="dashboard-card">
                        <span class="pay-muted">
                            Preliminary Net Pay
                        </span>
                        <strong>
                            <?= payPeso(
                                $selected['net_total']
                            ) ?>
                        </strong>
                    </div>

                </div>

                <!-- EMPLOYEE PAYROLL TABLE -->
                <?php if (!$records): ?>

                    <p class="pay-muted">
                        No payroll rows yet.
                        Generate a Draft before adding adjustments.
                    </p>

                <?php else: ?>

                    <div class="pay-table-scroll">

                        <table class="pay-table">

                            <thead>
                                <tr>
                                    <th>Employee</th>
                                    <th>Regular</th>
                                    <th>Paid Leave</th>
                                    <th>Unpaid Leave</th>
                                    <th>Absent</th>
                                    <th>Approved OT</th>
                                    <th>Basic Pay</th>
                                    <th>Leave Pay</th>
                                    <th>OT Pay</th>
                                    <th>Allowances</th>
                                    <th>Deductions</th>
                                    <th>Gross</th>
                                    <th>Draft Net</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php foreach ($records as $r): ?>

                                <tr>

                                    <td>
                                        <strong>
                                            <?= escape($r['full_name']) ?>
                                        </strong>

                                        <small>
                                            <?= escape($r['employee_code']) ?>
                                            ·
                                            <?= escape(
                                                $r['department_name'] ?? ''
                                            ) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <?= payHours($r['regular_minutes']) ?>
                                    </td>

                                    <td>
                                        <?= payHours($r['paid_leave_minutes']) ?>
                                    </td>

                                    <td>
                                        <?= payHours($r['unpaid_leave_minutes']) ?>
                                    </td>

                                    <td>
                                        <?= payHours($r['absent_minutes']) ?>
                                    </td>

                                    <td>
                                        <?= payHours($r['overtime_minutes']) ?>
                                    </td>

                                    <td>
                                        <?= payPeso($r['basic_pay']) ?>
                                    </td>

                                    <td>
                                        <?= payPeso($r['paid_leave_pay']) ?>
                                    </td>

                                    <td>
                                        <?= payPeso($r['overtime_pay']) ?>
                                    </td>

                                    <td>
                                        <?= payPeso($r['total_allowances']) ?>
                                    </td>

                                    <td>
                                        <?= payPeso($r['total_deductions']) ?>
                                    </td>

                                    <td>
                                        <?= payPeso($r['gross_pay']) ?>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= payPeso($r['net_pay']) ?>
                                        </strong>
                                    </td>

                                    <td>

                                        <?php if (
                                            $selected['status'] === 'Draft'
                                        ): ?>

                                            <button
                                                type="button"
                                                class="pay-button"
                                                data-add-adjustment
                                                data-record="<?= (int) $r['id'] ?>"
                                                data-employee="<?= escape(
                                                    $r['full_name']
                                                ) ?>"
                                            >
                                                + Adjustment
                                            </button>

                                        <?php else: ?>
                                            —
                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

            </section>

            <!-- ATTENDANCE AND LEAVE REVIEW -->
            <section
                class="dashboard-card pay-section"
                id="attendanceReview"
            >

                <h2>Attendance &amp; Leave Validation</h2>

                <p class="pay-muted">
                    Missing attendance is not automatically
                    considered an absence.

                    HR must confirm the absence or correct
                    the Attendance/Leave record first.
                </p>

                <?php if (!$reviewItems): ?>

                    <p class="pay-muted">
                        No attendance exceptions or leave entries
                        for this cutoff.
                    </p>

                <?php else: ?>

                    <div class="pay-table-scroll">

                        <table class="pay-table">

                            <thead>
                                <tr>
                                    <th>Employee</th>
                                    <th>Shift Date</th>
                                    <th>Review Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php foreach ($reviewItems as $v): ?>

                                <tr>

                                    <td>
                                        <strong>
                                            <?= escape($v['full_name']) ?>
                                        </strong>

                                        <small>
                                            <?= escape(
                                                $v['employee_code']
                                            ) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <?= escape($v['shift_date']) ?>
                                    </td>

                                    <td>
                                        <?= escape($v['review_status']) ?>
                                    </td>

                                    <td>

                                        <?php if (
                                            $selected['status'] === 'Draft' &&
                                            $v['review_status'] ===
                                                'Unverified absence'
                                        ): ?>

                                            <button
                                                class="pay-button"
                                                type="button"
                                                data-mark-absence
                                                data-shift="<?= (int) $v['shift_id'] ?>"
                                                data-name="<?= escape(
                                                    $v['full_name']
                                                ) ?>"
                                                data-date="<?= escape(
                                                    $v['shift_date']
                                                ) ?>"
                                            >
                                                Mark Absent
                                            </button>

                                        <?php elseif (
                                            $selected['status'] === 'Draft' &&
                                            $v['absence_reason'] !== null
                                        ): ?>

                                            <form
                                                method="POST"
                                                action="payroll.php"
                                            >
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= escape(csrf_token()) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="clear_absent"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="period_id"
                                                    value="<?= (int) $selected['id'] ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="shift_id"
                                                    value="<?= (int) $v['shift_id'] ?>"
                                                >

                                                <button
                                                    class="pay-button secondary"
                                                    type="submit"
                                                >
                                                    Clear Review
                                                </button>
                                            </form>

                                        <?php else: ?>
                                            —
                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

            </section>

            <!-- ADJUSTMENT HISTORY -->
            <section class="dashboard-card pay-section">

                <h2>Allowances &amp; Deductions</h2>

                <?php if (!$adjustments): ?>

                    <p class="pay-muted">
                        No adjustments for this period.
                    </p>

                <?php else: ?>

                    <div class="pay-table-scroll">

                        <table class="pay-table pay-adjustment-table">

                            <thead>
                                <tr>
                                    <th>Employee</th>
                                    <th>Type</th>
                                    <th>Adjustment</th>
                                    <th>Amount</th>
                                    <th>Remarks</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php foreach ($adjustments as $a): ?>

                                <tr>

                                    <td>
                                        <strong>
                                            <?= escape($a['full_name']) ?>
                                        </strong>

                                        <small>
                                            <?= escape($a['employee_code']) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <span
                                            class="pay-tag <?= $a['adjustment_type'] === 'Deduction'
                                                ? 'deduction'
                                                : '' ?>"
                                        >
                                            <?= escape(
                                                $a['adjustment_type']
                                            ) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= escape($a['adjustment_name']) ?>
                                    </td>

                                    <td
                                        class="pay-amount <?= $a['adjustment_type'] === 'Deduction'
                                            ? 'minus'
                                            : 'plus' ?>"
                                    >
                                        <?= $a['adjustment_type'] === 'Deduction'
                                            ? '−'
                                            : '+' ?>

                                        <?= payPeso($a['amount']) ?>
                                    </td>

                                    <td>
                                        <?= escape($a['remarks'] ?? '—') ?>
                                    </td>

                                    <td>

                                        <?php if (
                                            $selected['status'] === 'Draft'
                                        ): ?>

                                            <button
                                                type="button"
                                                class="pay-button danger"
                                                data-delete-adjustment
                                                data-id="<?= (int) $a['id'] ?>"
                                                data-title="<?= escape(
                                                    $a['adjustment_name']
                                                ) ?>"
                                                data-employee="<?= escape(
                                                    $a['full_name']
                                                ) ?>"
                                            >
                                                Remove
                                            </button>

                                        <?php else: ?>
                                            —
                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>
                        </table>
                    </div>

                <?php endif; ?>

            </section>

        <?php endif; ?>

    </main>

</div>

<!-- =====================================
     CUSTOM ABSENCE CONFIRMATION
===================================== -->

<dialog
    class="pay-dialog"
    id="absenceDialog"
>

    <h2>Confirm Absent Day</h2>

    <p
        class="pay-muted"
        id="absenceEmployee"
    ></p>

    <p class="pay-note">
        Confirm only after checking the employee's
        attendance.

        This day will have zero earnings unless
        approved paid leave is recorded instead.

        The decision is audit-logged.
    </p>

    <form
        method="POST"
        action="payroll.php"
        id="absenceForm"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="mark_absent"
        >

        <input
            type="hidden"
            name="period_id"
            value="<?= $selected
                ? (int) $selected['id']
                : 0 ?>"
        >

        <input
            type="hidden"
            name="shift_id"
            id="absenceShiftId"
        >

        <div class="pay-form-grid">

            <div class="full">

                <label for="absenceReason">
                    Reason / Attendance Review Note
                </label>

                <textarea
                    id="absenceReason"
                    name="reason"
                    maxlength="255"
                    minlength="5"
                    required
                    rows="3"
                    placeholder="e.g. HR checked attendance, employee did not report for scheduled shift"
                ></textarea>

            </div>

        </div>

        <div class="pay-dialog-buttons">

            <button
                type="button"
                class="pay-button secondary"
                data-close="absenceDialog"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="pay-button"
            >
                Confirm Absent
            </button>

        </div>

    </form>

</dialog>

<!-- =====================================
     CREATE PAYROLL PERIOD
===================================== -->

<dialog
    class="pay-dialog"
    id="periodDialog"
>

    <h2>New Payroll Period</h2>

    <p class="pay-muted">
        Choose up to 31 days with no overlapping cutoff.
    </p>

    <form
        action="payroll.php"
        method="POST"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="create_period"
        >

        <div class="pay-form-grid">

            <div class="full">

                <label for="periodName">
                    Period Name
                </label>

                <input
                    id="periodName"
                    name="period_name"
                    maxlength="100"
                    placeholder="e.g. November 1–15, 2026"
                    required
                >

            </div>

            <div>

                <label for="startDate">
                    Start Date
                </label>

                <input
                    type="date"
                    id="startDate"
                    name="start_date"
                    required
                >

            </div>

            <div>

                <label for="endDate">
                    End Date
                </label>

                <input
                    type="date"
                    id="endDate"
                    name="end_date"
                    required
                >

            </div>

        </div>

        <div class="pay-dialog-buttons">

            <button
                type="button"
                class="pay-button secondary"
                data-close="periodDialog"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="pay-button"
            >
                Create Period
            </button>

        </div>

    </form>

</dialog>

<!-- =====================================
     GENERATE DRAFT CONFIRMATION
===================================== -->

<dialog
    class="pay-dialog"
    id="draftDialog"
>

    <h2>Generate Payroll Draft?</h2>

    <p class="pay-muted">
        This recalculates preliminary payroll using
        completed attendance, approved leave,
        confirmed absences and verified overtime.

        Existing draft rows will be replaced.

        Any saved adjustments must first be removed.

        This does not mark salaries as paid.
    </p>

    <form
        method="POST"
        action="payroll.php"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="generate_draft"
        >

        <input
            type="hidden"
            name="period_id"
            value="<?= $selected
                ? (int) $selected['id']
                : 0 ?>"
        >

        <div class="pay-dialog-buttons">

            <button
                type="button"
                class="pay-button secondary"
                data-close="draftDialog"
            >
                Cancel
            </button>

            <button
                class="pay-button"
                type="submit"
            >
                Generate Draft
            </button>

        </div>

    </form>

</dialog>

<!-- =====================================
     ADD ALLOWANCE / DEDUCTION
===================================== -->

<dialog
    class="pay-dialog"
    id="adjustDialog"
>

    <h2>Add Allowance / Deduction</h2>

    <p
        class="pay-muted"
        id="adjustEmployee"
    ></p>

    <form
        method="POST"
        action="payroll.php"
        id="adjustForm"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="add_adjustment"
        >

        <input
            type="hidden"
            name="period_id"
            value="<?= $selected
                ? (int) $selected['id']
                : 0 ?>"
        >

        <input
            type="hidden"
            name="record_id"
            id="adjustRecordId"
        >

        <div class="pay-form-grid">

            <div>

                <label for="adjustType">
                    Type
                </label>

                <select
                    id="adjustType"
                    name="adjustment_type"
                    required
                >
                    <option value="Allowance">
                        Allowance (+)
                    </option>

                    <option value="Deduction">
                        Deduction (−)
                    </option>
                </select>

            </div>

            <div>

                <label for="adjustAmount">
                    Amount (₱)
                </label>

                <input
                    id="adjustAmount"
                    name="amount"
                    type="number"
                    min="0.01"
                    max="999999999.99"
                    step="0.01"
                    placeholder="e.g. 250.00"
                    required
                >

            </div>

            <div class="full">

                <label for="adjustName">
                    Adjustment Name
                </label>

                <input
                    id="adjustName"
                    name="adjustment_name"
                    maxlength="150"
                    placeholder="e.g. Transport allowance"
                    required
                >

            </div>

            <div class="full">

                <label for="adjustRemarks">
                    Remarks (optional)
                </label>

                <textarea
                    id="adjustRemarks"
                    name="remarks"
                    maxlength="255"
                    rows="3"
                    placeholder="Reason or reference"
                ></textarea>

            </div>

        </div>

        <p class="pay-muted">
            Use only verified adjustments.
            Government contributions require separate
            computation rules.
        </p>

        <div class="pay-dialog-buttons">

            <button
                type="button"
                class="pay-button secondary"
                data-close="adjustDialog"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="pay-button"
            >
                Review Adjustment
            </button>

        </div>

    </form>

</dialog>

<!-- =====================================
     CUSTOM ADJUSTMENT CONFIRMATION
===================================== -->

<dialog
    class="pay-dialog"
    id="adjustConfirm"
>

    <h2>Confirm Payroll Adjustment</h2>

    <p class="pay-muted">
        Review this change before it is saved.
    </p>

    <div class="pay-review">

        <div>
            <strong>Employee:</strong>
            <span id="reviewEmployee"></span>
        </div>

        <div>
            <strong>Type:</strong>
            <span id="reviewType"></span>
        </div>

        <div>
            <strong>Adjustment:</strong>
            <span id="reviewName"></span>
        </div>

        <div>
            <strong>Amount:</strong>
            <span id="reviewAmount"></span>
        </div>

    </div>

    <div class="pay-dialog-buttons">

        <button
            type="button"
            class="pay-button secondary"
            data-close="adjustConfirm"
        >
            Back to Edit
        </button>

        <button
            type="button"
            class="pay-button"
            id="confirmAdjustment"
        >
            Confirm &amp; Save
        </button>

    </div>

</dialog>

<!-- =====================================
     REMOVE ADJUSTMENT CONFIRMATION
===================================== -->

<dialog
    class="pay-dialog"
    id="removeDialog"
>

    <h2>Remove Adjustment?</h2>

    <p
        class="pay-muted"
        id="removeExplanation"
    ></p>

    <p class="pay-muted">
        This updates the preliminary totals.
        The change is recorded in Audit Logs.
    </p>

    <form
        method="POST"
        action="payroll.php"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="delete_adjustment"
        >

        <input
            type="hidden"
            name="period_id"
            value="<?= $selected
                ? (int) $selected['id']
                : 0 ?>"
        >

        <input
            type="hidden"
            name="adjustment_id"
            id="removeAdjustmentId"
        >

        <div class="pay-dialog-buttons">

            <button
                type="button"
                class="pay-button secondary"
                data-close="removeDialog"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="pay-button danger"
            >
                Remove Adjustment
            </button>

        </div>

    </form>

</dialog>

<!-- =====================================
     LOGOUT CONFIRMATION
===================================== -->

<dialog
    class="confirm-dialog"
    id="logoutDialog"
>

    <h3>Confirm Logout</h3>

    <p>Are you sure you want to log out?</p>

    <div class="dialog-actions">

        <button
            class="dialog-btn"
            type="button"
            data-close="logoutDialog"
        >
            Cancel
        </button>

        <form
            action="../logout.php"
            method="POST"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button
                type="submit"
                class="dialog-btn confirm"
            >
                Log Out
            </button>

        </form>

    </div>

</dialog>

<script>
const byId = id => document.getElementById(id);

// ==========================================
// NEW PERIOD
// ==========================================

byId('newPeriod').addEventListener(
    'click',
    () => {
        byId('periodDialog').showModal();
    }
);

// ==========================================
// GENERATE DRAFT
// ==========================================

byId('showDraftConfirm')?.addEventListener(
    'click',
    () => {
        byId('draftDialog').showModal();
    }
);

// ==========================================
// MARK ABSENT
// ==========================================

document.querySelectorAll(
    '[data-mark-absence]'
).forEach(button => {

    button.addEventListener('click', () => {

        byId('absenceForm').reset();

        byId('absenceShiftId').value =
            button.dataset.shift;

        byId('absenceEmployee').textContent =
            button.dataset.name +
            ' — ' +
            button.dataset.date;

        byId('absenceDialog').showModal();

    });

});

// ==========================================
// CLOSE CUSTOM DIALOGS
// ==========================================

document.querySelectorAll(
    '[data-close]'
).forEach(button => {

    button.addEventListener('click', () => {

        byId(
            button.dataset.close
        ).close();

    });

});

// ==========================================
// ADD ADJUSTMENT
// ==========================================

let confirmedAdjustment = false;

document.querySelectorAll(
    '[data-add-adjustment]'
).forEach(button => {

    button.addEventListener('click', () => {

        confirmedAdjustment = false;

        byId('adjustForm').reset();

        byId('adjustRecordId').value =
            button.dataset.record;

        byId('adjustEmployee').textContent =
            button.dataset.employee;

        byId('adjustDialog').showModal();

    });

});

// ==========================================
// CUSTOM ADJUSTMENT CONFIRMATION
// ==========================================

byId('adjustForm').addEventListener(
    'submit',
    event => {

        if (confirmedAdjustment) {
            return;
        }

        event.preventDefault();

        byId('reviewEmployee').textContent =
            byId('adjustEmployee').textContent;

        byId('reviewType').textContent =
            byId('adjustType').value;

        byId('reviewName').textContent =
            byId('adjustName').value;

        const amount = Number(
            byId('adjustAmount').value
        );

        byId('reviewAmount').textContent =
            '₱' +
            amount.toLocaleString(
                'en-PH',
                {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                }
            );

        byId('adjustConfirm').showModal();

    }
);

// ==========================================
// CONFIRM AND SAVE
// ==========================================

byId('confirmAdjustment').addEventListener(
    'click',
    () => {

        confirmedAdjustment = true;

        byId('adjustConfirm').close();

        byId('adjustForm').requestSubmit();

        confirmedAdjustment = false;

    }
);

// ==========================================
// REMOVE ADJUSTMENT
// ==========================================

document.querySelectorAll(
    '[data-delete-adjustment]'
).forEach(button => {

    button.addEventListener('click', () => {

        byId('removeAdjustmentId').value =
            button.dataset.id;

        byId('removeExplanation').textContent =
            'Remove "' +
            button.dataset.title +
            '" for ' +
            button.dataset.employee +
            '?';

        byId('removeDialog').showModal();

    });

});

// ==========================================
// SHARED SIDEBAR
// ==========================================

byId('sidebarToggle')?.addEventListener(
    'click',
    () => {
        document.body.classList.toggle(
            'collapsed'
        );
    }
);

// ==========================================
// LOGOUT
// ==========================================

byId('openLogout')?.addEventListener(
    'click',
    () => {
        byId('logoutDialog').showModal();
    }
);
</script>

<?php
$widget =
    __DIR__ . '/../includes/account_widget.php';

if (is_file($widget)) {
    require $widget;
}
?>

</body>
</html>
