<?php
/*
 * 블랙數 관리 시스템 — API 백엔드
 * Synology NAS Web Station / PHP 7.4+
 * SQLite 기반 REST API
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ── DB 초기화 ──────────────────────────────────────────
$dbDir = __DIR__ . '/db';
if (!is_dir($dbDir)) mkdir($dbDir, 0755, true);
$dbPath = $dbDir . '/blacksu.db';

try {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON;');
    initDB($pdo);
} catch (Exception $e) {
    resp(['error' => '데이터베이스 연결 실패: ' . $e->getMessage()], 500);
}

// ── 스키마 ─────────────────────────────────────────────
function initDB($pdo) {
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS classes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        days TEXT DEFAULT '',
        time_slot TEXT DEFAULT '',
        room TEXT DEFAULT '',
        max_students INTEGER DEFAULT 15,
        tuition INTEGER DEFAULT 0,
        color TEXT DEFAULT '#0D1B2A',
        sort_order INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS students (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        school TEXT DEFAULT '',
        grade TEXT DEFAULT '',
        class_id INTEGER DEFAULT NULL,
        attend_days TEXT DEFAULT '',
        parent_phone TEXT DEFAULT '',
        student_phone TEXT DEFAULT '',
        tuition_amount INTEGER DEFAULT 0,
        start_date TEXT DEFAULT '',
        notes TEXT DEFAULT '',
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE SET NULL
    );
    CREATE TABLE IF NOT EXISTS homeworks (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        class_id INTEGER,
        title TEXT NOT NULL,
        due_date TEXT DEFAULT '',
        description TEXT DEFAULT '',
        hw_type TEXT DEFAULT 'homework',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
    );
    CREATE TABLE IF NOT EXISTS hw_submissions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        homework_id INTEGER NOT NULL,
        student_id INTEGER NOT NULL,
        submitted INTEGER DEFAULT 0,
        submitted_at DATETIME DEFAULT NULL,
        UNIQUE(homework_id, student_id),
        FOREIGN KEY (homework_id) REFERENCES homeworks(id) ON DELETE CASCADE,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    );
    CREATE TABLE IF NOT EXISTS payments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        student_id INTEGER NOT NULL,
        year INTEGER NOT NULL,
        month INTEGER NOT NULL,
        amount INTEGER NOT NULL DEFAULT 0,
        paid_amount INTEGER DEFAULT 0,
        payment_date TEXT DEFAULT '',
        status TEXT DEFAULT 'unpaid',
        notes TEXT DEFAULT '',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(student_id, year, month),
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    );
    CREATE TABLE IF NOT EXISTS attendance (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        student_id INTEGER NOT NULL,
        class_id INTEGER,
        date TEXT NOT NULL,
        status TEXT DEFAULT 'present',
        notes TEXT DEFAULT '',
        UNIQUE(student_id, date),
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    );
    CREATE TABLE IF NOT EXISTS checklists (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        class_id INTEGER,
        item TEXT NOT NULL,
        target_date TEXT DEFAULT '',
        is_done INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
    );
    ");
    // 기존 DB 컬럼 추가 (없을 때만)
    try { $pdo->exec("ALTER TABLE students ADD COLUMN attend_days TEXT DEFAULT ''"); } catch(Exception $e) {}
    try { $pdo->exec("ALTER TABLE classes ADD COLUMN sort_order INTEGER DEFAULT 0"); } catch(Exception $e) {}

    // 복수 반 배정 테이블
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS student_classes (
        student_id INTEGER NOT NULL,
        class_id   INTEGER NOT NULL,
        PRIMARY KEY (student_id, class_id),
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        FOREIGN KEY (class_id)   REFERENCES classes(id)  ON DELETE CASCADE
    );
    ");
    // 기존 students.class_id 데이터를 student_classes로 마이그레이션 (중복 무시)
    $pdo->exec("
        INSERT OR IGNORE INTO student_classes (student_id, class_id)
        SELECT id, class_id FROM students WHERE class_id IS NOT NULL AND is_active=1;
    ");

    // ── 월간 계획표 ──
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS monthly_plans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        class_id INTEGER NOT NULL,
        year INTEGER NOT NULL,
        month INTEGER NOT NULL,
        week INTEGER NOT NULL,
        lesson_dates TEXT DEFAULT '',
        test_daily TEXT DEFAULT '',
        test_concept TEXT DEFAULT '',
        progress TEXT DEFAULT '',
        concept_note TEXT DEFAULT '',
        homework TEXT DEFAULT '',
        notes TEXT DEFAULT '',
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(class_id, year, month, week),
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
    );
    ");

    // ── 수업계획서 ──
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS lesson_plans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        class_id INTEGER NOT NULL,
        lesson_date TEXT NOT NULL,
        test_daily TEXT DEFAULT '',
        test_concept TEXT DEFAULT '',
        prev_homework TEXT DEFAULT '',
        progress1 TEXT DEFAULT '',
        progress2 TEXT DEFAULT '',
        progress3 TEXT DEFAULT '',
        progress4 TEXT DEFAULT '',
        progress_status TEXT DEFAULT ',,,',
        prev_homework_status TEXT DEFAULT ',,,',
        today_homework_status TEXT DEFAULT ',,,',
        concept_note TEXT DEFAULT '',
        today_homework TEXT DEFAULT '',
        hw_due_date TEXT DEFAULT '',
        special_notes TEXT DEFAULT '',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(class_id, lesson_date),
        FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
    );
    ");

    // ── 수업계획서 학생별 특이사항 ──
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS lesson_student_notes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        lesson_plan_id INTEGER NOT NULL,
        student_id INTEGER NOT NULL,
        notes TEXT DEFAULT '',
        hw_status TEXT DEFAULT '',
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(lesson_plan_id, student_id),
        FOREIGN KEY (lesson_plan_id) REFERENCES lesson_plans(id) ON DELETE CASCADE,
        FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    );
    ");
}

// ── 라우터 ─────────────────────────────────────────────
$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$body   = json_decode(file_get_contents('php://input'), true) ?? [];

try { switch ($action) {
    // ── 반 ──
    case 'classes':
        if ($method === 'GET')    listClasses($pdo);
        if ($method === 'POST')   createClass($pdo, $body);
        if ($method === 'PUT')    updateClass($pdo, $body);
        if ($method === 'DELETE') deleteClass($pdo, (int)($_GET['id'] ?? 0));
        break;

    // ── 학생 ──
    case 'students':
        if ($method === 'GET')    listStudents($pdo);
        if ($method === 'POST')   createStudent($pdo, $body);
        if ($method === 'PUT')    updateStudent($pdo, $body);
        if ($method === 'DELETE') deleteStudent($pdo, (int)($_GET['id'] ?? 0));
        break;

    // ── 반 순서 저장 ──
    case 'update_order':
        if ($method === 'POST') updateClassOrder($pdo, $body);
        break;

    // ── 반 배정 (다대다) ──
    case 'assign_class':
        if ($method === 'POST')   assignClass($pdo, $body);
        if ($method === 'DELETE') unassignClass($pdo, (int)($_GET['student_id']??0), (int)($_GET['class_id']??0));
        if ($method === 'GET')    listAssignments($pdo);
        break;

    // ── 과제 ──
    case 'homeworks':
        if ($method === 'GET')    listHomeworks($pdo);
        if ($method === 'POST')   createHomework($pdo, $body);
        if ($method === 'PUT')    updateHomework($pdo, $body);
        if ($method === 'DELETE') deleteHomework($pdo, (int)($_GET['id'] ?? 0));
        break;

    // ── 제출 토글 ──
    case 'submission':
        if ($method === 'POST')   toggleSubmission($pdo, $body);
        break;

    // ── 수강료 ──
    case 'payments':
        if ($method === 'GET')    listPayments($pdo);
        if ($method === 'POST')   upsertPayment($pdo, $body);
        if ($method === 'DELETE') deletePayment($pdo, (int)($_GET['id'] ?? 0));
        break;

    // ── 수강료 일괄 생성 ──
    case 'payments_bulk':
        if ($method === 'POST')   bulkCreatePayments($pdo, $body);
        break;

    // ── 출결 ──
    case 'attendance':
        if ($method === 'GET')    listAttendance($pdo);
        if ($method === 'POST')   upsertAttendance($pdo, $body);
        break;

    // ── 체크리스트 ──
    case 'checklist':
        if ($method === 'GET')    listChecklist($pdo);
        if ($method === 'POST')   createChecklist($pdo, $body);
        if ($method === 'PUT')    updateChecklist($pdo, $body);
        if ($method === 'DELETE') deleteChecklist($pdo, (int)($_GET['id'] ?? 0));
        break;

    // ── 월간 계획표 ──
    case 'monthly_plans':
        if ($method === 'GET')    listMonthlyPlans($pdo);
        if ($method === 'POST')   upsertMonthlyPlan($pdo, $body);
        if ($method === 'DELETE') deleteMonthlyPlan($pdo, (int)($_GET['id'] ?? 0));
        break;

    // ── 수업계획서 ──
    case 'lesson_plans':
        if ($method === 'GET')    listLessonPlans($pdo);
        if ($method === 'POST')   upsertLessonPlan($pdo, $body);
        if ($method === 'DELETE') deleteLessonPlan($pdo, (int)($_GET['id'] ?? 0));
        break;

    // ── 수업계획서 학생별 특이사항 ──
    case 'lesson_student_notes':
        if ($method === 'GET')    listLessonStudentNotes($pdo);
        if ($method === 'POST')   upsertLessonStudentNote($pdo, $body);
        break;

    // ── 이전 수업 금일과제 조회 ──
    case 'prev_homework':
        if ($method === 'GET')    getPrevHomework($pdo);
        break;

    // ── 대시보드 집계 ──
    case 'dashboard':
        getDashboard($pdo);
        break;

    default:
        resp(['error' => '알 수 없는 action', 'action' => $action], 400);
} } catch (Exception $e) {
    resp(['error' => 'DB 오류: ' . $e->getMessage(), 'action' => $action], 500);
}

// ════════════════════════════════════════════
//  반 CRUD
// ════════════════════════════════════════════
function listClasses($pdo) {
    $rows = $pdo->query("
        SELECT c.*,
               (SELECT COUNT(*) FROM student_classes sc
                JOIN students s ON sc.student_id=s.id
                WHERE sc.class_id=c.id AND s.is_active=1) AS student_count
        FROM classes c ORDER BY c.sort_order, c.name")->fetchAll();
    resp($rows);
}
function createClass($pdo, $b) {
    $s = $pdo->prepare("INSERT INTO classes (name,days,time_slot,room,max_students,tuition,color) VALUES (?,?,?,?,?,?,?)");
    $s->execute([trim($b['name']??''), $b['days']??'', $b['time_slot']??'', $b['room']??'', (int)($b['max_students']??15), (int)($b['tuition']??0), $b['color']??'#0D1B2A']);
    resp(['id' => $pdo->lastInsertId(), 'ok' => true]);
}
function updateClass($pdo, $b) {
    $s = $pdo->prepare("UPDATE classes SET name=?,days=?,time_slot=?,room=?,max_students=?,tuition=?,color=? WHERE id=?");
    $s->execute([trim($b['name']??''), $b['days']??'', $b['time_slot']??'', $b['room']??'', (int)($b['max_students']??15), (int)($b['tuition']??0), $b['color']??'#0D1B2A', (int)$b['id']]);
    resp(['ok' => true]);
}
function deleteClass($pdo, $id) {
    $pdo->prepare("DELETE FROM classes WHERE id=?")->execute([$id]);
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  학생 CRUD
// ════════════════════════════════════════════
function listStudents($pdo) {
    $rows = $pdo->query("
        SELECT s.*,
               c.name AS class_name,
               GROUP_CONCAT(sc.class_id) AS class_ids_str,
               GROUP_CONCAT(cls.name, '||') AS class_names_str
        FROM students s
        LEFT JOIN classes c ON s.class_id = c.id
        LEFT JOIN student_classes sc ON s.id = sc.student_id
        LEFT JOIN classes cls ON sc.class_id = cls.id
        GROUP BY s.id
        ORDER BY s.name
    ")->fetchAll();
    // class_ids, class_names 배열로 변환
    foreach ($rows as &$r) {
        $r['class_ids']   = $r['class_ids_str']   ? array_map('intval', explode(',', $r['class_ids_str']))   : [];
        $r['class_names'] = $r['class_names_str']  ? explode('||', $r['class_names_str'])  : [];
        unset($r['class_ids_str'], $r['class_names_str']);
    }
    resp($rows);
}
function createStudent($pdo, $b) {
    $s = $pdo->prepare("INSERT INTO students (name,school,grade,class_id,attend_days,parent_phone,student_phone,tuition_amount,start_date,notes) VALUES (?,?,?,?,?,?,?,?,?,?)");
    $s->execute([trim($b['name']??''), $b['school']??'', $b['grade']??'', $b['class_id']?:null, $b['attend_days']??'', $b['parent_phone']??'', $b['student_phone']??'', (int)($b['tuition_amount']??0), $b['start_date']??'', $b['notes']??'']);
    resp(['id' => $pdo->lastInsertId(), 'ok' => true]);
}
function updateStudent($pdo, $b) {
    $s = $pdo->prepare("UPDATE students SET name=?,school=?,grade=?,class_id=?,attend_days=?,parent_phone=?,student_phone=?,tuition_amount=?,start_date=?,notes=?,is_active=? WHERE id=?");
    $s->execute([trim($b['name']??''), $b['school']??'', $b['grade']??'', $b['class_id']?:null, $b['attend_days']??'', $b['parent_phone']??'', $b['student_phone']??'', (int)($b['tuition_amount']??0), $b['start_date']??'', $b['notes']??'', (int)($b['is_active']??1), (int)$b['id']]);
    resp(['ok' => true]);
}
function deleteStudent($pdo, $id) {
    $hard = isset($_GET['hard']) && $_GET['hard'] === '1';
    if ($hard) {
        $pdo->prepare("DELETE FROM students WHERE id=?")->execute([$id]);
    } else {
        $pdo->prepare("UPDATE students SET is_active=0 WHERE id=?")->execute([$id]);
    }
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  반 순서 저장
// ════════════════════════════════════════════
function updateClassOrder($pdo, $orders) {
    // $orders = [{id:N, sort_order:M}, ...]
    $s = $pdo->prepare("UPDATE classes SET sort_order=? WHERE id=?");
    foreach ($orders as $o) {
        $s->execute([(int)($o['sort_order']??0), (int)($o['id']??0)]);
    }
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  반 배정 (다대다)
// ════════════════════════════════════════════
function assignClass($pdo, $b) {
    $stuId = (int)($b['student_id'] ?? 0);
    $clsId = (int)($b['class_id']   ?? 0);
    if (!$stuId || !$clsId) { resp(['error'=>'student_id, class_id 필요'], 400); }
    $pdo->prepare("INSERT OR IGNORE INTO student_classes (student_id, class_id) VALUES (?,?)")->execute([$stuId, $clsId]);
    resp(['ok' => true]);
}
function unassignClass($pdo, $stuId, $clsId) {
    $pdo->prepare("DELETE FROM student_classes WHERE student_id=? AND class_id=?")->execute([$stuId, $clsId]);
    resp(['ok' => true]);
}
function listAssignments($pdo) {
    $stuId = $_GET['student_id'] ?? null;
    if ($stuId) {
        $s = $pdo->prepare("SELECT sc.class_id, c.name FROM student_classes sc JOIN classes c ON sc.class_id=c.id WHERE sc.student_id=?");
        $s->execute([$stuId]); resp($s->fetchAll());
    } else {
        resp($pdo->query("SELECT * FROM student_classes")->fetchAll());
    }
}

// ════════════════════════════════════════════
//  과제 CRUD
// ════════════════════════════════════════════
function listHomeworks($pdo) {
    $classId = $_GET['class_id'] ?? null;
    if ($classId) {
        $rows = $pdo->prepare("SELECT h.*, c.name AS class_name FROM homeworks h LEFT JOIN classes c ON h.class_id=c.id WHERE h.class_id=? ORDER BY h.due_date DESC, h.created_at DESC");
        $rows->execute([$classId]);
        $rows = $rows->fetchAll();
    } else {
        $rows = $pdo->query("SELECT h.*, c.name AS class_name FROM homeworks h LEFT JOIN classes c ON h.class_id=c.id ORDER BY h.due_date DESC, h.created_at DESC")->fetchAll();
    }
    // 각 과제에 제출 현황 첨부
    foreach ($rows as &$hw) {
        $sub = $pdo->prepare("SELECT COUNT(*) AS total, SUM(submitted) AS done FROM hw_submissions WHERE homework_id=?");
        $sub->execute([$hw['id']]);
        $stat = $sub->fetch();
        $hw['total_submissions'] = (int)$stat['total'];
        $hw['done_submissions'] = (int)$stat['done'];
        // 학생별 제출 여부
        $subs = $pdo->prepare("SELECT student_id, submitted FROM hw_submissions WHERE homework_id=?");
        $subs->execute([$hw['id']]);
        $hw['submissions'] = [];
        foreach ($subs->fetchAll() as $row) {
            $hw['submissions'][$row['student_id']] = (int)$row['submitted'];
        }
    }
    resp($rows);
}
function createHomework($pdo, $b) {
    $s = $pdo->prepare("INSERT INTO homeworks (class_id,title,due_date,description,hw_type) VALUES (?,?,?,?,?)");
    $s->execute([$b['class_id']?:null, trim($b['title']??''), $b['due_date']??'', $b['description']??'', $b['hw_type']??'homework']);
    $hwId = $pdo->lastInsertId();
    // 해당 반 학생들에 대해 제출 레코드 자동 생성
    if (!empty($b['class_id'])) {
        $stus = $pdo->prepare("SELECT id FROM students WHERE class_id=? AND is_active=1");
        $stus->execute([$b['class_id']]);
        $ins = $pdo->prepare("INSERT OR IGNORE INTO hw_submissions (homework_id, student_id) VALUES (?,?)");
        foreach ($stus->fetchAll() as $stu) {
            $ins->execute([$hwId, $stu['id']]);
        }
    }
    resp(['id' => $hwId, 'ok' => true]);
}
function updateHomework($pdo, $b) {
    $s = $pdo->prepare("UPDATE homeworks SET class_id=?,title=?,due_date=?,description=?,hw_type=? WHERE id=?");
    $s->execute([$b['class_id']?:null, trim($b['title']??''), $b['due_date']??'', $b['description']??'', $b['hw_type']??'homework', (int)$b['id']]);
    resp(['ok' => true]);
}
function deleteHomework($pdo, $id) {
    $pdo->prepare("DELETE FROM homeworks WHERE id=?")->execute([$id]);
    resp(['ok' => true]);
}

// ── 제출 토글 ──
function toggleSubmission($pdo, $b) {
    $hwId = (int)($b['homework_id'] ?? 0);
    $stuId = (int)($b['student_id'] ?? 0);
    $val = (int)($b['submitted'] ?? 0);
    $now = $val ? date('Y-m-d H:i:s') : null;
    $s = $pdo->prepare("INSERT INTO hw_submissions (homework_id,student_id,submitted,submitted_at) VALUES (?,?,?,?) ON CONFLICT(homework_id,student_id) DO UPDATE SET submitted=excluded.submitted, submitted_at=excluded.submitted_at");
    $s->execute([$hwId, $stuId, $val, $now]);
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  수강료
// ════════════════════════════════════════════
function listPayments($pdo) {
    $year  = $_GET['year']  ?? date('Y');
    $month = $_GET['month'] ?? date('n');
    $rows = $pdo->prepare("SELECT p.*, s.name AS student_name, c.name AS class_name FROM payments p JOIN students s ON p.student_id=s.id LEFT JOIN classes c ON s.class_id=c.id WHERE p.year=? AND p.month=? ORDER BY c.name, s.name");
    $rows->execute([$year, $month]);
    resp($rows->fetchAll());
}
function upsertPayment($pdo, $b) {
    $status = 'unpaid';
    $paid = (int)($b['paid_amount'] ?? 0);
    $total = (int)($b['amount'] ?? 0);
    if ($paid >= $total && $total > 0) $status = 'paid';
    elseif ($paid > 0) $status = 'partial';
    $s = $pdo->prepare("INSERT INTO payments (student_id,year,month,amount,paid_amount,payment_date,status,notes) VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(student_id,year,month) DO UPDATE SET amount=excluded.amount, paid_amount=excluded.paid_amount, payment_date=excluded.payment_date, status=excluded.status, notes=excluded.notes");
    $s->execute([(int)$b['student_id'], (int)$b['year'], (int)$b['month'], $total, $paid, $b['payment_date']??'', $status, $b['notes']??'']);
    resp(['ok' => true]);
}
function deletePayment($pdo, $id) {
    $pdo->prepare("DELETE FROM payments WHERE id=?")->execute([$id]);
    resp(['ok' => true]);
}
function bulkCreatePayments($pdo, $b) {
    $year  = (int)($b['year']  ?? date('Y'));
    $month = (int)($b['month'] ?? date('n'));
    $stus  = $pdo->query("SELECT s.id, s.tuition_amount, c.tuition AS class_tuition FROM students s LEFT JOIN classes c ON s.class_id=c.id WHERE s.is_active=1")->fetchAll();
    $ins = $pdo->prepare("INSERT OR IGNORE INTO payments (student_id,year,month,amount,status) VALUES (?,?,?,?,'unpaid')");
    $count = 0;
    foreach ($stus as $stu) {
        $amt = $stu['tuition_amount'] > 0 ? $stu['tuition_amount'] : (int)$stu['class_tuition'];
        $ins->execute([$stu['id'], $year, $month, $amt]);
        $count++;
    }
    resp(['ok' => true, 'count' => $count]);
}

// ════════════════════════════════════════════
//  출결
// ════════════════════════════════════════════
function listAttendance($pdo) {
    $date = $_GET['date'] ?? date('Y-m-d');
    $rows = $pdo->prepare("SELECT a.*, s.name AS student_name, c.name AS class_name FROM attendance a JOIN students s ON a.student_id=s.id LEFT JOIN classes c ON a.class_id=c.id WHERE a.date=? ORDER BY c.name, s.name");
    $rows->execute([$date]);
    resp($rows->fetchAll());
}
function upsertAttendance($pdo, $b) {
    $s = $pdo->prepare("INSERT INTO attendance (student_id,class_id,date,status,notes) VALUES (?,?,?,?,?) ON CONFLICT(student_id,date) DO UPDATE SET status=excluded.status, notes=excluded.notes");
    $s->execute([(int)$b['student_id'], $b['class_id']?:null, $b['date'], $b['status']??'present', $b['notes']??'']);
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  체크리스트
// ════════════════════════════════════════════
function listChecklist($pdo) {
    $classId = $_GET['class_id'] ?? null;
    if ($classId) {
        $s = $pdo->prepare("SELECT cl.*, c.name AS class_name FROM checklists cl LEFT JOIN classes c ON cl.class_id=c.id WHERE cl.class_id=? ORDER BY cl.is_done, cl.created_at DESC");
        $s->execute([$classId]);
    } else {
        $s = $pdo->query("SELECT cl.*, c.name AS class_name FROM checklists cl LEFT JOIN classes c ON cl.class_id=c.id ORDER BY cl.is_done, cl.class_id, cl.created_at DESC");
    }
    resp($s->fetchAll());
}
function createChecklist($pdo, $b) {
    $s = $pdo->prepare("INSERT INTO checklists (class_id,item,target_date,is_done) VALUES (?,?,?,0)");
    $s->execute([$b['class_id']?:null, trim($b['item']??''), $b['target_date']??'']);
    resp(['id' => $pdo->lastInsertId(), 'ok' => true]);
}
function updateChecklist($pdo, $b) {
    $s = $pdo->prepare("UPDATE checklists SET class_id=?,item=?,target_date=?,is_done=? WHERE id=?");
    $s->execute([$b['class_id']?:null, trim($b['item']??''), $b['target_date']??'', (int)($b['is_done']??0), (int)$b['id']]);
    resp(['ok' => true]);
}
function deleteChecklist($pdo, $id) {
    $pdo->prepare("DELETE FROM checklists WHERE id=?")->execute([$id]);
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  월간 계획표
// ════════════════════════════════════════════
function listMonthlyPlans($pdo) {
    $classId = $_GET['class_id'] ?? null;
    $year    = $_GET['year'] ?? null;
    $month   = $_GET['month'] ?? null;
    $sql = "SELECT mp.*, c.name AS class_name FROM monthly_plans mp LEFT JOIN classes c ON mp.class_id=c.id WHERE 1=1";
    $params = [];
    if ($classId) { $sql .= " AND mp.class_id=?"; $params[] = $classId; }
    if ($year)    { $sql .= " AND mp.year=?";     $params[] = $year; }
    if ($month)   { $sql .= " AND mp.month=?";    $params[] = $month; }
    $sql .= " ORDER BY mp.year DESC, mp.month DESC, mp.week";
    $s = $pdo->prepare($sql);
    $s->execute($params);
    resp($s->fetchAll());
}
function upsertMonthlyPlan($pdo, $b) {
    $existing = $pdo->prepare("SELECT id FROM monthly_plans WHERE class_id=? AND year=? AND month=? AND week=?");
    $existing->execute([(int)$b['class_id'], (int)$b['year'], (int)$b['month'], (int)$b['week']]);
    $row = $existing->fetch();
    if ($row) {
        $s = $pdo->prepare("UPDATE monthly_plans SET lesson_dates=?,test_daily=?,test_concept=?,progress=?,concept_note=?,homework=?,notes=?,updated_at=CURRENT_TIMESTAMP WHERE id=?");
        $s->execute([$b['lesson_dates']??'', $b['test_daily']??'', $b['test_concept']??'', $b['progress']??'', $b['concept_note']??'', $b['homework']??'', $b['notes']??'', $row['id']]);
        resp(['id' => $row['id'], 'ok' => true, 'updated' => true]);
    } else {
        $s = $pdo->prepare("INSERT INTO monthly_plans (class_id,year,month,week,lesson_dates,test_daily,test_concept,progress,concept_note,homework,notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
        $s->execute([(int)$b['class_id'], (int)$b['year'], (int)$b['month'], (int)$b['week'], $b['lesson_dates']??'', $b['test_daily']??'', $b['test_concept']??'', $b['progress']??'', $b['concept_note']??'', $b['homework']??'', $b['notes']??'']);
        resp(['id' => $pdo->lastInsertId(), 'ok' => true]);
    }
}
function deleteMonthlyPlan($pdo, $id) {
    $pdo->prepare("DELETE FROM monthly_plans WHERE id=?")->execute([$id]);
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  수업계획서
// ════════════════════════════════════════════
function listLessonPlans($pdo) {
    $date    = $_GET['date'] ?? null;
    $classId = $_GET['class_id'] ?? null;
    $from    = $_GET['from'] ?? null;
    $to      = $_GET['to'] ?? null;
    $sql = "SELECT lp.*, c.name AS class_name FROM lesson_plans lp LEFT JOIN classes c ON lp.class_id=c.id WHERE 1=1";
    $params = [];
    if ($date)    { $sql .= " AND lp.lesson_date=?"; $params[] = $date; }
    if ($classId) { $sql .= " AND lp.class_id=?";    $params[] = $classId; }
    if ($from)    { $sql .= " AND lp.lesson_date>=?"; $params[] = $from; }
    if ($to)      { $sql .= " AND lp.lesson_date<=?"; $params[] = $to; }
    $sql .= " ORDER BY lp.lesson_date DESC, lp.class_id";
    $s = $pdo->prepare($sql);
    $s->execute($params);
    $plans = $s->fetchAll();

    // 각 계획에 학생 노트 첨부
    foreach ($plans as &$p) {
        $ns = $pdo->prepare("SELECT lsn.*, s.name AS student_name FROM lesson_student_notes lsn LEFT JOIN students s ON lsn.student_id=s.id WHERE lsn.lesson_plan_id=?");
        $ns->execute([$p['id']]);
        $p['student_notes'] = $ns->fetchAll();
    }

    resp($plans);
}

function upsertLessonPlan($pdo, $b) {
    $existing = $pdo->prepare("SELECT id FROM lesson_plans WHERE class_id=? AND lesson_date=?");
    $existing->execute([(int)$b['class_id'], $b['lesson_date']]);
    $row = $existing->fetch();
    if ($row) {
        $s = $pdo->prepare("UPDATE lesson_plans SET test_daily=?,test_concept=?,prev_homework=?,progress1=?,progress2=?,progress3=?,progress4=?,progress_status=?,prev_homework_status=?,today_homework_status=?,concept_note=?,today_homework=?,hw_due_date=?,special_notes=?,updated_at=CURRENT_TIMESTAMP WHERE id=?");
        $s->execute([
            $b['test_daily']??'', $b['test_concept']??'', $b['prev_homework']??'',
            $b['progress1']??'', $b['progress2']??'', $b['progress3']??'', $b['progress4']??'',
            $b['progress_status']??',,,',
            $b['prev_homework_status']??',,,',
            $b['today_homework_status']??',,,',
            $b['concept_note']??'', $b['today_homework']??'', $b['hw_due_date']??'', $b['special_notes']??'',
            $row['id']
        ]);
        resp(['id' => $row['id'], 'ok' => true, 'updated' => true]);
    } else {
        $s = $pdo->prepare("INSERT INTO lesson_plans (class_id,lesson_date,test_daily,test_concept,prev_homework,progress1,progress2,progress3,progress4,progress_status,prev_homework_status,today_homework_status,concept_note,today_homework,hw_due_date,special_notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $s->execute([
            (int)$b['class_id'], $b['lesson_date'],
            $b['test_daily']??'', $b['test_concept']??'', $b['prev_homework']??'',
            $b['progress1']??'', $b['progress2']??'', $b['progress3']??'', $b['progress4']??'',
            $b['progress_status']??',,,',
            $b['prev_homework_status']??',,,',
            $b['today_homework_status']??',,,',
            $b['concept_note']??'', $b['today_homework']??'', $b['hw_due_date']??'', $b['special_notes']??''
        ]);
        resp(['id' => $pdo->lastInsertId(), 'ok' => true]);
    }
}

function deleteLessonPlan($pdo, $id) {
    $pdo->prepare("DELETE FROM lesson_plans WHERE id=?")->execute([$id]);
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  수업계획서 학생별 특이사항
// ════════════════════════════════════════════
function listLessonStudentNotes($pdo) {
    $planId = $_GET['lesson_plan_id'] ?? null;
    if ($planId) {
        $s = $pdo->prepare("SELECT lsn.*, s.name AS student_name FROM lesson_student_notes lsn LEFT JOIN students s ON lsn.student_id=s.id WHERE lsn.lesson_plan_id=?");
        $s->execute([$planId]);
    } else {
        $s = $pdo->query("SELECT lsn.*, s.name AS student_name FROM lesson_student_notes lsn LEFT JOIN students s ON lsn.student_id=s.id");
    }
    resp($s->fetchAll());
}

function upsertLessonStudentNote($pdo, $b) {
    $existing = $pdo->prepare("SELECT id FROM lesson_student_notes WHERE lesson_plan_id=? AND student_id=?");
    $existing->execute([(int)$b['lesson_plan_id'], (int)$b['student_id']]);
    $row = $existing->fetch();
    if ($row) {
        $s = $pdo->prepare("UPDATE lesson_student_notes SET notes=?,hw_status=?,updated_at=CURRENT_TIMESTAMP WHERE id=?");
        $s->execute([$b['notes']??'', $b['hw_status']??'', $row['id']]);
    } else {
        $s = $pdo->prepare("INSERT INTO lesson_student_notes (lesson_plan_id,student_id,notes,hw_status) VALUES (?,?,?,?)");
        $s->execute([(int)$b['lesson_plan_id'], (int)$b['student_id'], $b['notes']??'', $b['hw_status']??'']);
    }
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  이전 수업의 금일과제 조회 (→ 지난과제용)
// ════════════════════════════════════════════
function getPrevHomework($pdo) {
    $classId = $_GET['class_id'] ?? null;
    $date    = $_GET['date'] ?? null;
    if (!$classId || !$date) { resp(['error' => 'class_id, date 필수'], 400); return; }
    $s = $pdo->prepare("SELECT today_homework FROM lesson_plans WHERE class_id=? AND lesson_date<? ORDER BY lesson_date DESC LIMIT 1");
    $s->execute([$classId, $date]);
    $row = $s->fetch();
    resp(['prev_homework' => $row ? $row['today_homework'] : '']);
}

// ════════════════════════════════════════════
//  대시보드 집계
// ════════════════════════════════════════════
function getDashboard($pdo) {
    $totalStudents = $pdo->query("SELECT COUNT(*) FROM students WHERE is_active=1")->fetchColumn();
    $totalClasses  = $pdo->query("SELECT COUNT(*) FROM classes")->fetchColumn();
    $totalHw       = $pdo->query("SELECT COUNT(*) FROM homeworks")->fetchColumn();
    resp([
        'total_students' => (int)$totalStudents,
        'total_classes'  => (int)$totalClasses,
        'total_homeworks' => (int)$totalHw
    ]);
}

// ════════════════════════════════════════════
//  공통 헬퍼
// ════════════════════════════════════════════
function resp($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}