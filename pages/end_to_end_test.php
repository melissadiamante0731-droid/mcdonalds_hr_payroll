
<?php
require_once __DIR__ . '/../includes/auth.php';

date_default_timezone_set('Asia/Manila');

header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

$user = require_login();

if (($user['role_name'] ?? '') !== 'administrator') {
    http_response_code(403);
    exit('403 Forbidden: Administrator only.');
}

// =====================================
// HELPER FUNCTIONS
// =====================================

function e17Id($value): int
{
    $id = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    return $id === false || $id === null
        ? 0
        : (int)$id;
}

function e17Money($value): string
{
    return '₱' . number_format((float)$value, 2);
}

function e17Cents($value): int
{
    return (int)round((float)$value * 100);
}

function e17CsvSafe($value): string
{
    $value = (string)($value ?? '');

    return preg_match(
        '/^[\s\x00-\x1f]*[=+\-@]/u',
        $value
    ) ? "'" . $value : $value;
}

function e17Check(
    array &$checks,
    string $stage,
    string $title,
    string $status,
    string $details
): void {
    $checks[] = compact(
        'stage',
        'title',
        'status',
        'details'
    );
}

function e17Has(
    array $columns,
    string $table,
    array $names
): bool {
    foreach ($names as $name) {
        if (!isset($columns[$table][$name])) {
            return false;
        }
    }

    return true;
}

function e17Query(
    PDO $pdo,
    string $sql,
    array $params = []
): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// =====================================
// INITIAL VALUES
// =====================================

$employees = [];
$periods = [];
$columns = [];
$checks = [];

$error = '';

$selectedEmployee = null;
$selectedPeriod = null;
$payroll = null;

$employeeId = e17Id(
    $_GET['employee_id'] ?? null
);

$periodId = e17Id(
    $_GET['period_id'] ?? null
);

// =====================================
// DATABASE CHECKS
// =====================================

