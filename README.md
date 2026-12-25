# HajiriKhata - College Attendance Management System

A full-stack, responsive, and secure **College Attendance Management System** built with modern PHP (PDO, OOP/Prepared Statements), MySQL, Bootstrap 5, HTML5, and JavaScript.

---

## 🌟 Key Features by Role

### 1. 🛡️ Administrator Module
- **Dashboard Analytics**: Real-time KPI metric cards (Total Students, Teachers, Subjects, Classes Conducted, Overall Attendance Percentage), attendance distribution charts (Chart.js), and attendance shortage warning alerts.
- **Academic Setup (CRUD)**:
  - **Departments**: Add, edit, and delete academic departments.
  - **Semesters**: Configure semesters (SEM-1, SEM-2, etc.).
  - **Subjects / Courses**: Define course codes, names, credit hours, department, and semester links.
- **User Management (CRUD)**:
  - **Teachers / Faculty**: Create and manage instructor profiles.
  - **Students**: Register students with Roll Numbers, Emails, Department, and Semester assignments.
- **Enrollment & Assignment**:
  - **Student Enrollment**: Bulk enrollment for existing students, or create and enroll a new student directly from a subject roster.
  - **Semester Details**: Click a semester to view its subjects and student roster together; add a subject directly from the overview with that semester preselected.
  - **Teacher Assignment**: Assign faculty instructors to specific subjects.
- **System-Wide Reports & Export**:
  - Filter attendance by Subject, Department, Student, Status, and Date Range.
  - Semester-wise attendance analytics with optional graphical comparison.
  - One-click **CSV Export** with UTF-8 BOM Excel compatibility.
  - Print-ready and PDF-friendly attendance summary sheets.
- **Attendance Change Requests**: Review teacher-submitted requests before any saved attendance is changed.
- **Exam Results**: View uploaded student scores across subjects and exams.

---

### 2. 👨‍🏫 Teacher / Faculty Module
- **Instructor Dashboard**: Overview of assigned subjects, total enrolled students, and recent class sessions.
- **Interactive Attendance Sheet (`take_attendance.php`)**:
  - Dynamic subject selector, current-date picker, and time slot dropdown.
  - **Quick Action Bar**: "Mark All Present", "Mark All Late", "Mark All Absent" buttons.
  - Status toggle buttons (Present, Late, Absent) per student with custom remarks.
  - Teachers can record each subject/time-slot attendance once, for the current date and only during that slot's actual time.
  - Saved attendance is read-only to teachers. Corrections are submitted with a reason and only applied after admin approval.
- **Subject-Level Analytics (`view_attendance.php`)**:
  - Cumulative attendance percentage per student across all teachers' records for the selected subject, with shortage warnings (< 75%).
  - Export subject records directly to CSV.
- **Semester Analytics (`semester_report.php`)**:
  - Compare session, student, and attendance-status totals plus attendance rates across semesters for assigned subjects, with an optional graph.
- **Exam Results (`exam_results.php`)**:
  - Enter marks for enrolled students or import a CSV with `roll_no,marks_obtained` columns for an assigned subject.
  - Teachers can upload results for their assigned subjects; they can view results for those subjects.

---

### 3. 🎓 Student Module
- **Student Dashboard (`dashboard.php`)**:
  - Overall aggregate attendance percentage.
  - Per-subject breakdown (Total Classes Conducted, Attended, Absent, Percentage).
  - **Threshold Shortage Alert**: Prominent warning banner if attendance in any subject or overall falls below 75%.
- **Date-by-Date Attendance History (`history.php`)**:
  - Complete historical log with timestamps, instructor names, status badges, and remarks.
  - Filter by subject, date range, or status (Present / Absent / Late).
- **Exam Results (`exam_results.php`)**:
  - View only the signed-in student's own published scores.

---

## 🗄️ Database Setup & Installation

