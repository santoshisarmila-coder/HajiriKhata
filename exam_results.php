<?php
/**
 * Role-scoped exam result upload and viewing.
 */

$page_title = 'Exam Results';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/helpers.php';

require_role(['admin', 'teacher', 'student']);
$user = current_user();
$role = $user['role'];
$user_id = (int)$user['id'];
$form_error = '';
$load_error = '';
$subjects = [];
$students = [];
$results = [];
$posted_exam_name = isset($_POST['exam_name']) && is_scalar($_POST['exam_name']) ? trim((string)$_POST['exam_name']) : '';
$posted_exam_date = isset($_POST['exam_date']) && is_scalar($_POST['exam_date']) ? trim((string)$_POST['exam_date']) : '';
$posted_max_marks = isset($_POST['max_marks']) && is_scalar($_POST['max_marks']) ? trim((string)$_POST['max_marks']) : '';

try {
    if ($role === 'teacher') {
        $stmt = $pdo->prepare("
            SELECT s.id, s.subject_code, s.subject_name
            FROM subjects s
            JOIN subject_teacher st ON st.subject_id = s.id
            WHERE st.teacher_id = :teacher_id
            ORDER BY s.subject_code
        ");
        $stmt->execute([':teacher_id' => $user_id]);
        $subjects = $stmt->fetchAll();
    } elseif ($role === 'student') {
        $stmt = $pdo->prepare("
            SELECT s.id, s.subject_code, s.subject_name
            FROM subjects s
            JOIN subject_student ss ON ss.subject_id = s.id
            WHERE ss.student_id = :student_id
            ORDER BY s.subject_code
        ");
        $stmt->execute([':student_id' => $user_id]);
        $subjects = $stmt->fetchAll();
    } else {
        $subjects = $pdo->query("
            SELECT id, subject_code, subject_name
            FROM subjects
            ORDER BY subject_code
        ")->fetchAll();
    }

    if ($role === 'admin') {
        $students = $pdo->query("
            SELECT id, roll_no, full_name
            FROM users
            WHERE role = 'student'
            ORDER BY roll_no, full_name
        ")->fetchAll();
    }
} catch (PDOException $e) {
    error_log('Exam result filters could not be loaded: ' . $e->getMessage());
    $load_error = 'Exam result data could not be loaded. Please try again later.';
}

$subject_ids = array_map(static function ($subject) {
    return (int)$subject['id'];
}, $subjects);
$requested_subject_value = $_GET['subject_id'] ?? $_POST['subject_id'] ?? 0;
$requested_subject_id = is_scalar($requested_subject_value) ? max(0, (int)$requested_subject_value) : 0;
$selected_subject_id = $requested_subject_id;
$posted_marks = isset($_POST['marks']) && is_array($_POST['marks']) ? $_POST['marks'] : [];

if ($role === 'teacher') {
    if (!in_array($selected_subject_id, $subject_ids, true)) {
        $selected_subject_id = $subject_ids[0] ?? 0;
    }
} elseif ($role === 'student' && $selected_subject_id > 0 && !in_array($selected_subject_id, $subject_ids, true)) {
    $selected_subject_id = 0;
}

$selected_student_value = $_GET['student_id'] ?? 0;
$selected_student_id = $role === 'admin' && is_scalar($selected_student_value)
    ? max(0, (int)$selected_student_value)
    : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($role !== 'teacher') {
        http_response_code(403);
        $form_error = 'Only teachers can upload exam results.';
    } elseif (!verify_csrf_token(isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null)) {
        http_response_code(400);
        $form_error = 'The form expired or could not be verified. Reload the page and try again.';
    } else {
        $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
        $exam_name = $posted_exam_name;
        $exam_date = $posted_exam_date;
        $max_marks_input = $posted_max_marks;
        $post_subject_value = $_POST['subject_id'] ?? 0;
        $post_subject_id = is_scalar($post_subject_value) ? max(0, (int)$post_subject_value) : 0;
        $max_marks = 0.0;
        $scores = [];

        if (!in_array($post_subject_id, $subject_ids, true)) {
            $form_error = 'Select a subject assigned to you.';
        } elseif ($exam_name === '' || strlen($exam_name) > 100) {
            $form_error = 'Enter an exam name up to 100 characters long.';
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $exam_date)
            || !($parsed_date = DateTimeImmutable::createFromFormat('!Y-m-d', $exam_date))
            || $parsed_date->format('Y-m-d') !== $exam_date) {
            $form_error = 'Enter a valid exam date.';
        } elseif (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/', $max_marks_input)
            || (float)$max_marks_input <= 0
            || (float)$max_marks_input > 999999.99) {
            $form_error = 'Maximum marks must be greater than zero and have no more than two decimal places.';
        } elseif (!in_array($action, ['manual', 'csv'], true)) {
            $form_error = 'Choose either manual marks entry or CSV import.';
        } else {
            $max_marks = (float)$max_marks_input;
            $stmt = $pdo->prepare("
                SELECT u.id, u.roll_no, u.full_name
                FROM users u
                JOIN subject_student ss ON ss.student_id = u.id
                WHERE ss.subject_id = :subject_id AND u.role = 'student'
                ORDER BY u.roll_no, u.full_name
            ");
            $stmt->execute([':subject_id' => $post_subject_id]);
            $roster = $stmt->fetchAll();
            $students_by_id = [];
            $students_by_roll = [];
            foreach ($roster as $student) {
                $student_id = (int)$student['id'];
                $students_by_id[$student_id] = $student;
                if ($student['roll_no'] !== null && trim($student['roll_no']) !== '') {
                    $students_by_roll[strtolower(trim($student['roll_no']))] = $student_id;
                }
            }

            if (!$roster) {
                $form_error = 'There are no enrolled students for this subject.';
            } elseif ($action === 'manual') {
                $submitted_marks = $_POST['marks'] ?? null;
                if (!is_array($submitted_marks)) {
                    $form_error = 'Enter marks for at least one enrolled student.';
                } else {
                    foreach ($submitted_marks as $student_id => $mark_input) {
                        if (!ctype_digit((string)$student_id) || !isset($students_by_id[(int)$student_id])) {
                            $form_error = 'The submitted marks include a student who is not enrolled in this subject.';
                            break;
                        }
                        if (!is_scalar($mark_input)) {
                            $form_error = 'Enter a valid numeric mark for each student.';
                            break;
                        }
                        $mark_input = trim((string)$mark_input);
                        if ($mark_input === '') {
                            continue;
                        }
                        if (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/', $mark_input)
                            || (float)$mark_input > $max_marks) {
                            $form_error = 'Marks must be numeric, non-negative, and no greater than the maximum marks.';
                            break;
                        }
                        $scores[(int)$student_id] = (float)$mark_input;
                    }
                    if ($form_error === '' && !$scores) {
                        $form_error = 'Enter marks for at least one enrolled student.';
                    }
                }
            } else {
                $file = $_FILES['results_csv'] ?? null;
                if (!is_array($file)
                    || !isset($file['name'], $file['tmp_name'], $file['size'], $file['error'])
                    || !is_string($file['name'])
                    || !is_string($file['tmp_name'])
                    || !is_numeric($file['size'])
                    || !is_int($file['error'])
                    || $file['error'] !== UPLOAD_ERR_OK) {
                    $form_error = 'Choose a CSV file to import.';
                } elseif (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'csv'
                    || (int)$file['size'] > 2 * 1024 * 1024
                    || !is_uploaded_file($file['tmp_name'])) {
                    $form_error = 'Choose a valid CSV file no larger than 2 MB.';
                } else {
                    $handle = fopen($file['tmp_name'], 'rb');
                    if ($handle === false) {
                        $form_error = 'The uploaded CSV file could not be read.';
                    } else {
                        $header = fgetcsv($handle, 0, ',', '"', '\\');
                        if (is_array($header) && isset($header[0])) {
                            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]);
                            $header = array_map(static function ($value) {
                                return strtolower(trim((string)$value));
                            }, $header);
                        }

                        if ($header !== ['roll_no', 'marks_obtained']) {
                            $form_error = 'CSV must start with exactly these columns: roll_no,marks_obtained.';
                        } else {
                            $line_number = 1;
                            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                                $line_number++;
                                if (count($row) === 1 && trim((string)$row[0]) === '') {
                                    continue;
                                }
                                if (count($row) !== 2) {
                                    $form_error = 'CSV row ' . $line_number . ' must contain a roll number and marks.';
                                    break;
                                }
                                $roll_no = strtolower(trim((string)$row[0]));
                                if ($roll_no === '' || !isset($students_by_roll[$roll_no])) {
                                    $form_error = 'CSV row ' . $line_number . ' has a blank or unrecognized roll number.';
                                    break;
                                }
                                $student_id = $students_by_roll[$roll_no];
                                if (isset($scores[$student_id])) {
                                    $form_error = 'CSV contains a duplicate roll number on row ' . $line_number . '.';
                                    break;
                                }
                                $mark_input = trim((string)$row[1]);
                                if (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/', $mark_input)
                                    || (float)$mark_input > $max_marks) {
                                    $form_error = 'CSV row ' . $line_number . ' has marks outside the valid range.';
                                    break;
                                }
                                $scores[$student_id] = (float)$mark_input;
                            }
                            if ($form_error === '' && !$scores) {
                                $form_error = 'The CSV file does not contain any student marks.';
                            }
                        }
                        fclose($handle);
                    }
                }
            }

            if ($form_error === '') {
                try {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("
                        SELECT id
                        FROM exams
                        WHERE subject_id = :subject_id
                          AND exam_name = :exam_name
                          AND exam_date = :exam_date
                        FOR UPDATE
                    ");
                    $stmt->execute([
                        ':subject_id' => $post_subject_id,
                        ':exam_name' => $exam_name,
                        ':exam_date' => $exam_date
                    ]);
                    $existing_exam_id = $stmt->fetchColumn();

                    if ($existing_exam_id) {
                        $stmt = $pdo->prepare("
                            SELECT MAX(marks_obtained)
                            FROM exam_results
                            WHERE exam_id = :exam_id
                        ");
                        $stmt->execute([':exam_id' => $existing_exam_id]);
                        $highest_existing_mark = $stmt->fetchColumn();
                        if ($highest_existing_mark !== false
                            && $highest_existing_mark !== null
                            && (float)$highest_existing_mark > $max_marks) {
                            $form_error = 'Maximum marks cannot be lowered below an already recorded student score.';
                        } else {
                            $stmt = $pdo->prepare("
                                UPDATE exams
                                SET max_marks = :max_marks, uploaded_by = :uploaded_by
                                WHERE id = :exam_id
                            ");
                            $stmt->execute([
                                ':max_marks' => $max_marks,
                                ':uploaded_by' => $user_id,
                                ':exam_id' => $existing_exam_id
                            ]);
                            $exam_id = (int)$existing_exam_id;
                        }
                    } else {
                        $stmt = $pdo->prepare("
                            INSERT INTO exams (subject_id, exam_name, exam_date, max_marks, uploaded_by)
                            VALUES (:subject_id, :exam_name, :exam_date, :max_marks, :uploaded_by)
                        ");
                        $stmt->execute([
                            ':subject_id' => $post_subject_id,
                            ':exam_name' => $exam_name,
                            ':exam_date' => $exam_date,
                            ':max_marks' => $max_marks,
                            ':uploaded_by' => $user_id
                        ]);
                        $exam_id = (int)$pdo->lastInsertId();
                    }

                    if ($form_error === '') {
                        $stmt = $pdo->prepare("
                            INSERT INTO exam_results (exam_id, student_id, marks_obtained)
                            VALUES (:exam_id, :student_id, :marks_obtained)
                            ON DUPLICATE KEY UPDATE marks_obtained = VALUES(marks_obtained)
                        ");
                        foreach ($scores as $student_id => $mark) {
                            $stmt->execute([
                                ':exam_id' => $exam_id,
                                ':student_id' => $student_id,
                                ':marks_obtained' => $mark
                            ]);
                        }
                        $pdo->commit();
                        set_flash('Results saved for ' . count($scores) . ' student(s).', 'success');
                        header('Location: ' . BASE_URL . 'exam_results.php?subject_id=' . $post_subject_id);
                        exit;
                    }
                    $pdo->rollBack();
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Exam results could not be saved: ' . $e->getMessage());
                    $form_error = 'Results could not be saved. Check that the exam results migration has been applied, then try again.';
                }
            }
        }
    }
}

if ($role === 'teacher' && $selected_subject_id > 0) {
    $stmt = $pdo->prepare("
        SELECT u.id, u.roll_no, u.full_name
        FROM users u
        JOIN subject_student ss ON ss.student_id = u.id
        WHERE ss.subject_id = :subject_id AND u.role = 'student'
        ORDER BY u.roll_no, u.full_name
    ");
    $stmt->execute([':subject_id' => $selected_subject_id]);
    $students = $stmt->fetchAll();
}

if ($load_error === '') {
    try {
        $conditions = [];
        $params = [];
        if ($role === 'teacher') {
            $conditions[] = 'st.teacher_id = :teacher_id';
            $params[':teacher_id'] = $user_id;
        } elseif ($role === 'student') {
            $conditions[] = 'er.student_id = :student_id';
            $params[':student_id'] = $user_id;
        }
        if ($selected_subject_id > 0) {
            $conditions[] = 'e.subject_id = :subject_id';
            $params[':subject_id'] = $selected_subject_id;
        }
        if ($selected_student_id > 0 && $role === 'admin') {
            $conditions[] = 'er.student_id = :filter_student_id';
            $params[':filter_student_id'] = $selected_student_id;
        }
        $where_clause = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $teacher_join = $role === 'teacher'
            ? 'JOIN subject_teacher st ON st.subject_id = e.subject_id'
            : '';

        $stmt = $pdo->prepare("
            SELECT
                e.exam_name,
                e.exam_date,
                e.max_marks,
                s.subject_code,
                s.subject_name,
                u.roll_no,
                u.full_name AS student_name,
                er.marks_obtained,
                uploader.full_name AS uploader_name
            FROM exam_results er
            JOIN exams e ON e.id = er.exam_id
            JOIN subjects s ON s.id = e.subject_id
            JOIN users u ON u.id = er.student_id
            {$teacher_join}
            LEFT JOIN users uploader ON uploader.id = e.uploaded_by
            {$where_clause}
            ORDER BY e.exam_date DESC, s.subject_code, u.roll_no, u.full_name
        ");
        $stmt->execute($params);
        $results = $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log('Exam results could not be loaded: ' . $e->getMessage());
        $load_error = 'Exam results could not be loaded. Check that the exam results migration has been applied.';
    }
}

$format_marks = static function ($value): string {
    return rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.');
};

require_once __DIR__ . '/includes/header.php';
?>

<div class="container-fluid px-0">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-3">
        <div>
            <h3 class="fw-bold text-slate-900 mb-1">Exam Results</h3>
            <?php if ($role === 'student'): ?>
                <p class="text-muted mb-0">View your own published exam scores.</p>
            <?php elseif ($role === 'admin'): ?>
                <p class="text-muted mb-0">View exam results for students across the system.</p>
            <?php else: ?>
                <p class="text-muted mb-0">Enter marks or import a CSV for students enrolled in your assigned subjects.</p>
            <?php endif; ?>
        </div>
        <?php if ($results): ?>
            <button type="button" class="btn btn-outline-dark no-print" onclick="window.print()">
                <i class="bi bi-printer me-1"></i> Print Results
            </button>
        <?php endif; ?>
    </div>

    <?php if ($form_error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= e($form_error) ?></div>
    <?php endif; ?>
    <?php if ($load_error !== ''): ?>
        <div class="alert alert-warning" role="alert"><?= e($load_error) ?></div>
    <?php endif; ?>

    <?php if ($role === 'teacher'): ?>
        <?php if ($subjects): ?>
            <div class="card shadow-sm mb-4 no-print">
                <div class="card-body">
                    <form method="get" action="<?= BASE_URL ?>exam_results.php" class="row g-3 align-items-end">
                        <div class="col-md-8">
                            <label for="subject-filter" class="form-label fw-semibold">Assigned subject</label>
                            <select class="form-select" id="subject-filter" name="subject_id">
                                <?php foreach ($subjects as $subject): ?>
                                    <option value="<?= (int)$subject['id'] ?>" <?= (int)$subject['id'] === $selected_subject_id ? 'selected' : '' ?>>
                                        <?= e($subject['subject_code']) ?> - <?= e($subject['subject_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <button class="btn btn-outline-primary w-100" type="submit">Choose Subject</button>
                        </div>
                    </form>
                </div>
            </div>

            <?php if ($selected_subject_id > 0 && $students): ?>
                <div class="card shadow-sm mb-4 no-print">
                    <div class="card-header bg-white fw-bold">
                        <i class="bi bi-upload text-primary me-2"></i>Upload Exam Results
                    </div>
                    <div class="card-body">
                        <form method="post" action="<?= BASE_URL ?>exam_results.php?subject_id=<?= $selected_subject_id ?>" enctype="multipart/form-data">
                            <?= csrf_input() ?>
                            <input type="hidden" name="subject_id" value="<?= $selected_subject_id ?>">
                            <div class="row g-3 mb-4">
                                <div class="col-md-4">
                                    <label for="exam-name" class="form-label fw-semibold">Exam name</label>
                                    <input class="form-control" id="exam-name" name="exam_name" maxlength="100" required
                                               value="<?= e($posted_exam_name) ?>" placeholder="e.g. Midterm">
                                </div>
                                <div class="col-md-4">
                                    <label for="exam-date" class="form-label fw-semibold">Exam date</label>
                                    <input class="form-control" type="date" id="exam-date" name="exam_date" required
                                           value="<?= e($posted_exam_date !== '' ? $posted_exam_date : date('Y-m-d')) ?>">
                                </div>
                                <div class="col-md-4">
                                    <label for="max-marks" class="form-label fw-semibold">Maximum marks</label>
                                    <input class="form-control" type="number" id="max-marks" name="max_marks" min="0.01" max="999999.99" step="0.01" required
                                           value="<?= e($posted_max_marks) ?>" placeholder="e.g. 100">
                                </div>
                            </div>

                            <div class="border rounded p-3 mb-3">
                                <h6 class="fw-bold">Enter marks manually</h6>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead>
                                            <tr><th>Roll number</th><th>Student</th><th style="width: 220px">Marks obtained</th></tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($students as $student): ?>
                                                <tr>
                                                    <td><?= e($student['roll_no'] ?? '-') ?></td>
                                                    <td><?= e($student['full_name']) ?></td>
                                                    <td>
                                                        <input class="form-control form-control-sm" type="number"
                                                               name="marks[<?= (int)$student['id'] ?>]" min="0" max="999999.99" step="0.01"
                                                               value="<?= e(isset($posted_marks[$student['id']]) && is_scalar($posted_marks[$student['id']]) ? $posted_marks[$student['id']] : '') ?>"
                                                               aria-label="Marks for <?= e($student['full_name']) ?>">
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <button class="btn btn-primary mt-3" type="submit" name="action" value="manual">
                                    <i class="bi bi-check2-circle me-1"></i> Save Entered Marks
                                </button>
                            </div>

                            <div class="border rounded p-3">
                                <h6 class="fw-bold">Import CSV Report</h6>
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-8">
                                        <label for="results-csv" class="form-label">CSV file</label>
                                        <input class="form-control" type="file" id="results-csv" name="results_csv" accept=".csv,text/csv">
                                    </div>
                                    <div class="col-md-4">
                                        <button class="btn btn-outline-primary w-100" type="submit" name="action" value="csv">
                                            <i class="bi bi-file-earmark-arrow-up me-1"></i> Import CSV
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            <?php elseif ($selected_subject_id > 0): ?>
                <div class="alert alert-info no-print">Enroll students in this subject before uploading exam results.</div>
            <?php endif; ?>
        <?php else: ?>
            <div class="alert alert-info no-print">You have no assigned subjects, so there are no results to upload or view.</div>
        <?php endif; ?>
    <?php elseif ($role === 'admin'): ?>
        <div class="card shadow-sm mb-4 no-print">
            <div class="card-body">
                <form method="get" action="<?= BASE_URL ?>exam_results.php" class="row g-3 align-items-end">
                    <div class="col-md-5">
                        <label for="subject-filter" class="form-label fw-semibold">Subject</label>
                        <select class="form-select" id="subject-filter" name="subject_id">
                            <option value="0">All subjects</option>
                            <?php foreach ($subjects as $subject): ?>
                                <option value="<?= (int)$subject['id'] ?>" <?= (int)$subject['id'] === $selected_subject_id ? 'selected' : '' ?>>
                                    <?= e($subject['subject_code']) ?> - <?= e($subject['subject_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label for="student-filter" class="form-label fw-semibold">Student</label>
                        <select class="form-select" id="student-filter" name="student_id">
                            <option value="0">All students</option>
                            <?php foreach ($students as $student): ?>
                                <option value="<?= (int)$student['id'] ?>" <?= (int)$student['id'] === $selected_student_id ? 'selected' : '' ?>>
                                    <?= e($student['roll_no'] ?? '-') ?> - <?= e($student['full_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button class="btn btn-primary w-100" type="submit"><i class="bi bi-funnel me-1"></i>Filter</button>
                    </div>
                </form>
            </div>
        </div>
    <?php elseif ($role === 'student' && $subjects): ?>
        <div class="card shadow-sm mb-4 no-print">
            <div class="card-body">
                <form method="get" action="<?= BASE_URL ?>exam_results.php" class="row g-3 align-items-end">
                    <div class="col-md-9">
                        <label for="subject-filter" class="form-label fw-semibold">Subject</label>
                        <select class="form-select" id="subject-filter" name="subject_id">
                            <option value="0">All subjects</option>
                            <?php foreach ($subjects as $subject): ?>
                                <option value="<?= (int)$subject['id'] ?>" <?= (int)$subject['id'] === $selected_subject_id ? 'selected' : '' ?>>
                                    <?= e($subject['subject_code']) ?> - <?= e($subject['subject_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button class="btn btn-primary w-100" type="submit"><i class="bi bi-funnel me-1"></i>Filter</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <div class="card shadow-sm">
        <div class="card-header bg-white fw-bold">
            <i class="bi bi-award text-primary me-2"></i>
            <?= $role === 'student' ? 'My Published Results' : 'Published Student Results' ?>
            <span class="badge bg-light text-dark border ms-2"><?= count($results) ?></span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <?php if ($role !== 'student'): ?><th>Student</th><?php endif; ?>
                            <th>Subject</th>
                            <th>Exam</th>
                            <th>Date</th>
                            <?php if ($role === 'student'): ?><th>Marks</th><?php else: ?><th>Marks</th><?php endif; ?>
                            <th>Percentage</th>
                            <?php if ($role === 'admin'): ?><th>Uploaded by</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$results): ?>
                            <tr>
                                <td colspan="<?= $role === 'admin' ? 7 : ($role === 'student' ? 5 : 6) ?>" class="text-center text-muted py-4">
                                    No exam results are available for this selection yet.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($results as $result): ?>
                                <?php $percentage = (float)$result['max_marks'] > 0
                                    ? round(((float)$result['marks_obtained'] / (float)$result['max_marks']) * 100, 1)
                                    : 0; ?>
                                <tr>
                                    <?php if ($role !== 'student'): ?>
                                        <td>
                                            <strong><?= e($result['student_name']) ?></strong>
                                            <div class="small text-muted"><?= e($result['roll_no'] ?? '-') ?></div>
                                        </td>
                                    <?php endif; ?>
                                    <td><strong><?= e($result['subject_code']) ?></strong><div class="small text-muted"><?= e($result['subject_name']) ?></div></td>
                                    <td><?= e($result['exam_name']) ?></td>
                                    <td><?= format_date($result['exam_date']) ?></td>
                                    <td><?= e($format_marks($result['marks_obtained'])) ?> / <?= e($format_marks($result['max_marks'])) ?></td>
                                    <td><span class="badge bg-primary-subtle text-primary"><?= e(number_format($percentage, 1)) ?>%</span></td>
                                    <?php if ($role === 'admin'): ?><td><?= e($result['uploader_name'] ?? 'Unavailable') ?></td><?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