try {

    $statement = $pdo->query(
        'SELECT TABLE_NAME, COLUMN_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()'
    );

    foreach (
        $statement->fetchAll(PDO::FETCH_ASSOC)
        as $column
    ) {
        $columns[$column['TABLE_NAME']]
                [$column['COLUMN_NAME']] = true;
    }

    if (
        !e17Has(
            $columns,
            'employees',
            [
                'id',
                'employee_code',
                'full_name',
                'deleted_at'
            ]
        ) ||
        !e17Has(
            $columns,
            'payroll_periods',
            [
                'id',
                'period_name',
                'start_date',
                'end_date',
                'status'
            ]
        )
    ) {
        throw new RuntimeException(
            'Missing core employee or payroll period tables. Run System Check first.'
        );
    }

    // =================================
    // LOAD EMPLOYEES AND CUTOFFS
    // =================================

    $employees = $pdo->query(
        'SELECT
            id,
            employee_code,
            full_name

         FROM employees

         WHERE deleted_at IS NULL

         ORDER BY full_name

         LIMIT 1000'
    )->fetchAll(PDO::FETCH_ASSOC);

    $periods = $pdo->query(
        'SELECT
            id,
            period_name,
            start_date,
            end_date,
            status

         FROM payroll_periods

         ORDER BY start_date DESC, id DESC

         LIMIT 150'
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($employees as $employee) {

        if (
            (int)$employee['id'] === $employeeId
        ) {
            $selectedEmployee = $employee;
        }
    }

    foreach ($periods as $period) {

        if (
            (int)$period['id'] === $periodId
        ) {
            $selectedPeriod = $period;
        }
    }

    if ($employeeId && !$selectedEmployee) {

        e17Check(
            $checks,
            'Selection',
            'Employee Selection',
            'WARN',
            'Employee not found or is inactive.'
        );
    }

    if ($periodId && !$selectedPeriod) {

        e17Check(
            $checks,
            'Selection',
            'Payroll Cutoff Selection',
            'WARN',
            'Payroll cutoff not found in the latest 150 records.'
        );
    }

    // =================================
    // RUN SELECTED EMPLOYEE CHECKS
    // =================================

    if ($selectedEmployee && $selectedPeriod) {

        $eid = (int)$selectedEmployee['id'];
        $pid = (int)$selectedPeriod['id'];

        $start = (string)$selectedPeriod['start_date'];
        $end = (string)$selectedPeriod['end_date'];

        $periodStatus = (string)(
            $selectedPeriod['status']
        );

        // =================================
        // 1. EMPLOYEE PROFILE
        // =================================

        if (
            e17Has(
                $columns,
                'employees',
                ['id', 'user_id']
            )
        ) {

            $records = e17Query(
                $pdo,
                'SELECT user_id
                 FROM employees
                 WHERE id = ?',
                [$eid]
            );

            $linked = !empty(
                $records[0]['user_id']
            );

            e17Check(
                $checks,
                'Employee',
                'User Account Linked',
                $linked ? 'PASS' : 'WARN',
                $linked
                    ? 'Employee has a linked login account.'
                    : 'No linked user account. Employee self-service may not work.'
            );

        } else {

            e17Check(
                $checks,
                'Employee',
                'User Account Linked',
                'INFO',
                'Cannot check: user_id column unavailable.'
            );
        }

        // =================================
        // 2. SALARY SETTINGS
        // =================================

        if (
            e17Has(
                $columns,
                'employee_pay_settings',
                [
                    'employee_id',
                    'basic_rate',
                    'pay_type'
                ]
            )
        ) {

            $settings = e17Query(
                $pdo,
                'SELECT
                    pay_type,
                    basic_rate

                 FROM employee_pay_settings

                 WHERE employee_id = ?

                 LIMIT 1',
                [$eid]
            );

            $salary = $settings[0] ?? null;

            $validSalary =
                $salary &&
                (float)$salary['basic_rate'] > 0;

            e17Check(
                $checks,
                'Employee',
                'Salary Settings',
                $validSalary ? 'PASS' : 'WARN',
                $salary
                    ? 'Pay Type: ' .
                        $salary['pay_type'] .
                        '; Basic Rate: ' .
                        e17Money($salary['basic_rate'])
                    : 'Missing salary settings. Configure salary before payroll generation.'
            );

        } else {

            e17Check(
                $checks,
                'Employee',
                'Salary Settings',
                'INFO',
                'Salary settings table or columns unavailable.'
            );
        }

        // =================================
        // 3. SHIFT SCHEDULE
        // =================================

        if (
            e17Has(
                $columns,
                'employee_shifts',
                [
                    'id',
                    'employee_id',
                    'shift_date'
                ]
            )
        ) {

            $shifts = e17Query(
                $pdo,
                'SELECT
                    id,
                    shift_date

                 FROM employee_shifts

                 WHERE employee_id = ?
                   AND shift_date BETWEEN ? AND ?

                 ORDER BY shift_date',
                [$eid, $start, $end]
            );

            $totalShifts = count($shifts);

            e17Check(
                $checks,
                'Attendance',
                'Scheduled Shifts',
                $totalShifts ? 'PASS' : 'WARN',
                $totalShifts .
                ' shift(s) scheduled for this payroll cutoff.'
            );

            // =================================
            // 4. ATTENDANCE RECORDS
            // =================================

            if (
                e17Has(
                    $columns,
                    'attendance_records',
                    [
                        'shift_id',
                        'time_in',
                        'time_out'
                    ]
                )
            ) {

                $attendance = e17Query(
                    $pdo,
                    'SELECT
                        sh.id,
                        ar.time_in,
                        ar.time_out

                     FROM employee_shifts sh

                     LEFT JOIN attendance_records ar
                        ON ar.shift_id = sh.id

                     WHERE sh.employee_id = ?
                       AND sh.shift_date BETWEEN ? AND ?',
                    [$eid, $start, $end]
                );

                $completed = 0;
                $partial = 0;
                $observed = [];

                foreach ($attendance as $record) {

                    $shiftId = (int)$record['id'];

                    $hasIn =
                        $record['time_in'] !== null;

                    $hasOut =
                        $record['time_out'] !== null;

                    if ($hasIn && $hasOut) {

                        $observed[$shiftId] = 'complete';

                    } elseif ($hasIn || $hasOut) {

                        $observed[$shiftId] = 'partial';
                    }
                }

                foreach ($observed as $state) {

                    if ($state === 'complete') {
                        $completed++;
                    } else {
                        $partial++;
                    }
                }

                $attendanceOK =
                    $partial === 0 &&
                    $completed >= $totalShifts;

                $attendanceStatus = $totalShifts
                    ? ($attendanceOK ? 'PASS' : 'WARN')
                    : 'INFO';

                e17Check(
                    $checks,
                    'Attendance',
                    'Time In / Time Out',
                    $attendanceStatus,
                    $completed .
                    ' of ' .
                    $totalShifts .
                    ' shifts have complete punches; ' .
                    $partial .
                    ' partial record(s). Review approved leaves and confirmed absences.'
                );

            } else {

                e17Check(
                    $checks,
                    'Attendance',
                    'Time In / Time Out',
                    'INFO',
                    'Attendance columns unavailable.'
                );
            }

            // =================================
            // 5. CONFIRMED ABSENCES
            // =================================

            if (
                e17Has(
                    $columns,
                    'payroll_absence_reviews',
                    ['shift_id', 'id']
                )
            ) {

                $absences = e17Query(
                    $pdo,
                    'SELECT COUNT(*) AS n

                     FROM payroll_absence_reviews ab

                     JOIN employee_shifts sh
                        ON sh.id = ab.shift_id

                     WHERE sh.employee_id = ?
                       AND sh.shift_date BETWEEN ? AND ?',
                    [$eid, $start, $end]
                );

                e17Check(
                    $checks,
                    'Attendance',
                    'Confirmed Absences',
                    'INFO',
                    (int)($absences[0]['n'] ?? 0) .
                    ' HR-confirmed absence(s) in this cutoff.'
                );
            }

        } else {

            e17Check(
                $checks,
                'Attendance',
                'Scheduled Shifts',
                'INFO',
                'Shift table or columns unavailable.'
            );
        }

        // =================================
        // 6. APPROVED LEAVE
        // =================================

        if (
            e17Has(
                $columns,
                'leave_requests',
                [
                    'employee_id',
                    'status',
                    'start_date',
                    'end_date'
                ]
            )
        ) {

            $leaveWhere = isset(
                $columns['leave_requests']['deleted_at']
            )
                ? ' AND deleted_at IS NULL'
                : '';

            $leave = e17Query(
                $pdo,
                "SELECT COUNT(*) AS n

                 FROM leave_requests

                 WHERE employee_id = ?
                   AND status = 'Approved'
                   AND start_date <= ?
                   AND end_date >= ?

                 $leaveWhere",
                [$eid, $end, $start]
            );

            e17Check(
                $checks,
                'Leave & OT',
                'Approved Leave',
                'INFO',
                (int)$leave[0]['n'] .
                ' approved leave request(s) overlap this cutoff.'
            );

        } else {

            e17Check(
                $checks,
                'Leave & OT',
                'Approved Leave',
                'INFO',
                'Leave fields unavailable.'
            );
        }

        // =================================
        // 7. APPROVED OVERTIME
        // =================================

        if (
            e17Has(
                $columns,
                'overtime_requests',
                [
                    'employee_id',
                    'status',
                    'requested_date'
                ]
            )
        ) {

            $overtimeWhere = isset(
                $columns['overtime_requests']['deleted_at']
            )
                ? ' AND deleted_at IS NULL'
                : '';

            $overtime = e17Query(
                $pdo,
                "SELECT COUNT(*) AS n

                 FROM overtime_requests

                 WHERE employee_id = ?
                   AND status = 'Approved'
                   AND requested_date BETWEEN ? AND ?

                 $overtimeWhere",
                [$eid, $start, $end]
            );

            e17Check(
                $checks,
                'Leave & OT',
                'Approved Overtime',
                'INFO',
                (int)$overtime[0]['n'] .
                ' approved overtime request(s) in this cutoff.'
            );

        } else {

            e17Check(
                $checks,
                'Leave & OT',
                'Approved Overtime',
                'INFO',
                'Overtime fields unavailable.'
            );
        }

        // =================================
        // 8. GENERATED PAYROLL
        // =================================

        $hasPayroll = e17Has(
            $columns,
            'payroll_records',
            [
                'id',
                'payroll_period_id',
                'employee_id',
                'basic_pay',
                'paid_leave_pay',
                'overtime_pay',
                'total_allowances',
                'total_deductions',
                'gross_pay',
                'net_pay'
            ]
        );

        if ($hasPayroll) {

            $records = e17Query(
                $pdo,
                'SELECT *

                 FROM payroll_records

                 WHERE employee_id = ?
                   AND payroll_period_id = ?

                 LIMIT 1',
                [$eid, $pid]
            );

            $payroll = $records[0] ?? null;

            e17Check(
                $checks,
                'Payroll',
                'Generated Payroll Record',
                $payroll ? 'PASS' : 'WARN',
                $payroll
                    ? 'Gross Pay: ' .
                        e17Money($payroll['gross_pay']) .
                        '; Net Pay: ' .
                        e17Money($payroll['net_pay'])
                    : 'No payroll record. Generate a Draft payroll cutoff first.'
            );

            if ($payroll) {

                // =================================
                // 9. GROSS AND NET PAY
                // =================================

                $expectedGross =
                    e17Cents($payroll['basic_pay']) +
                    e17Cents($payroll['paid_leave_pay']) +
                    e17Cents($payroll['overtime_pay']) +
                    e17Cents($payroll['total_allowances']);

                $expectedNet =
                    $expectedGross -
                    e17Cents($payroll['total_deductions']);

                $grossMatches =
                    $expectedGross ===
                    e17Cents($payroll['gross_pay']);

                $netMatches =
                    $expectedNet ===
                    e17Cents($payroll['net_pay']);

                $arithmeticOK =
                    $grossMatches &&
                    $netMatches &&
                    $expectedNet >= 0;

                e17Check(
                    $checks,
                    'Payroll',
                    'Gross and Net Pay Arithmetic',
                    $arithmeticOK ? 'PASS' : 'FAIL',
                    'Expected Gross: ' .
                    e17Money($expectedGross / 100) .
                    '; Expected Net: ' .
                    e17Money($expectedNet / 100)
                );

                // =================================
                // 10. ALLOWANCES AND DEDUCTIONS
                // =================================

                if (
                    e17Has(
                        $columns,
                        'payroll_adjustments',
                        [
                            'payroll_record_id',
                            'adjustment_type',
                            'amount'
                        ]
                    )
                ) {

                    $adjustments = e17Query(
                        $pdo,
                        "SELECT
                            COALESCE(
                                SUM(
                                    CASE
                                        WHEN adjustment_type = 'Allowance'
                                        THEN amount
                                        ELSE 0
                                    END
                                ), 0
                            ) AS allowances,

                            COALESCE(
                                SUM(
                                    CASE
                                        WHEN adjustment_type = 'Deduction'
                                        THEN amount
                                        ELSE 0
                                    END
                                ), 0
                            ) AS deductions

                         FROM payroll_adjustments

                         WHERE payroll_record_id = ?",
                        [(int)$payroll['id']]
                    );

                    $totals = $adjustments[0];

                    $allowancesMatch =
                        e17Cents($totals['allowances']) ===
                        e17Cents(
                            $payroll['total_allowances']
                        );

                    $deductionsMatch =
                        e17Cents($totals['deductions']) ===
                        e17Cents(
                            $payroll['total_deductions']
                        );

                    e17Check(
                        $checks,
                        'Payroll',
                        'Allowances and Deductions Match',
                        $allowancesMatch && $deductionsMatch
                            ? 'PASS'
                            : 'FAIL',
                        'Adjustments: ' .
                        e17Money($totals['allowances']) .
                        ' allowances; ' .
                        e17Money($totals['deductions']) .
                        ' deductions.'
                    );

                } else {

                    e17Check(
                        $checks,
                        'Payroll',
                        'Allowance/Deduction Totals',
                        'INFO',
                        'Adjustments table or columns unavailable.'
                    );
                }
            }

        } else {

            e17Check(
                $checks,
                'Payroll',
                'Generated Payroll Record',
                'INFO',
                'Payroll table or columns unavailable.'
            );
        }

        // =================================
        // 11. GOVERNMENT CONTRIBUTIONS
        // =================================

        if (
            e17Has(
                $columns,
                'statutory_monthly_calculations',
                [
                    'employee_id',
                    'contribution_month',
                    'status',
                    'payroll_period_id'
                ]
            )
        ) {

            $month = substr($end, 0, 7) . '-01';

            $contributions = e17Query(
                $pdo,
                'SELECT
                    status,
                    payroll_period_id

                 FROM statutory_monthly_calculations

                 WHERE employee_id = ?
                   AND contribution_month = ?

                 LIMIT 1',
                [$eid, $month]
            );

            $contribution =
                $contributions[0] ?? null;

            $contributionStatus = $contribution
                ? (
                    $contribution['status'] === 'Applied'
                        ? 'PASS'
                        : 'WARN'
                )
                : 'INFO';

            e17Check(
                $checks,
                'Contributions',
                'Monthly Statutory Calculation',
                $contributionStatus,
                $contribution
                    ? 'Month ' .
                        substr($month, 0, 7) .
                        ': ' .
                        $contribution['status'] .
                        '; Applied to cutoff #' .
                        (
                            $contribution['payroll_period_id']
                            ?: 'none'
                        )
                    : 'No monthly contribution calculation found. Verify applicability and schedule.'
            );

            if (
                substr($start, 0, 7) !==
                substr($end, 0, 7)
            ) {

                e17Check(
                    $checks,
                    'Contributions',
                    'Cross-Month Payroll Cutoff',
                    'WARN',
                    'This cutoff crosses calendar months. Verify statutory contribution allocation.'
                );
            }
        }

        // =================================
        // 12. PAYSLIP REVIEW
        // =================================

        if (
            e17Has(
                $columns,
                'payroll_draft_reviews',
                [
                    'payroll_period_id',
                    'review_status',
                    'snapshot_hash'
                ]
            )
        ) {

            $reviews = e17Query(
                $pdo,
                'SELECT
                    review_status,
                    snapshot_hash

                 FROM payroll_draft_reviews

                 WHERE payroll_period_id = ?

                 LIMIT 1',
                [$pid]
            );

            $review = $reviews[0] ?? null;

            e17Check(
                $checks,
                'Approval',
                'Draft Payslip Review',
                $review
                    ? (
                        $review['review_status'] === 'Reviewed'
                            ? 'PASS'
                            : 'WARN'
                    )
                    : 'INFO',
                $review
                    ? 'Review decision: ' .
                        $review['review_status']
                    : 'No draft review recorded yet.'
            );

            // =================================
            // 13. REVIEW SNAPSHOT
            // =================================

            if (
                $review &&
                $payroll &&
                e17Has(
                    $columns,
                    'payroll_records',
                    [
                        'id',
                        'employee_id',
                        'pay_type',
                        'basic_rate',
                        'standard_hours_per_day',
                        'overtime_multiplier',
                        'regular_minutes',
                        'paid_leave_minutes',
                        'absent_minutes',
                        'unpaid_leave_minutes',
                        'overtime_minutes',
                        'basic_pay',
                        'paid_leave_pay',
                        'overtime_pay',
                        'total_allowances',
                        'total_deductions',
                        'gross_pay',
                        'net_pay',
                        'calculated_at',
                        'updated_at'
                    ]
                ) &&
                e17Has(
                    $columns,
                    'payroll_adjustments',
                    [
                        'id',
                        'payroll_record_id',
                        'adjustment_type',
                        'adjustment_name',
                        'amount',
                        'remarks'
                    ]
                )
            ) {

                $allRecords = e17Query(
                    $pdo,
                    'SELECT
                        id,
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
                        calculated_at,
                        updated_at

                     FROM payroll_records

                     WHERE payroll_period_id = ?

                     ORDER BY id',
                    [$pid]
                );

                $allAdjustments = e17Query(
                    $pdo,
                    'SELECT
                        pa.id,
                        pa.payroll_record_id,
                        pa.adjustment_type,
                        pa.adjustment_name,
                        pa.amount,
                        pa.remarks

                     FROM payroll_adjustments pa

                     JOIN payroll_records pr
                        ON pr.id = pa.payroll_record_id

                     WHERE pr.payroll_period_id = ?

                     ORDER BY pa.id',
                    [$pid]
                );

                $fingerprint = hash(
                    'sha256',
                    json_encode(
                        [
                            $allRecords,
                            $allAdjustments
                        ],
                        JSON_THROW_ON_ERROR
                    )
                );

                $same = hash_equals(
                    (string)$review['snapshot_hash'],
                    $fingerprint
                );

                e17Check(
                    $checks,
                    'Approval',
                    'Payslip Review Snapshot Unchanged',
                    $same ? 'PASS' : 'FAIL',
                    $same
                        ? 'Stored review matches current payroll records.'
                        : 'Payroll changed after review, or review fingerprint differs. Recheck approval logic.'
                );
            }
        }

        // =================================
        // 14. PAYROLL STATUS
        // =================================

        e17Check(
            $checks,
            'Approval',
            'Payroll Cutoff Status',
            'INFO',
            'Current status: ' .
            $periodStatus .
            '. Finalization requires Administrator approval.'
        );

        // =================================
        // 15. PAYMENT VERIFICATION
        // =================================

        if (
            $payroll &&
            e17Has(
                $columns,
                'payroll_payment_verifications',
                [
                    'payroll_record_id',
                    'payment_date',
                    'payment_method',
                    'reference_number',
                    'verified_net_pay'
                ]
            )
        ) {

            $payments = e17Query(
                $pdo,
                'SELECT
                    payment_date,
                    payment_method,
                    reference_number,
                    verified_net_pay

                 FROM payroll_payment_verifications

                 WHERE payroll_record_id = ?

                 LIMIT 1',
                [(int)$payroll['id']]
            );

            $payment = $payments[0] ?? null;

            if ($payment) {

                $amountMatches =
                    e17Cents(
                        $payment['verified_net_pay']
                    ) ===
                    e17Cents($payroll['net_pay']);

                e17Check(
                    $checks,
                    'Payment',
                    'Payment Verification',
                    $amountMatches ? 'PASS' : 'FAIL',
                    $payment['payment_method'] .
                    ' · ' .
                    $payment['payment_date'] .
                    ' · Verified ' .
                    e17Money(
                        $payment['verified_net_pay']
                    ) .
                    (
                        $amountMatches
                            ? ''
                            : ' (Net pay mismatch)'
                    )
                );

            } else {

                $missingPayment =
                    $periodStatus === 'Paid';

                e17Check(
                    $checks,
                    'Payment',
                    'Payment Verification',
                    $missingPayment ? 'FAIL' : 'INFO',
                    $missingPayment
                        ? 'Cutoff is marked Paid but employee has no payment verification.'
                        : 'No verified payment yet. Verify only after actual payment.'
                );
            }
        }
    }

} catch (Throwable $e) {

    error_log(
        'Step 17 E2E test: ' .
        $e->getMessage()
    );

    $error = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Could not complete checks. Verify the database schema using System Check.';
}

// =====================================
// EXPORT CSV
// =====================================

if (
    ($_GET['export'] ?? '') === 'csv' &&
    $selectedEmployee &&
    $selectedPeriod &&
    !$error
) {

    header(
        'Content-Type: text/csv; charset=UTF-8'
    );

    header(
        'Content-Disposition: attachment; filename="payroll_e2e_test_' .
        $employeeId .
        '_' .
        $periodId .
        '.csv"'
    );

    echo "\xEF\xBB\xBF";

    $out = fopen('php://output', 'w');

    fputcsv(
        $out,
        [
            'Employee',
            e17CsvSafe(
                $selectedEmployee['full_name']
            )
        ]
    );

    fputcsv(
        $out,
        [
            'Cutoff',
            e17CsvSafe(
                $selectedPeriod['period_name']
            )
        ]
    );

    fputcsv(
        $out,
        [
            'Stage',
            'Check',
            'Result',
            'Details'
        ]
    );

    foreach ($checks as $check) {

        fputcsv(
            $out,
            array_map(
                'e17CsvSafe',
                array_values($check)
            )
        );
    }

    fclose($out);
    exit;
}

// =====================================
// TEST RESULT SUMMARY
// =====================================

$totals = [
    'PASS' => 0,
    'WARN' => 0,
    'FAIL' => 0,
    'INFO' => 0
];

foreach ($checks as $check) {
    $totals[$check['status']]++;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<meta name="robots" content="noindex,nofollow">

<title>
    End-to-End Test | HR &amp; Payroll
</title>

<link rel="stylesheet" href="../css/style.css">

<style>
/* =====================================
   STEP 17 DESIGN
===================================== */

.e17 {
    color: #2c4132;
}

.e17 * {
    box-sizing: border-box;
}

.e17 header.e17-head {
    margin: 24px 0 17px;
}

.e17 h1 {
    font-size: 27px;
    margin: 0 0 6px;
}

.e17 h2 {
    font-size: 17px;
    margin: 0 0 14px;
}

.e17-muted {
    font-size: 13px;
    color: #6c8072;
    line-height: 1.6;
}

.e17-card {
    background: white;
    border: 1px solid #dce8df;
    border-radius: 13px;
    padding: 20px;
    margin-bottom: 15px;
}

.e17-form {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: end;
}

.e17-field {
    flex: 1;
    min-width: 210px;
}

.e17-field label {
    display: block;
    margin: 0 0 6px;
    font-size: 12px;
    font-weight: 700;
}

.e17-field select {
    width: 100%;
    padding: 11px;
    min-height: 43px;
    border: 1px solid #d6e2d8;
    border-radius: 9px;
    background: white;
    font: inherit;
    font-size: 13px;
}

.e17-btn {
    border: 0;
    border-radius: 9px;
    background: #63866b;
    color: #fff;
    padding: 11px 15px;
    min-height: 43px;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

.e17-btn.alt {
    background: #edf3ee;
    color: #42674b;
}

.e17-stats {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 12px;
    margin-bottom: 15px;
}

.e17-stats strong {
    font-size: 25px;
    display: block;
    margin-top: 6px;
    color: #52735b;
}

.e17-note {
    background: #fbf5e8;
    border-radius: 9px;
    padding: 13px 15px;
    font-size: 13px;
    color: #755b36;
    line-height: 1.6;
    margin-bottom: 15px;
}

.e17-note.error {
    background: #fae7e7;
    color: #913f3f;
}

.e17-scroll {
    overflow-x: auto;
}

.e17-table {
    width: 100%;
    min-width: 760px;
    border-collapse: collapse;
}

.e17-table th,
.e17-table td {
    padding: 12px 10px;
    text-align: left;
    border-bottom: 1px solid #ecf1ed;
    vertical-align: top;
    font-size: 12px;
}

.e17-table th {
    background: #f7faf7;
    color: #657a69;
}

.e17-table td:first-child {
    font-weight: 700;
}

.e17-pill {
    display: inline-block;
    border-radius: 25px;
    padding: 5px 9px;
    background: #e7f2e8;
    color: #396e48;
    font-size: 11px;
    font-weight: 700;
}

.e17-pill.WARN {
    background: #fff0de;
    color: #87602f;
}

.e17-pill.FAIL {
    background: #f9e4e4;
    color: #9a3d3d;
}

.e17-pill.INFO {
    background: #e9eff6;
    color: #49668c;
}

.e17-steps {
    display: grid;
    grid-template-columns:
        repeat(2, minmax(0, 1fr));
    gap: 10px;
}

.e17-steps label {
    display: flex;
    gap: 9px;
    align-items: flex-start;
    font-size: 13px;
    line-height: 1.5;
    background: #f9fbf9;
    border: 1px solid #e3eae3;
    padding: 11px;
    border-radius: 9px;
}

.e17-steps input[type="checkbox"] {
    width: 16px !important;
    height: 16px !important;
    min-width: 16px !important;
    margin: 2px 0 0 !important;
    padding: 0 !important;
    flex: 0 0 16px;
    accent-color: #64846b;
}

.e17-dlg {
    width: min(440px, 94vw);
    padding: 22px;
    border: 1px solid #dce7de;
    border-radius: 14px;
}

.e17-dlg::backdrop {
    background: rgba(20, 34, 23, .55);
}

.e17-actions {
    display: flex;
    justify-content: flex-end;
    gap: 9px;
    margin-top: 18px;
}

@media (max-width: 750px) {

    .e17-stats {
        grid-template-columns:
            repeat(2, 1fr);
    }

    .e17-steps {
        grid-template-columns: 1fr;
    }

    .e17-card {
        padding: 15px;
    }
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <!-- SHARED SIDEBAR -->

    <?php
    require __DIR__ . '/../includes/sidebar.php';
    ?>

    <main class="dashboard-main e17">

        <!-- TOPBAR -->

        <header class="topbar">

            <div>

                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="e17-muted">
                    HR &amp; Payroll Management System
                </div>

            </div>

            <span class="role-tag">
                Administrator
            </span>

        </header>

        <!-- PAGE HEADER -->

        <header class="e17-head">

            <h1>
                Employee-to-Payroll End-to-End Test
            </h1>

            <p class="e17-muted">
                Read-only validation of one employee
                and one payroll cutoff.
            </p>

        </header>

        <div class="e17-note">

            <strong>Testing only:</strong>

            This page does not generate, finalize,
            or pay payroll.

            A PASS checks a specific condition
            and does not certify compliance.

            Use test data only.

        </div>

        <!-- ERRORS -->

        <?php if ($error): ?>

            <div class="e17-note error">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <!-- SELECT EMPLOYEE AND CUTOFF -->

        <section class="e17-card">

            <h2>Choose Test Records</h2>

            <form
                method="GET"
                class="e17-form"
            >

                <div class="e17-field">

                    <label for="employee_id">
                        Employee
                    </label>

                    <select
                        id="employee_id"
                        name="employee_id"
                        required
                    >

                        <option value="">
                            Select Employee
                        </option>

                        <?php foreach (
                            $employees as $employee
                        ): ?>

                            <option
                                value="<?= (int)$employee['id'] ?>"
                                <?= $employeeId === (int)$employee['id']
                                    ? 'selected'
                                    : '' ?>
                            >

                                <?= escape(
                                    $employee['employee_code'] .
                                    ' — ' .
                                    $employee['full_name']
                                ) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="e17-field">

                    <label for="period_id">
                        Payroll Cutoff
                    </label>

                    <select
                        id="period_id"
                        name="period_id"
                        required
                    >

                        <option value="">
                            Select Cutoff
                        </option>

                        <?php foreach (
                            $periods as $period
                        ): ?>

                            <option
                                value="<?= (int)$period['id'] ?>"
                                <?= $periodId === (int)$period['id']
                                    ? 'selected'
                                    : '' ?>
                            >

                                <?= escape(
                                    $period['period_name'] .
                                    ' — ' .
                                    $period['status']
                                ) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <button
                    class="e17-btn"
                    type="submit"
                >
                    Run Checks
                </button>

            </form>

        </section>

        <!-- TEST RESULT SUMMARY -->

        <?php if (
            $selectedEmployee &&
            $selectedPeriod &&
            !$error
        ): ?>

            <div class="e17-stats">

                <?php foreach ([
                    'PASS' => 'Passed',
                    'WARN' => 'Warnings',
                    'FAIL' => 'Failures',
                    'INFO' => 'Information'
                ] as $key => $label): ?>

                    <div class="e17-card">

                        <span class="e17-muted">
                            <?= escape($label) ?>
                        </span>

                        <strong>
                            <?= (int)$totals[$key] ?>
                        </strong>

                    </div>

                <?php endforeach; ?>

            </div>

            <!-- VALIDATION RESULTS -->

            <section class="e17-card">

                <div
                    style="
                        display:flex;
                        justify-content:space-between;
                        align-items:center;
                        flex-wrap:wrap;
                        gap:12px;
                        margin-bottom:15px;
                    "
                >

                    <div>

                        <h2 style="margin-bottom:4px">
                            Validation Results
                        </h2>

                        <div class="e17-muted">

                            <?= escape(
                                $selectedEmployee['full_name']
                            ) ?>

                            ·

                            <?= escape(
                                $selectedPeriod['period_name']
                            ) ?>

                            ·

                            <?= escape(
                                $selectedPeriod['status']
                            ) ?>

                        </div>

                    </div>

                    <a
                        class="e17-btn alt"
                        href="?employee_id=<?= $employeeId ?>&amp;period_id=<?= $periodId ?>&amp;export=csv"
                    >
                        Export CSV
                    </a>

                </div>

                <div class="e17-scroll">

                    <table class="e17-table">

                        <thead>

                            <tr>
                                <th>Stage</th>
                                <th>Check</th>
                                <th>Result</th>
                                <th>Details</th>
                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach (
                                $checks as $check
                            ): ?>

                                <tr>

                                    <td>
                                        <?= escape(
                                            $check['stage']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= escape(
                                            $check['title']
                                        ) ?>
                                    </td>

                                    <td>

                                        <span class="e17-pill <?= escape(
                                            $check['status']
                                        ) ?>">

                                            <?= escape(
                                                $check['status']
                                            ) ?>

                                        </span>

                                    </td>

                                    <td>
                                        <?= escape(
                                            $check['details']
                                        ) ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            </section>

        <?php endif; ?>

        <!-- MANUAL TESTING CHECKLIST -->

        <section class="e17-card">

            <h2>
                Manual Role &amp; Workflow Test
            </h2>

            <p class="e17-muted">
                Check each item after testing
                its actual module.

                Checkmarks are temporary
                and are not saved.
            </p>

            <div class="e17-steps">

                <?php foreach ([
                    'HR: Create or link a test employee and assign salary settings.',

                    'HR / Employee: Assign a shift, then Time In and Time Out.',

                    'HR: Review approved leave and overtime, if applicable.',

                    'Payroll Officer: Generate a Draft cutoff and check salary calculations.',

                    'Payroll Officer: Verify statutory contributions and adjustments using test data.',

                    'Payroll Officer: Review the generated payslip.',

                    'Administrator: Confirm approval rules and independent reviewer.',

                    'Authorized Staff: Verify payment proof only after actual payment.',

                    'Employee: Confirm own records are visible and other employee records are restricted.',

                    'Applicant / unauthorized role: Opening restricted URLs must return 403.'
                ] as $task): ?>

                    <label>

                        <input
                            type="checkbox"
                        >

                        <span>
                            <?= escape($task) ?>
                        </span>

                    </label>

                <?php endforeach; ?>

            </div>

        </section>

        <p class="e17-muted">

            For missing tables or PHP environment
            warnings, use

            <a href="system_check.php">
                System Check
            </a>.

            Investigate any FAIL result
            before payroll release.

        </p>

    </main>

</div>

<!-- LOGOUT MODAL -->

<dialog
    id="logoutDialog"
    class="e17-dlg"
>

    <h2>Confirm Logout</h2>

    <p class="e17-muted">
        Are you sure you want to log out?
    </p>

    <div class="e17-actions">

        <button
            class="e17-btn alt"
            type="button"
            id="cancelLogout"
        >
            Cancel
        </button>

        <form
            method="POST"
            action="../logout.php"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button
                type="submit"
                class="e17-btn"
            >
                Log Out
            </button>

        </form>

    </div>

</dialog>

<script>
// =====================================
// SIDEBAR TOGGLE
// =====================================

document.getElementById(
    'sidebarToggle'
)?.addEventListener('click', () => {

    document.body.classList.toggle(
        'collapsed'
    );

});

// =====================================
// LOGOUT MODAL
// =====================================

document.getElementById(
    'openLogout'
)?.addEventListener('click', () => {

    document.getElementById(
        'logoutDialog'
    ).showModal();

});

document.getElementById(
    'cancelLogout'
)?.addEventListener('click', () => {

    document.getElementById(
        'logoutDialog'
    ).close();

});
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