### Prerequisites
- [XAMPP](https://www.apachefriends.org/) (Apache + MySQL/MariaDB + PHP 7.4+ or 8.x)

### Quick Setup Steps
1. Place this project folder in your XAMPP `htdocs` directory:
   ```
   C:\xampp\htdocs\Attendence System\
   ```
2. Start **Apache** and **MySQL** from the XAMPP Control Panel.
3. Open phpMyAdmin (`http://localhost/phpmyadmin/`) or MySQL CLI.
4. For the initial setup, import [`schema.sql`](schema.sql). It creates `attendance_db` and seeds sample data.
5. To import the latest database state shared through Git, import [`database_export.sql`](database_export.sql) instead.
6. If upgrading an existing database, back it up and import [`migrations/add_student_semester.sql`](migrations/add_student_semester.sql) once.
7. After either database import, run [`attendance_approval_migration.sql`](attendance_approval_migration.sql) once in phpMyAdmin or the MySQL CLI. It is safe to run when the table already exists.
8. Run [`migrations/add_exam_results.sql`](migrations/add_exam_results.sql) once to add exam result storage to an existing database; it is safe when the tables already exist.
9. Open your web browser and navigate to:
   ```
   http://localhost/Attendence%20System/
   ```

### Sharing Attendance Between Computers

Attendance is stored in MySQL, not Git. To have multiple installations show the same records, configure each installation to connect to the same database using the `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS` environment variables. If they use different databases, their records will remain separate.

Set these variables in the environment available to Apache/PHP on each computer, then restart Apache. Keep database passwords out of the repository. The MySQL server must be reachable by both computers; use a trusted LAN or VPN rather than exposing MySQL directly to the public internet. Back up the database before sharing it, and ensure both installations use a compatible schema.

---

## Adding Students to a Semester

1. In **Semesters**, click the semester name or choose **View Details**.
2. Choose **Add Student**, enter the student's details, and select the semester.
3. The student appears in that semester's roster immediately.
4. To include the student in attendance lists, use the subject links on the roster page and enroll the student in the relevant subjects.

Semester assignment is stored separately from subject enrollment, so roster membership does not enroll the student into every subject. Existing records remain compatible: students without an explicit semester assignment continue to appear based on their current subject enrollments until an administrator assigns them a semester in **Students → Edit**.

---

## 🔑 Default Seed Test Accounts

All accounts are pre-seeded in `schema.sql` with hashed passwords via `password_hash()`:

| Role | Email / Username | Password | Notes |
| :--- | :--- | :--- | :--- |
| **Admin** | `admin@college.edu` / `admin` | `admin123` | Full system access |
| **Teacher 1** | `teacher1@college.edu` / `teacher1` | `teacher123` | Assigned to CS101, CS103 |
| **Teacher 2** | `teacher2@college.edu` / `teacher2` | `teacher123` | Assigned to CS102 |
| **Student 1** | `student1@college.edu` / `student1` | `student123` | Roll: CS-2024-01 (>80% Att.) |
| **Student 5** | `student5@college.edu` / `student5` | `student123` | Roll: CS-2024-05 (<75% Warning) |

> 💡 *On the login page, you can also use the one-click demo buttons to automatically populate any of these test accounts.*

---

## 🔒 Security Implementations
- **SQL Injection Defense**: Prepared Statements with bound parameters via PDO throughout the entire codebase.
- **XSS Protection**: HTML output encoding with `htmlspecialchars()` wrapper `e()`.
- **CSRF Defense**: Session-bound cryptographic CSRF token generation and validation on all state-altering forms.
- **Session Security**: Session regeneration on authentication (`session_regenerate_id(true)`) and `HttpOnly` cookie settings.
- **Password Security**: Modern BCRYPT hashing using `password_hash()` and `password_verify()`.
- **Role-Based Authorization**: Middleware functions (`require_role()`, `require_login()`) securing every module.

---

## 📁 Directory Structure
```
Attendence System/
├── config/
│   └── db.php                  # PDO connection and system configuration
├── includes/
│   ├── auth.php                # Authentication guards, role checkers, CSRF tokens
│   ├── header.php              # Bootstrap 5 layout header & responsive navigation
│   ├── footer.php              # Footer layout, Chart.js, scripts
│   └── helpers.php             # Flash messages, percentage calculations, sanitization
├── admin/
│   ├── dashboard.php           # Admin KPI analytics & attendance donut chart
│   ├── departments.php         # Department CRUD
│   ├── semesters.php           # Semester CRUD
│   ├── subjects.php            # Subject CRUD
│   ├── teachers.php            # Teacher CRUD
│   ├── students.php            # Student CRUD
│   ├── assign_students.php     # Student enrollment management
│   ├── assign_teachers.php     # Teacher course assignments
│   ├── reports.php             # Filterable attendance reports
│   ├── attendance_changes.php  # Admin review of attendance correction requests
│   └── export.php              # CSV exporter
├── migrations/
│   ├── add_student_semester.sql # Upgrade existing databases with student semester assignment
│   └── add_exam_results.sql     # Upgrade existing databases for exam results
├── teacher/
│   ├── dashboard.php           # Teacher summary & quick actions
│   ├── take_attendance.php     # Interactive roll call sheet with quick toggles
│   ├── edit_attendance.php     # Past attendance sessions and change requests
│   └── view_attendance.php     # Subject attendance breakdown & student rates
├── student/
│   ├── dashboard.php           # Student attendance overview & threshold warnings
│   └── history.php             # Date-by-date attendance history
├── assets/
│   ├── css/
│   │   └── style.css           # Custom UI styling and status colors
│   └── js/
│       └── main.js             # Live search, "Mark All" toggles, alert dismissals
├── index.php                   # Entrypoint & smart role redirector
├── login.php                   # Unified login page with demo autofill
├── logout.php                  # Secure session logout
├── schema.sql                  # Database schema & sample seed data
├── attendance_approval_migration.sql # Upgrade existing databases for approval workflow
├── exam_results.php             # Role-scoped exam result upload and viewing
└── README.md                   # Documentation & setup guide
```
