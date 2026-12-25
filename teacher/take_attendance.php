<?php
/**
 * Interactive Attendance Taking Interface
 * College Attendance Management System
 */

$page_title = "Take Attendance";
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

require_role('teacher');
$user = current_user();
$teacher_id = $user['id'];

// Default Time Slots
$standard_time_slots = [
    '08:00 AM - 09:00 AM',
    '09:00 AM - 10:00 AM',
    '10:00 AM - 11:00 AM',
    '11:00 AM - 12:00 PM',
    '12:00 PM - 01:00 PM',
    '01:00 PM - 02:00 PM',
    '02:00 PM - 03:00 PM',
    '03:00 PM - 04:00 PM'
];

// Fetch subjects assigned to this teacher
$stmt = $pdo->prepare("
    SELECT s.id, s.subject_code, s.subject_name, d.code AS dept_code, sem.name AS sem_name
    FROM subjects s
    JOIN subject_teacher st ON s.id = st.subject_id
    JOIN departments d ON s.department_id = d.id
    JOIN semesters sem ON s.semester_id = sem.id
    WHERE st.teacher_id = :teach
    ORDER BY s.subject_code ASC
");
$stmt->execute([':teach' => $teacher_id]);
$assigned_subjects = $stmt->fetchAll();

// Current Parameters
$selected_subject_id = (int)($_GET['subject_id'] ?? ($_POST['subject_id'] ?? ($assigned_subjects[0]['id'] ?? 0)));
$selected_date       = clean_input($_GET['attendance_date'] ?? ($_POST['attendance_date'] ?? date('Y-m-d')));
$selected_slot       = clean_input($_GET['time_slot'] ?? ($_POST['time_slot'] ?? $standard_time_slots[1]));
$attendance_timezone = new DateTimeZone(APP_TIMEZONE);
$now = new DateTimeImmutable('now', $attendance_timezone);
$today = $now->format('Y-m-d');
$date_object = DateTime::createFromFormat('!Y-m-d', $selected_date);
$valid_date = $date_object && $date_object->format('Y-m-d') === $selected_date;
$slot_bounds = explode(' - ', $selected_slot);
$slot_start = count($slot_bounds) === 2
    ? DateTimeImmutable::createFromFormat('!Y-m-d h:i A', $today . ' ' . $slot_bounds[0], $attendance_timezone)
    : false;
$slot_end = count($slot_bounds) === 2
    ? DateTimeImmutable::createFromFormat('!Y-m-d h:i A', $today . ' ' . $slot_bounds[1], $attendance_timezone)
    : false;
$slot_is_current = $selected_date === $today
    && $slot_start instanceof DateTimeImmutable
    && $slot_end instanceof DateTimeImmutable
    && $now >= $slot_start
    && $now < $slot_end;
$assigned_subject_ids = array_map('intval', array_column($assigned_subjects, 'id'));
$subject_is_assigned = in_array($selected_subject_id, $assigned_subject_ids, true);

$enrolled_students = [];
$existing_attendance = [];
$session_teacher_id = null;
$pending_request = null;
$session_owned_by_teacher = false;

if ($subject_is_assigned) {
    $stmt = $pdo->prepare("
        SELECT u.id, u.roll_no, u.full_name, u.email, d.code AS dept_code
        FROM users u
        JOIN subject_student ss ON u.id = ss.student_id
        LEFT JOIN departments d ON u.department_id = d.id
        WHERE ss.subject_id = :subj AND u.role = 'student'
        ORDER BY u.roll_no ASC, u.full_name ASC
    ");
    $stmt->execute([':subj' => $selected_subject_id]);
    $enrolled_students = $stmt->fetchAll();

    if ($valid_date && in_array($selected_slot, $standard_time_slots, true)) {
        $stmt = $pdo->prepare("
            SELECT student_id, teacher_id, status, remarks, created_at
            FROM attendance
            WHERE subject_id = :subj AND attendance_date = :att_date AND time_slot = :slot
            ORDER BY student_id
        ");
        $stmt->execute([
            ':subj' => $selected_subject_id,
            ':att_date' => $selected_date,
            ':slot' => $selected_slot
        ]);
        foreach ($stmt->fetchAll() as $record) {
            $existing_attendance[(int)$record['student_id']] = $record;
            if ($session_teacher_id === null) {
                $session_teacher_id = (int)$record['teacher_id'];
            } elseif ($session_teacher_id !== (int)$record['teacher_id']) {
                $session_teacher_id = 0;
            }
        }
        $session_owned_by_teacher = $existing_attendance && $session_teacher_id === (int)$teacher_id;

        if ($existing_attendance) {
            $record_student_ids = array_keys($existing_attendance);
            $placeholders = implode(',', array_fill(0, count($record_student_ids), '?'));
            $stmt = $pdo->prepare("
                SELECT u.id, u.roll_no, u.full_name, u.email, d.code AS dept_code
                FROM users u
                LEFT JOIN departments d ON u.department_id = d.id
                WHERE u.role = 'student' AND u.id IN ({$placeholders})
                ORDER BY u.roll_no ASC, u.full_name ASC
            ");
            $stmt->execute($record_student_ids);
            $enrolled_students = $stmt->fetchAll();
        }

        if ($session_owned_by_teacher) {
            $stmt = $pdo->prepare("
                SELECT id, status
                FROM attendance_change_requests
                WHERE teacher_id = :teacher_id AND subject_id = :subject_id
                    AND attendance_date = :attendance_date AND time_slot = :time_slot
                ORDER BY id DESC LIMIT 1
            ");
            $stmt->execute([
                ':teacher_id' => $teacher_id,
                ':subject_id' => $selected_subject_id,
                ':attendance_date' => $selected_date,
                ':time_slot' => $selected_slot,
            ]);
            $pending_request = $stmt->fetch() ?: null;
        }
    }
}

// Handle Attendance Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['submit_attendance']) || isset($_POST['submit_change_request']))) {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!verify_csrf_token($csrf)) {
        set_flash("Invalid security token.", "danger");
        header("Location: take_attendance.php?subject_id={$selected_subject_id}&attendance_date={$selected_date}&time_slot=" . urlencode($selected_slot));
        exit;
    }

    $attendance_data = $_POST['attendance'] ?? [];
    $remarks_data    = $_POST['remarks'] ?? [];

    if (!$subject_is_assigned || !$valid_date || !in_array($selected_slot, $standard_time_slots, true)) {
        set_flash("Choose an assigned subject, a valid date, and a valid class time slot.", "danger");
    } elseif (isset($_POST['submit_attendance']) && !$slot_is_current) {
        set_flash("Attendance can be submitted only during the selected class time today.", "danger");
    } elseif (empty($attendance_data)) {
        set_flash("No attendance data was submitted.", "warning");
    } else {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                SELECT student_id, teacher_id
                FROM attendance
                WHERE subject_id = :subject_id AND attendance_date = :attendance_date AND time_slot = :time_slot
                FOR UPDATE
            ");
            $stmt->execute([
                ':subject_id' => $selected_subject_id,
                ':attendance_date' => $selected_date,
                ':time_slot' => $selected_slot,
            ]);
            $session_records = $stmt->fetchAll();

            if (isset($_POST['submit_attendance'])) {
                if ($session_records) {
                    throw new UnexpectedValueException("Attendance for this subject and time slot has already been taken. Submit a change request if a correction is needed.");
                }

                $enrolled_ids = array_map('intval', array_column($enrolled_students, 'id'));
                $submitted_ids = array_map('intval', array_keys($attendance_data));
                sort($enrolled_ids);
                sort($submitted_ids);
                if (!$enrolled_ids || $enrolled_ids !== $submitted_ids) {
                    throw new UnexpectedValueException("Submit attendance for every enrolled student exactly once.");
                }

                $stmt = $pdo->prepare("
                    INSERT INTO attendance (student_id, subject_id, teacher_id, attendance_date, time_slot, status, remarks)
                    VALUES (:student_id, :subject_id, :teacher_id, :attendance_date, :time_slot, :status, :remarks)
                ");
                foreach ($attendance_data as $student_id => $status) {
                    if (!in_array($status, ['Present', 'Absent', 'Late'], true)) {
                        throw new UnexpectedValueException("An invalid attendance status was submitted.");
                    }
                    $remark = $remarks_data[$student_id] ?? '';
                    if (!is_scalar($remark)) {
                        throw new UnexpectedValueException("An invalid student remark was submitted.");
                    }
                    $stmt->execute([
                        ':student_id' => (int)$student_id,
                        ':subject_id' => $selected_subject_id,
                        ':teacher_id' => $teacher_id,
                        ':attendance_date' => $selected_date,
                        ':time_slot' => $selected_slot,
                        ':status' => $status,
                        ':remarks' => clean_input($remark),
                    ]);
                }
                $pdo->commit();
                set_flash("Attendance successfully recorded for " . count($attendance_data) . " students. This session is now locked for teachers.", "success");
            } else {
                $record_ids = array_map('intval', array_column($session_records, 'student_id'));
                $submitted_ids = array_map('intval', array_keys($attendance_data));
                $session_teacher_ids = array_unique(array_map('intval', array_column($session_records, 'teacher_id')));
                sort($record_ids);
                sort($submitted_ids);
                if (!$session_records || count($session_teacher_ids) !== 1 || reset($session_teacher_ids) !== (int)$teacher_id) {
                    throw new UnexpectedValueException("You can request changes only for attendance sessions you recorded.");
                }
                if ($record_ids !== $submitted_ids) {
                    throw new UnexpectedValueException("The proposed changes must include the complete attendance session.");
                }

                $stmt = $pdo->prepare("
                    SELECT id FROM attendance_change_requests
                    WHERE teacher_id = :teacher_id AND subject_id = :subject_id
                        AND attendance_date = :attendance_date AND time_slot = :time_slot
                        AND status = 'pending'
                    FOR UPDATE
                ");
                $stmt->execute([
                    ':teacher_id' => $teacher_id,
                    ':subject_id' => $selected_subject_id,
                    ':attendance_date' => $selected_date,
                    ':time_slot' => $selected_slot,
                ]);
                if ($stmt->fetch()) {
                    throw new UnexpectedValueException("An admin review request is already pending for this session.");
                }

                $reason_input = $_POST['reason'] ?? '';
                if (!is_string($reason_input)) {
                    throw new UnexpectedValueException("An invalid correction reason was submitted.");
                }
                $reason = clean_input($reason_input);
                if ($reason === '') {
                    throw new UnexpectedValueException("Explain why the attendance needs to be changed.");
                }

                $changes = [];
                foreach ($attendance_data as $student_id => $status) {
                    if (!in_array($status, ['Present', 'Absent', 'Late'], true)) {
                        throw new UnexpectedValueException("An invalid attendance status was submitted.");
                    }
                    $remark = $remarks_data[$student_id] ?? '';
                    if (!is_scalar($remark)) {
                        throw new UnexpectedValueException("An invalid student remark was submitted.");
                    }
                    $changes[(int)$student_id] = [
                        'status' => $status,
                        'remarks' => clean_input($remark),
                    ];
                }
                $stmt = $pdo->prepare("
                    INSERT INTO attendance_change_requests
                        (teacher_id, subject_id, attendance_date, time_slot, reason, requested_changes)
                    VALUES (:teacher_id, :subject_id, :attendance_date, :time_slot, :reason, :requested_changes)
                ");
                $stmt->execute([
                    ':teacher_id' => $teacher_id,
                    ':subject_id' => $selected_subject_id,
                    ':attendance_date' => $selected_date,
                    ':time_slot' => $selected_slot,
                    ':reason' => $reason,
                    ':requested_changes' => json_encode($changes, JSON_THROW_ON_ERROR),
                ]);
                $pdo->commit();
                set_flash("Attendance correction request submitted. The saved attendance will remain unchanged until an admin approves it.", "success");
            }
        } catch (PDOException | UnexpectedValueException | JsonException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash("Could not save attendance: " . $e->getMessage(), "danger");
        }

        header("Location: take_attendance.php?subject_id={$selected_subject_id}&attendance_date={$selected_date}&time_slot=" . urlencode($selected_slot));
        exit;
    }
}

$has_existing_attendance = !empty($existing_attendance);
$can_submit_attendance = !$has_existing_attendance && $slot_is_current && $valid_date && in_array($selected_slot, $standard_time_slots, true);
$can_request_change = $session_owned_by_teacher && (!$pending_request || $pending_request['status'] !== 'pending');
$form_is_editable = $can_submit_attendance || $can_request_change;

require_once __DIR__ . '/../includes/header.php';
?>

<div class="container-fluid px-0">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
        <div>
            <h3 class="fw-bold text-slate-900 mb-1">Take Class Attendance</h3>
            <p class="text-muted mb-0">Record each class session once, on its attendance date. Corrections require admin approval.</p>
        </div>
        <div>
            <a href="view_attendance.php?subject_id=<?= $selected_subject_id ?>" class="btn btn-outline-primary">
                <i class="bi bi-file-earmark-spreadsheet me-1"></i> View Subject Reports
            </a>
        </div>
    </div>

    <?php if (empty($assigned_subjects)): ?>
        <div class="alert alert-warning shadow-sm">
            <i class="bi bi-exclamation-circle-fill me-2 fs-5"></i>
            You are not assigned to any subjects yet. Please contact the administrator.
        </div>
    <?php elseif (!$subject_is_assigned): ?>
        <div class="alert alert-danger shadow-sm">You are not assigned to the selected subject.</div>
    <?php else: ?>

        <!-- Class Session Parameters Form -->
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-white fw-bold">
                <i class="bi bi-sliders text-primary me-2"></i>Class Session Configuration
            </div>
            <div class="card-body">
                <form action="take_attendance.php" method="GET" class="row g-3 align-items-end">
                    <div class="col-md-5">
                        <label class="form-label fw-semibold small">Subject <span class="text-danger">*</span></label>
                        <select name="subject_id" class="form-select" onchange="this.form.submit()">
                            <?php foreach ($assigned_subjects as $s): ?>
                                <option value="<?= $s['id'] ?>" <?= $s['id'] == $selected_subject_id ? 'selected' : '' ?>>
                                    <?= e($s['subject_code']) ?> - <?= e($s['subject_name']) ?> (<?= e($s['dept_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-3">
                        <label class="form-label fw-semibold small">Attendance Date <span class="text-danger">*</span></label>
                        <input type="date" name="attendance_date" class="form-control" value="<?= e($selected_date) ?>" max="<?= e($today) ?>" onchange="this.form.submit()">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-semibold small">Time Slot <span class="text-danger">*</span></label>
                        <select name="time_slot" class="form-select" onchange="this.form.submit()">
                            <?php foreach ($standard_time_slots as $slot): ?>
                                <option value="<?= e($slot) ?>" <?= $slot === $selected_slot ? 'selected' : '' ?>><?= e($slot) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>
            </div>
        </div>

        <?php if (!$valid_date): ?>
            <div class="alert alert-danger mb-4">The selected attendance date is invalid.</div>
        <?php elseif ($has_existing_attendance && !$session_owned_by_teacher): ?>
            <div class="alert alert-warning mb-4">
                <i class="bi bi-lock-fill me-2"></i>This session was already recorded by another teacher. It is view-only.
            </div>
        <?php elseif ($pending_request && $pending_request['status'] === 'pending'): ?>
            <div class="alert alert-warning mb-4">
                <i class="bi bi-hourglass-split me-2"></i>A change request is awaiting admin approval. The saved attendance remains unchanged.
            </div>
        <?php elseif ($pending_request && $pending_request['status'] === 'rejected'): ?>
            <div class="alert alert-danger mb-4">
                <i class="bi bi-x-circle me-2"></i>The latest change request was rejected. You may submit a new request with an explanation.
            </div>
        <?php elseif ($has_existing_attendance): ?>
            <div class="alert alert-info mb-4">
                <i class="bi bi-shield-check me-2"></i>Attendance was already submitted for this session. Changes are proposals only and will not take effect until an admin approves them.
            </div>
        <?php elseif (!$has_existing_attendance && $selected_date === $today && !$slot_is_current): ?>
            <div class="alert alert-warning mb-4">
                <i class="bi bi-clock-history me-2"></i>New attendance can be submitted only during the selected class time today.
            </div>
        <?php elseif ($selected_date !== $today): ?>
            <div class="alert alert-warning mb-4">
                <i class="bi bi-calendar-x me-2"></i>Teachers can take new attendance only today (<?= e(format_date($today)) ?>) and during the selected class time. Past or future dates are view-only.
            </div>
        <?php endif; ?>

        <!-- Attendance Sheet Card -->
        <div class="card shadow-sm">
            <form action="take_attendance.php" method="POST">
                <?= csrf_input() ?>
                <input type="hidden" name="subject_id" value="<?= $selected_subject_id ?>">
                <input type="hidden" name="attendance_date" value="<?= e($selected_date) ?>">
                <input type="hidden" name="time_slot" value="<?= e($selected_slot) ?>">

                <div class="card-header bg-white d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                    <div class="d-flex align-items-center gap-2">
                        <span class="fw-bold fs-6">
                            <i class="bi bi-clipboard-check text-primary me-1"></i>
                            Roster (<?= count($enrolled_students) ?> Enrolled Students)
                        </span>
                    </div>

                    <?php if (!empty($enrolled_students)): ?>
                        <!-- Quick Mark Actions -->
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <span class="small text-muted fw-semibold me-1">Quick Actions:</span>
                            <button type="button" id="markAllPresent" class="btn btn-sm btn-outline-success" <?= !$form_is_editable ? 'disabled' : '' ?>>
                                <i class="bi bi-check-all me-1"></i> Mark All Present
                            </button>
                            <button type="button" id="markAllLate" class="btn btn-sm btn-outline-warning" <?= !$form_is_editable ? 'disabled' : '' ?>>
                                <i class="bi bi-clock-history me-1"></i> Mark All Late
                            </button>
                            <button type="button" id="markAllAbsent" class="btn btn-sm btn-outline-danger" <?= !$form_is_editable ? 'disabled' : '' ?>>
                                <i class="bi bi-x-circle me-1"></i> Mark All Absent
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="card-body p-0">
                    <?php if (empty($enrolled_students)): ?>
                        <div class="p-4 text-center text-muted">
                            <i class="bi bi-people fs-2 text-secondary d-block mb-2"></i>
                            No students are currently enrolled in this subject. Please ask the administrator to enroll students.
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th style="width: 120px;">Roll No</th>
                                        <th>Student Details</th>
                                        <th style="width: 320px;" class="text-center">Attendance Status</th>
                                        <th style="width: 250px;">Remarks</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($enrolled_students as $idx => $st): 
                                        $sid = $st['id'];
                                        $current_status = $existing_attendance[$sid]['status'] ?? 'Present';
                                        $current_remark = $existing_attendance[$sid]['remarks'] ?? '';
                                    ?>
                                        <tr class="<?= $current_status === 'Present' ? 'table-success table-opacity-10' : ($current_status === 'Absent' ? 'table-danger table-opacity-10' : 'table-warning table-opacity-10') ?>">
                                            <td>
                                                <span class="badge bg-light text-dark border fw-semibold"><?= e($st['roll_no']) ?></span>
                                            </td>
                                            <td>
                                                <div class="d-flex align-items-center gap-2">
                                                    <div class="avatar-circle" style="background-color: #e0f2fe; color: #0369a1; width: 32px; height: 32px; font-size: 0.75rem;">
                                                        <?= strtoupper(substr($st['full_name'], 0, 1)) ?>
                                                    </div>
                                                    <div>
                                                        <div class="fw-bold"><?= e($st['full_name']) ?></div>
                                                        <small class="text-muted"><?= e($st['email']) ?></small>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="text-center">
                                                <div class="btn-group attendance-toggle-group w-100" role="group" aria-label="Attendance Status for <?= e($st['roll_no']) ?>">
                                                    <!-- Present Radio -->
                                                    <input type="radio" class="btn-check attendance-radio" 
                                                        name="attendance[<?= $sid ?>]" 
                                                        id="status_present_<?= $sid ?>" 
                                                        value="Present" 
                                                        autocomplete="off" 
                                                        <?= $current_status === 'Present' ? 'checked' : '' ?>
                                                        <?= !$form_is_editable ? 'disabled' : '' ?>>
                                                    <label class="btn btn-outline-success btn-sm py-1.5 fw-semibold" for="status_present_<?= $sid ?>">
                                                        <i class="bi bi-check-lg"></i> Present
                                                    </label>

                                                    <!-- Late Radio -->
                                                    <input type="radio" class="btn-check attendance-radio" 
                                                        name="attendance[<?= $sid ?>]" 
                                                        id="status_late_<?= $sid ?>" 
                                                        value="Late" 
                                                        autocomplete="off" 
                                                        <?= $current_status === 'Late' ? 'checked' : '' ?>
                                                        <?= !$form_is_editable ? 'disabled' : '' ?>>
                                                    <label class="btn btn-outline-warning btn-sm py-1.5 fw-semibold" for="status_late_<?= $sid ?>">
                                                        <i class="bi bi-clock"></i> Late
                                                    </label>

                                                    <!-- Absent Radio -->
                                                    <input type="radio" class="btn-check attendance-radio" 
                                                        name="attendance[<?= $sid ?>]" 
                                                        id="status_absent_<?= $sid ?>" 
                                                        value="Absent" 
                                                        autocomplete="off" 
                                                        <?= $current_status === 'Absent' ? 'checked' : '' ?>
                                                        <?= !$form_is_editable ? 'disabled' : '' ?>>
                                                    <label class="btn btn-outline-danger btn-sm py-1.5 fw-semibold" for="status_absent_<?= $sid ?>">
                                                        <i class="bi bi-x-lg"></i> Absent
                                                    </label>
                                                </div>
                                            </td>
                                            <td>
                                                <input type="text" 
                                                    name="remarks[<?= $sid ?>]" 
                                                    class="form-control form-control-sm" 
                                                    placeholder=" " 
                                                    value="<?= e($current_remark) ?>"
                                                    <?= !$form_is_editable ? 'disabled' : '' ?>>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <?php if ($form_is_editable): ?>
                            <div class="p-3 bg-light border-top d-flex justify-content-between align-items-center">
                                <div class="flex-grow-1 me-3">
                                    <?php if ($can_request_change): ?>
                                        <label for="reason" class="form-label small fw-semibold mb-1">Reason for correction <span class="text-danger">*</span></label>
                                        <textarea id="reason" name="reason" class="form-control form-control-sm" rows="2" maxlength="2000" required placeholder="Explain why these attendance records need correction"></textarea>
                                    <?php else: ?>
                                        <span class="text-muted small"><i class="bi bi-info-circle me-1"></i>Submit today's roll call once. Saved records cannot be changed directly.</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($can_request_change): ?>
                                    <button type="submit" name="submit_change_request" value="1" class="btn btn-warning px-4 py-2 fw-semibold shadow-sm">
                                        <i class="bi bi-send me-1"></i> Request Admin Approval
                                    </button>
                                <?php else: ?>
                                    <button type="submit" name="submit_attendance" value="1" class="btn btn-primary px-4 py-2 fw-semibold shadow-sm">
                                        <i class="bi bi-check2-circle me-1"></i> Save Attendance Once
                                    </button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
