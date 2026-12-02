<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/teaching_progress_export.php';

function makeupAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function makeupFixture(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
    $pdo->exec('CREATE TABLE teaching_classes (id INTEGER PRIMARY KEY, total_sessions INTEGER,
        planned_weekdays TEXT, planned_start_date TEXT, planned_start_time TEXT, planned_end_time TEXT,
        planned_second_start_time TEXT, planned_second_end_time TEXT)');
    $pdo->exec('CREATE TABLE teaching_class_students (id INTEGER PRIMARY KEY, teaching_class_id INTEGER, student_name TEXT, completed_on TEXT)');
    $pdo->exec("CREATE TABLE teaching_schedule_slots (id INTEGER PRIMARY KEY AUTOINCREMENT, teaching_class_id INTEGER,
        teaching_date TEXT, start_time TEXT, end_time TEXT, attendance_status TEXT DEFAULT 'pending',
        is_makeup INTEGER DEFAULT 0, is_shared_makeup INTEGER DEFAULT 0, makeup_student_id INTEGER,
        substitute_teacher_id INTEGER, created_by INTEGER)");
    $pdo->exec('CREATE TABLE teaching_schedule_student_attendance (slot_id INTEGER, student_id INTEGER, attendance_status TEXT, PRIMARY KEY(slot_id,student_id))');
    $pdo->exec('CREATE TABLE teaching_schedule_makeup_students (slot_id INTEGER REFERENCES teaching_schedule_slots(id) ON DELETE CASCADE, student_id INTEGER, PRIMARY KEY(slot_id,student_id))');
    $pdo->exec("INSERT INTO teaching_classes VALUES (1,3,'1,2,3,4,5,6,7','2026-11-01','08:00:00','09:30:00',NULL,NULL),(2,3,NULL,NULL,NULL,NULL,NULL,NULL)");
    $pdo->exec("INSERT INTO teaching_class_students VALUES (101,1,'An',NULL),(102,1,'Bình',NULL),(103,1,'Chi',NULL),(104,1,'Dũng','2026-11-02')");
    $pdo->exec("INSERT INTO teaching_schedule_slots (id,teaching_class_id,teaching_date,start_time,end_time,attendance_status) VALUES
        (1,1,'2026-11-01','08:00:00','09:30:00','present'),(2,1,'2026-11-02','08:00:00','09:30:00','present'),
        (3,1,'2026-11-03','08:00:00','09:30:00','present'),(99,2,'2026-11-03','08:00:00','09:30:00','pending')");
    $pdo->exec("INSERT INTO teaching_schedule_student_attendance VALUES (1,101,'absent'),(2,102,'absent')");
    return $pdo;
}

function makeupBalance(PDO $pdo, ?int $protected = null): array
{
    $pdo->beginTransaction();
    try {
        $result = rebalanceClassMakeupSchedule($pdo, 1, 10, $protected, '2026-11-04');
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}

$pdo = makeupFixture();
$first = makeupBalance($pdo);
makeupAssert(count($first['added_slots']) === 1, 'Two students missing one lesson must share one makeup.');
$sharedId = $first['added_slots'][0]['id'];
makeupAssert($first['added_slots'][0]['student_ids'] === [101,102], 'Only unfinished students may join a shared makeup.');
makeupAssert($first['added_slots'][0]['date'] === '2026-11-05', 'New makeups must start after today and the normal schedule.');
makeupAssert($pdo->query('SELECT makeup_student_id FROM teaching_schedule_slots WHERE id=' . $sharedId)->fetchColumn() === null, 'A shared makeup must not belong to one student.');
$again = makeupBalance($pdo);
makeupAssert($again['added_slots'] === [] && $again['deleted_slot_ids'] === [] && $again['updated_slots'][0]['id'] === $sharedId, 'Repeated balancing must reuse the same shared slot.');
$pdo->exec("UPDATE teaching_schedule_slots SET attendance_status='present' WHERE id=$sharedId");
$pdo->exec("INSERT INTO teaching_schedule_student_attendance VALUES ($sharedId,101,'absent')");
$second = makeupBalance($pdo, $sharedId);
makeupAssert(count($second['added_slots']) === 1 && $second['added_slots'][0]['student_ids'] === [101], 'Only the still-absent student should need another shared session.');
$lastId = $second['added_slots'][0]['id'];
$pdo->exec("UPDATE teaching_schedule_slots SET attendance_status='present' WHERE id=$lastId");
makeupAssert(makeupBalance($pdo, $lastId)['added_slots'] === [], 'Finished students must not receive extra sessions.');
foreach ([101,102,103] as $studentId) makeupAssert(teachingStudentProgress($pdo,1,$studentId)['completed'] === 3, 'Shared makeups over- or under-credited a student.');
$exportStudents = teachingProgressExportStudents($pdo, [['id'=>1]]);
$byId = array_column($exportStudents[1], null, 'id');
makeupAssert((int)$byId[101]['makeup_completed'] === 1 && (int)$byId[102]['makeup_completed'] === 1 && (int)$byId[103]['makeup_completed'] === 0, 'Export must count only attended shared memberships.');
$exportSessions = teachingProgressExportSessions($pdo, [['id'=>1]]);
foreach ($exportSessions[1] as $session) {
    if ((int)$session['student_id'] === 103) makeupAssert(!in_array((int)$session['slot_id'],[$sharedId,$lastId],true), 'A finished non-member received shared attendance in Excel.');
}

$pdo = makeupFixture();
$pdo->exec("INSERT INTO teaching_schedule_student_attendance VALUES (2,101,'absent')");
$pdo->exec("UPDATE teaching_classes SET planned_second_start_time='09:30:00',planned_second_end_time='11:00:00' WHERE id=1");
$different = makeupBalance($pdo);
makeupAssert(count($different['added_slots']) === 2, 'Shared count must equal the largest deficit, not the sum of deficits.');
makeupAssert($different['added_slots'][0]['student_ids'] === [101,102] && $different['added_slots'][1]['student_ids'] === [101], 'Membership must end as soon as each student has enough scheduled sessions.');
makeupAssert($different['added_slots'][0]['date'] === $different['added_slots'][1]['date'] && $different['added_slots'][1]['start_time'] === '09:30', 'Makeups must honor both configured shifts on the same day.');
$pdo->exec("UPDATE teaching_schedule_student_attendance SET attendance_status='present' WHERE student_id IN (101,102)");
$trimmed = makeupBalance($pdo);
makeupAssert(count($trimmed['deleted_slot_ids']) === 2, 'Correcting attendance must remove only redundant future unconfirmed makeups.');
makeupAssert((int)$pdo->query('SELECT COUNT(*) FROM teaching_schedule_slots WHERE id IN (1,2,3,99)')->fetchColumn() === 4, 'Balancing changed history or another class.');

$pdo = makeupFixture();
$pdo->exec("INSERT INTO teaching_schedule_slots (id,teaching_class_id,teaching_date,start_time,end_time,makeup_student_id) VALUES
    (110,1,'2026-11-05','08:00:00','09:30:00',101),(111,1,'2026-11-06','08:00:00','09:30:00',102)");
$converted = makeupBalance($pdo);
makeupAssert($converted['added_slots'] === [] && count($converted['updated_slots']) === 1 && $converted['updated_slots'][0]['student_ids'] === [101,102], 'Pending personal makeups should consolidate when that class is updated.');
makeupAssert($converted['deleted_slot_ids'] === [111] && $converted['updated_slots'][0]['id'] === 110, 'Consolidation must reuse the earliest available slot.');
$pdo->exec("UPDATE teaching_schedule_slots SET substitute_teacher_id=20 WHERE id=110");
makeupAssert(makeupBalance($pdo)['deleted_slot_ids'] === [] && (int)$pdo->query('SELECT substitute_teacher_id FROM teaching_schedule_slots WHERE id=110')->fetchColumn() === 20, 'Automatic balancing must preserve transferred sessions.');

echo "[PASS] Shared deficits, active/finished students, idempotency, repeated absence, per-student credit and Excel, two daily shifts, attendance corrections, scoped legacy consolidation, history and transferred sessions.\n";
