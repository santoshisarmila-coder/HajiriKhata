<?php
/**
 * Semester-wise attendance analytics for all semesters, scoped to the signed-in teacher's assigned subjects.
 */

$page_title = "Semester Attendance Analytics";
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

require_role('teacher');
$teacher_id = (int)current_user()['id'];
$from_date = clean_input($_GET['from_date'] ?? '');
$to_date = clean_input($_GET['to_date'] ?? '');

$attendance_conditions = [];
$params = [':teacher_id' => $teacher_id];

if ($from_date !== '') {
    $attendance_conditions[] = 'a.attendance_date >= :from_date';
    $params[':from_date'] = $from_date;
}
if ($to_date !== '') {
    $attendance_conditions[] = 'a.attendance_date <= :to_date';
    $params[':to_date'] = $to_date;
}
$attendance_join_conditions = $attendance_conditions
    ? ' AND ' . implode(' AND ', $attendance_conditions)
    : '';

$semester_summaries = [];
try {
    $stmt = $pdo->prepare("
        SELECT
            sem.id AS semester_id,
            sem.name AS semester_name,
            sem.code AS semester_code,
            COUNT(DISTINCT CASE WHEN st.id IS NOT NULL THEN s.id END) AS subject_count,
            COUNT(DISTINCT a.student_id) AS student_count,
            COUNT(DISTINCT a.subject_id, a.attendance_date, a.time_slot) AS session_count,
            COUNT(a.id) AS total_marked,
            SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
            SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
            SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count
        FROM semesters sem
        LEFT JOIN subjects s ON s.semester_id = sem.id
        LEFT JOIN subject_teacher st ON st.subject_id = s.id AND st.teacher_id = :teacher_id
        LEFT JOIN attendance a ON a.subject_id = s.id AND st.id IS NOT NULL{$attendance_join_conditions}
        GROUP BY sem.id, sem.name, sem.code
        ORDER BY CAST(SUBSTRING_INDEX(sem.code, '-', -1) AS UNSIGNED) ASC, sem.name ASC
    ");
    $stmt->execute($params);
    $semester_summaries = $stmt->fetchAll();
} catch (PDOException $e) {
    set_flash("Could not load semester attendance analytics: " . $e->getMessage(), "danger");
}

$total_sessions = 0;
$total_marked = 0;
$total_present = 0;
$total_late = 0;
$total_absent = 0;
foreach ($semester_summaries as $semester) {
    $total_sessions += (int)$semester['session_count'];
    $total_marked += (int)$semester['total_marked'];
    $total_present += (int)$semester['present_count'];
    $total_late += (int)$semester['late_count'];
    $total_absent += (int)$semester['absent_count'];
}
$overall_rate = $total_marked > 0
    ? round((($total_present + $total_late) / $total_marked) * 100, 1)
    : 0;
$semester_chart_data = [];
foreach ($semester_summaries as $semester) {
    $marked = (int)$semester['total_marked'];
    $present = (int)$semester['present_count'];
    $late = (int)$semester['late_count'];
    $semester_chart_data[] = [
        'label' => $semester['semester_name'] . ' (' . $semester['semester_code'] . ')',
        'rate' => $marked > 0 ? round((($present + $late) / $marked) * 100, 1) : null,
    ];
}
$semester_chart_data_json = json_encode(
    $semester_chart_data,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid px-0">
    <div class="mb-4">
        <h3 class="fw-bold text-slate-900 mb-1">Semester Attendance Analytics</h3>
        <p class="text-muted mb-0">All existing semesters are listed; attendance totals include only subjects assigned to you.</p>
    </div>

    <div class="card shadow-sm mb-4 no-print">
        <div class="card-header bg-white fw-bold">
            <i class="bi bi-funnel text-primary me-2"></i>Filter by Attendance Date
        </div>
        <div class="card-body">
            <form action="semester_report.php" method="GET" class="row g-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">From Date</label>
                    <input type="date" name="from_date" class="form-control" value="<?= e($from_date) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">To Date</label>
                    <input type="date" name="to_date" class="form-control" value="<?= e($to_date) ?>">
                </div>
                <div class="col-md-4 d-flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-search me-1"></i> Apply Filters
                    </button>
                    <a href="semester_report.php" class="btn btn-light border">Reset</a>
                    <button type="button" class="btn btn-outline-dark" onclick="window.print()" aria-label="Print report">
                        <i class="bi bi-printer"></i>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="card p-3 bg-light border-0 shadow-sm text-center">
                <span class="text-muted small fw-semibold">Class Sessions</span>
                <h4 class="fw-bold my-1"><?= $total_sessions ?></h4>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card p-3 bg-primary-subtle border-0 shadow-sm text-center">
                <span class="text-primary small fw-semibold">Attendance Logs</span>
                <h4 class="fw-bold my-1 text-primary"><?= $total_marked ?></h4>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card p-3 bg-success-subtle border-0 shadow-sm text-center">
                <span class="text-success small fw-semibold">Present</span>
                <h4 class="fw-bold my-1 text-success"><?= $total_present ?></h4>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card p-3 bg-info-subtle border-0 shadow-sm text-center">
                <span class="text-info-emphasis small fw-semibold">Attendance Rate</span>
                <h4 class="fw-bold my-1 text-info-emphasis"><?= $overall_rate ?>%</h4>
            </div>
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <span class="fw-bold text-slate-800">
                <i class="bi bi-calendar3 text-primary me-2"></i>Semester-wise Summary
            </span>
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-light text-dark border"><?= count($semester_summaries) ?> Semesters</span>
                <button type="button" class="btn btn-sm btn-outline-primary" data-semester-chart-toggle aria-controls="teacherSemesterChart" aria-expanded="false">
                    Show graph
                </button>
            </div>
        </div>
        <div id="teacherSemesterChart" class="card-body border-bottom" data-semester-chart-container hidden>
            <div style="height: 320px;">
                <canvas data-semester-chart data-chart-rows="<?= e($semester_chart_data_json ?: '[]') ?>" aria-label="Semester attendance comparison chart"></canvas>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Semester</th>
                            <th>Subjects</th>
                            <th>Students</th>
                            <th>Sessions</th>
                            <th>Total Logs</th>
                            <th>Present</th>
                            <th>Late</th>
                            <th>Absent</th>
                            <th>Attendance Rate</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$semester_summaries): ?>
                            <tr>
                                <td colspan="9" class="text-center py-4 text-muted">No semesters have been added to the system yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($semester_summaries as $semester):
                                $marked = (int)$semester['total_marked'];
                                $present = (int)$semester['present_count'];
                                $late = (int)$semester['late_count'];
                                $rate = $marked > 0 ? round((($present + $late) / $marked) * 100, 1) : null;
                            ?>
                                <tr>
                                    <td>
                                        <strong><?= e($semester['semester_name']) ?></strong>
                                        <span class="badge bg-light text-dark border ms-1"><?= e($semester['semester_code']) ?></span>
                                    </td>
                                    <td><?= (int)$semester['subject_count'] ?></td>
                                    <td><?= (int)$semester['student_count'] ?></td>
                                    <td><?= (int)$semester['session_count'] ?></td>
                                    <td><?= $marked ?></td>
                                    <td><span class="text-success fw-semibold"><?= $present ?></span></td>
                                    <td><span class="text-warning fw-semibold"><?= $late ?></span></td>
                                    <td><span class="text-danger fw-semibold"><?= (int)$semester['absent_count'] ?></span></td>
                                    <td><?= $rate === null ? '<span class="text-muted">N/A</span>' : get_percentage_badge($rate) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
