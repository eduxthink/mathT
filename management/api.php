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
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS students (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        school TEXT DEFAULT '',
        grade TEXT DEFAULT '',
        class_id INTEGER DEFAULT NULL,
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
}

// ── 라우터 ─────────────────────────────────────────────
$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$body   = json_decode(file_get_contents('php://input'), true) ?? [];

switch ($action) {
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

    // ── 대시보드 집계 ──
    case 'dashboard':
        getDashboard($pdo);
        break;

    default:
        resp(['error' => '알 수 없는 action', 'action' => $action], 400);
}

// ════════════════════════════════════════════
//  반 CRUD
// ════════════════════════════════════════════
function listClasses($pdo) {
    $rows = $pdo->query("SELECT c.*, (SELECT COUNT(*) FROM students s WHERE s.class_id=c.id AND s.is_active=1) AS student_count FROM classes c ORDER BY c.name")->fetchAll();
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
    $rows = $pdo->query("SELECT s.*, c.name AS class_name FROM students s LEFT JOIN classes c ON s.class_id=c.id ORDER BY c.name, s.name")->fetchAll();
    resp($rows);
}
function createStudent($pdo, $b) {
    $s = $pdo->prepare("INSERT INTO students (name,school,grade,class_id,parent_phone,student_phone,tuition_amount,start_date,notes) VALUES (?,?,?,?,?,?,?,?,?)");
    $s->execute([trim($b['name']??''), $b['school']??'', $b['grade']??'', $b['class_id']?:null, $b['parent_phone']??'', $b['student_phone']??'', (int)($b['tuition_amount']??0), $b['start_date']??'', $b['notes']??'']);
    resp(['id' => $pdo->lastInsertId(), 'ok' => true]);
}
function updateStudent($pdo, $b) {
    $s = $pdo->prepare("UPDATE students SET name=?,school=?,grade=?,class_id=?,parent_phone=?,student_phone=?,tuition_amount=?,start_date=?,notes=?,is_active=? WHERE id=?");
    $s->execute([trim($b['name']??''), $b['school']??'', $b['grade']??'', $b['class_id']?:null, $b['parent_phone']??'', $b['student_phone']??'', (int)($b['tuition_amount']??0), $b['start_date']??'', $b['notes']??'', (int)($b['is_active']??1), (int)$b['id']]);
    resp(['ok' => true]);
}
function deleteStudent($pdo, $id) {
    $pdo->prepare("UPDATE students SET is_active=0 WHERE id=?")->execute([$id]);
    resp(['ok' => true]);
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
    $s = $pdo->prepare("UPDATE checklists SET item=?,target_date=?,is_done=?,class_id=? WHERE id=?");
    $s->execute([$b['item']??'', $b['target_date']??'', (int)($b['is_done']??0), $b['class_id']?:null, (int)$b['id']]);
    resp(['ok' => true]);
}
function deleteChecklist($pdo, $id) {
    $pdo->prepare("DELETE FROM checklists WHERE id=?")->execute([$id]);
    resp(['ok' => true]);
}

// ════════════════════════════════════════════
//  대시보드
// ════════════════════════════════════════════
function getDashboard($pdo) {
    $today = date('Y-m-d');
    $year  = (int)date('Y');
    $month = (int)date('n');

    $totalStudents = $pdo->query("SELECT COUNT(*) FROM students WHERE is_active=1")->fetchColumn();
    $totalClasses  = $pdo->query("SELECT COUNT(*) FROM classes")->fetchColumn();

    // 이번달 수강료 현황
    $payStats = $pdo->prepare("SELECT status, COUNT(*) AS cnt, SUM(amount) AS total_amt, SUM(paid_amount) AS paid_amt FROM payments WHERE year=? AND month=? GROUP BY status");
    $payStats->execute([$year, $month]);
    $payRows = $payStats->fetchAll();
    $payData = ['paid'=>0,'unpaid'=>0,'partial'=>0,'total_amt'=>0,'paid_amt'=>0];
    foreach ($payRows as $r) {
        $payData[$r['status']] = (int)$r['cnt'];
        $payData['total_amt'] += (int)$r['total_amt'];
        $payData['paid_amt']  += (int)$r['paid_amt'];
    }

    // 미제출 과제 (마감일 기준)
    $overdueHw = $pdo->query("SELECT COUNT(*) FROM hw_submissions hs JOIN homeworks h ON hs.homework_id=h.id WHERE hs.submitted=0 AND h.due_date < '$today' AND h.due_date != ''")->fetchColumn();

    // 오늘 수업 있는 반 (요일 기준)
    $dayOfWeek = ['일','월','화','수','목','금','토'][(int)date('w')];
    $todayClasses = $pdo->query("SELECT name FROM classes WHERE days LIKE '%$dayOfWeek%' ORDER BY time_slot")->fetchAll();

    // 미완료 체크리스트
    $pendingChecks = $pdo->query("SELECT COUNT(*) FROM checklists WHERE is_done=0")->fetchColumn();

    resp([
        'total_students' => (int)$totalStudents,
        'total_classes'  => (int)$totalClasses,
        'pay_paid'       => (int)$payData['paid'],
        'pay_unpaid'     => (int)$payData['unpaid'],
        'pay_partial'    => (int)$payData['partial'],
        'pay_total_amt'  => (int)$payData['total_amt'],
        'pay_paid_amt'   => (int)$payData['paid_amt'],
        'overdue_hw'     => (int)$overdueHw,
        'today_classes'  => $todayClasses,
        'pending_checks' => (int)$pendingChecks,
        'month'          => $month,
        'year'           => $year,
    ]);
}

// ── 헬퍼 ──
function resp($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
