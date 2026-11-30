<?php
declare(strict_types=1);

require_once '../includes/security.php';
secureSessionStart();
require_once '../config/database.php';
require_once '../includes/audit.php';
require_once '../includes/schedule_time.php';
require_once '../includes/teaching_schedule_visibility.php';
require_once '../includes/teaching_schedule_management.php';
require_once '../includes/teaching_progress_export.php';

if (!in_array($_SESSION['user_role'] ?? '', ['admin', 'teacher', 'administrative_staff'], true)) {
    header('Location: ../index.php');
    exit;
}
global $pdo;
$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';
$showOwnSchedule = $isAdmin && ((string) ($_REQUEST['scope'] ?? '')) === 'mine';
$canManageAllSchedules = $isAdmin && !$showOwnSchedule;

function canManageTeachingClass(PDO $pdo, int $classId, int $userId, bool $isAdmin): bool
{
    if ($isAdmin) return true;
    $statement = $pdo->prepare('SELECT 1 FROM teaching_classes WHERE id=? AND teacher_id=? LIMIT 1');
    $statement->execute([$classId, $userId]);
    return (bool) $statement->fetchColumn();
}

function teachingClassStudentNameKey(string $name): string
{
    $name = preg_replace('/[\t ]+/u', ' ', trim($name)) ?? '';
    return mb_strtolower($name, 'UTF-8');
}

function teachingClassStudentNames(string $value): array
{
    // Chỉ tách theo xuống dòng thực tế. Không dùng \R vì một số ký tự Unicode
    // trong tên tiếng Việt có thể bị trình soạn thảo/IME chuẩn hóa không như mong muốn.
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $lines = preg_split('/\n/u', $value) ?: [];
    $uniqueNames = [];
    foreach ($lines as $name) {
        $name = preg_replace('/[\t ]+/u', ' ', trim((string) $name)) ?? '';
        if ($name === '') continue;
        $key = teachingClassStudentNameKey($name);
        if (!isset($uniqueNames[$key])) $uniqueNames[$key] = $name;
    }
    return array_values($uniqueNames);
}

function teachingStudentProgress(PDO $pdo, int $classId, int $studentId): array
{
    $totalStmt = $pdo->prepare('SELECT total_sessions FROM teaching_classes WHERE id=?');
    $totalStmt->execute([$classId]);
    $total = max(0, (int) $totalStmt->fetchColumn());
    $sql = "SELECT
                SUM(CASE WHEN (
                    (ts.makeup_student_id IS NULL AND ts.attendance_status<>'absent' AND COALESCE(sa.attendance_status,'present')<>'absent')
                    OR (ts.makeup_student_id=? AND ts.attendance_status<>'absent')
                ) THEN 1 ELSE 0 END) AS eligible,
                SUM(CASE WHEN (
                    (ts.makeup_student_id IS NULL AND ts.attendance_status='present' AND COALESCE(sa.attendance_status,'present')='present')
                    OR (ts.makeup_student_id=? AND ts.attendance_status='present')
                ) THEN 1 ELSE 0 END) AS completed
            FROM teaching_schedule_slots ts
            LEFT JOIN teaching_schedule_student_attendance sa ON sa.slot_id=ts.id AND sa.student_id=?
            JOIN teaching_class_students student ON student.id=? AND student.teaching_class_id=ts.teaching_class_id
            WHERE ts.teaching_class_id=? AND (ts.makeup_student_id IS NULL OR ts.makeup_student_id=?)
                AND (student.completed_on IS NULL OR ts.teaching_date<=student.completed_on)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$studentId, $studentId, $studentId, $studentId, $classId, $studentId]);
    $progress = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['total' => $total, 'eligible' => (int) ($progress['eligible'] ?? 0), 'completed' => (int) ($progress['completed'] ?? 0)];
}

function rebalanceStudentSchedule(PDO $pdo, int $classId, int $studentId, int $userId, ?int $protectedSlotId = null): array
{
    $progress = teachingStudentProgress($pdo, $classId, $studentId);
    $statusStmt = $pdo->prepare('SELECT completed_on FROM teaching_class_students WHERE id=? AND teaching_class_id=?');
    $statusStmt->execute([$studentId, $classId]);
    if ($statusStmt->fetchColumn()) return ['progress' => $progress, 'added_slots' => [], 'deleted_slot_ids' => []];
    $deletedIds = [];
    $deleteStmt = $pdo->prepare('DELETE FROM teaching_schedule_slots WHERE id=? AND teaching_class_id=? AND makeup_student_id=?');
    for ($guard = 0; $guard < 500 && $progress['total'] > 0 && ($progress['eligible'] > $progress['total'] || $progress['completed'] >= $progress['total']); $guard++) {
        $params = [$classId, $studentId];
        $excludeSql = '';
        if ($protectedSlotId !== null && $protectedSlotId > 0) {
            $excludeSql = ' AND id<>?';
            $params[] = $protectedSlotId;
        }
        $lastPending = $pdo->prepare("SELECT id FROM teaching_schedule_slots WHERE teaching_class_id=? AND makeup_student_id=? AND attendance_status='pending' AND teaching_date>=CURDATE(){$excludeSql} ORDER BY teaching_date DESC, start_time DESC, end_time DESC, id DESC LIMIT 1");
        $lastPending->execute($params);
        $slotId = (int) $lastPending->fetchColumn();
        if ($slotId <= 0) break;
        $deleteStmt->execute([$slotId, $classId, $studentId]);
        $deletedIds[] = $slotId;
        $progress = teachingStudentProgress($pdo, $classId, $studentId);
    }

    $addedSlots = [];
    if ($progress['total'] <= 0 || $progress['completed'] >= $progress['total'] || $progress['eligible'] >= $progress['total']) {
        return ['progress' => $progress, 'added_slots' => $addedSlots, 'deleted_slot_ids' => $deletedIds];
    }
    $configStmt = $pdo->prepare('SELECT planned_weekdays, planned_start_date, planned_start_time, planned_end_time FROM teaching_classes WHERE id=?');
    $configStmt->execute([$classId]);
    $config = $configStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $days = plannedWeekdays($config['planned_weekdays'] ?? '');
    if (!$days || empty($config['planned_start_date']) || empty($config['planned_start_time']) || empty($config['planned_end_time'])) {
        return ['progress' => $progress, 'added_slots' => $addedSlots, 'deleted_slot_ids' => $deletedIds];
    }
    $lastStmt = $pdo->prepare('SELECT MAX(teaching_date) FROM teaching_schedule_slots WHERE teaching_class_id=?');
    $lastStmt->execute([$classId]);
    $lastDate = (string) ($lastStmt->fetchColumn() ?: $config['planned_start_date']);
    $cursor = (new DateTimeImmutable($lastDate))->modify('+1 day');
    $insert = $pdo->prepare('INSERT INTO teaching_schedule_slots (teaching_class_id, teaching_date, start_time, end_time, is_makeup, makeup_student_id, created_by) VALUES (?, ?, ?, ?, 1, ?, ?)');
    $needed = $progress['total'] - $progress['eligible'];
    for ($guard = 0; $needed > 0 && $guard < 3660; $guard++, $cursor = $cursor->modify('+1 day')) {
        if (!in_array((int) $cursor->format('N'), $days, true)) continue;
        $insert->execute([$classId, $cursor->format('Y-m-d'), $config['planned_start_time'], $config['planned_end_time'], $studentId, $userId]);
        $addedSlots[] = [
            'id' => (int) $pdo->lastInsertId(),
            'date' => $cursor->format('Y-m-d'),
            'start_time' => scheduleTime24($config['planned_start_time']),
            'end_time' => scheduleTime24($config['planned_end_time']),
            'student_id' => $studentId,
        ];
        $needed--;
    }
    $progress = teachingStudentProgress($pdo, $classId, $studentId);
    return ['progress' => $progress, 'added_slots' => $addedSlots, 'deleted_slot_ids' => $deletedIds];
}

function scheduleResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    $payload = json_decode((string) file_get_contents('php://input'), true) ?: [];
    try {
        verifyCsrfToken((string) ($payload['csrf_token'] ?? ''));
        $action = (string) ($payload['action'] ?? '');
        if ($action === 'create_shift_preset') {
            $name = trim((string) ($payload['name'] ?? ''));
            $start = scheduleTime24($payload['start_time'] ?? '');
            $end = scheduleTime24($payload['end_time'] ?? '');
            $majorShift = (string) ($payload['major_shift'] ?? '');
            if (!in_array($majorShift, ['morning', 'afternoon', 'evening'], true)) {
                $majorShift = scheduleMajorShift($start);
            }
            if ($name === '' || mb_strlen($name) > 80 || $start === '' || $end === '' || $start >= $end) {
                throw new RuntimeException('Tên ca hoặc khung giờ không hợp lệ.');
            }
            $existingPreset = $pdo->prepare('SELECT 1 FROM teaching_shift_presets WHERE name=? LIMIT 1');
            $existingPreset->execute([$name]);
            if ($existingPreset->fetchColumn()) throw new RuntimeException('Tên ca này đã tồn tại. Hãy dùng tên khác hoặc chọn ca có sẵn.');
            $stmt = $pdo->prepare('INSERT INTO teaching_shift_presets (name, start_time, end_time, major_shift, created_by) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$name, $start, $end, $majorShift, (int) $_SESSION['user_id']]);
            $presetId = (int) $pdo->lastInsertId();
            writeAuditLog($pdo, 'teaching_schedule.shift_preset_created', 'teaching_shift_preset', $presetId, ['name' => $name, 'start_time' => $start, 'end_time' => $end]);
            scheduleResponse(['ok' => true, 'preset' => ['id' => $presetId, 'name' => $name, 'start_time' => $start, 'end_time' => $end, 'major_shift' => $majorShift]]);
        }
        if ($action === 'reorder_classes') {
            $classIds = array_values(array_unique(array_filter(array_map('intval', (array) ($payload['class_ids'] ?? [])))));
            if (!$classIds) throw new RuntimeException('Danh sách lớp không hợp lệ.');
            foreach ($classIds as $classId) {
                if (!canManageTeachingClass($pdo, $classId, (int) $_SESSION['user_id'], $canManageAllSchedules)) {
                    throw new RuntimeException('Bạn không có quyền sắp xếp một hoặc nhiều lớp.');
                }
            }
            $pdo->beginTransaction();
            try {
                $update = $pdo->prepare('UPDATE teaching_classes SET sort_order=? WHERE id=?');
                foreach ($classIds as $position => $classId) $update->execute([($position + 1) * 10, $classId]);
                $pdo->commit();
                writeAuditLog($pdo, 'teaching_schedule.classes_reordered', 'teaching_class', null, ['class_ids' => $classIds]);
                scheduleResponse(['ok' => true]);
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        }
        $classId = (int) ($payload['class_id'] ?? 0);
        if ($classId <= 0) throw new RuntimeException('Lớp học không hợp lệ.');
        if ($action === 'get_student_progress') {
            $access = $pdo->prepare('SELECT tc.id, tc.total_sessions, (SELECT COUNT(*) FROM teaching_schedule_slots ts WHERE ts.teaching_class_id=tc.id AND ts.makeup_student_id IS NULL) AS regular_total FROM teaching_classes tc WHERE tc.id=?' . ($canManageAllSchedules ? '' : ' AND (tc.teacher_id=? OR EXISTS (SELECT 1 FROM teaching_schedule_slots own_ts WHERE own_ts.teaching_class_id=tc.id AND own_ts.substitute_teacher_id=?))'));
            $access->execute($canManageAllSchedules ? [$classId] : [$classId, (int) $_SESSION['user_id'], (int) $_SESSION['user_id']]);
            $class = $access->fetch(PDO::FETCH_ASSOC);
            if (!$class) throw new RuntimeException('Không có quyền xem tiến độ lớp này.');
            $students = teachingProgressExportStudents($pdo, [$class]);
            $total = (int) $class['total_sessions'] > 0 ? (int) $class['total_sessions'] : (int) $class['regular_total'];
            scheduleResponse(['ok' => true, 'students' => $students[$classId] ?? [], 'total' => $total, 'can_manage' => canManageTeachingClass($pdo, $classId, (int) $_SESSION['user_id'], $canManageAllSchedules)]);
        }
        if (!canManageTeachingClass($pdo, $classId, (int) $_SESSION['user_id'], $canManageAllSchedules)) throw new RuntimeException('Bạn không có quyền sửa lịch của lớp này.');

        if ($action === 'set_student_completion') {
            $studentId = (int) ($payload['student_id'] ?? 0);
            $complete = $payload['completed'] ?? null;
            if ($studentId <= 0 || !is_bool($complete)) throw new RuntimeException('Thông tin học viên không hợp lệ.');
            $pdo->beginTransaction();
            try {
                $lock = $pdo->prepare('SELECT id FROM teaching_classes WHERE id=? FOR UPDATE');
                $lock->execute([$classId]);
                $student = $pdo->prepare('SELECT id FROM teaching_class_students WHERE id=? AND teaching_class_id=? FOR UPDATE');
                $student->execute([$studentId, $classId]);
                if (!$student->fetchColumn()) throw new RuntimeException('Học viên không còn thuộc lớp này.');
                $update = $pdo->prepare('UPDATE teaching_class_students SET completed_on=' . ($complete ? 'COALESCE(completed_on, ?)' : '?') . ' WHERE id=? AND teaching_class_id=?');
                $update->execute([$complete ? date('Y-m-d') : null, $studentId, $classId]);
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
            writeAuditLog($pdo, 'teaching_schedule.student_completion_updated', 'teaching_class_student', $studentId, ['class_id' => $classId, 'completed' => $complete]);
            scheduleResponse(['ok' => true]);
        }

        if ($action === 'get_class') {
            $stmt = $pdo->prepare('SELECT tc.id, tc.class_name, tc.notes, tc.total_sessions, tc.planned_weekdays, tc.planned_start_date, tc.planned_start_time, tc.planned_end_time, tc.planned_second_start_time, tc.planned_second_end_time, tc.time_shift, tc.teacher_id, tc.status,
                GROUP_CONCAT(DISTINCT tcs.student_name ORDER BY tcs.student_name SEPARATOR "\\n") AS students
                FROM teaching_classes tc LEFT JOIN teaching_class_students tcs ON tcs.teaching_class_id=tc.id WHERE tc.id=? GROUP BY tc.id');
            $stmt->execute([$classId]);
            $class = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$class) throw new RuntimeException('Không tìm thấy lớp học.');
            scheduleResponse(['ok' => true, 'class' => $class]);
        }

        if ($action === 'save_slot') {
            $date = (string) ($payload['date'] ?? '');
            $start = scheduleTime24($payload['start_time'] ?? '');
            $end = scheduleTime24($payload['end_time'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $start === '' || $end === '' || $start >= $end) {
                throw new RuntimeException('Ngày hoặc khung giờ không hợp lệ.');
            }
            $slotId = (int) ($payload['slot_id'] ?? 0);
            $isNewSlot = $slotId <= 0;
            $attendanceStatus = 'pending';
            $deletedSlotIds = [];
            if ($slotId > 0) {
                $slotLookup = $pdo->prepare('SELECT attendance_status FROM teaching_schedule_slots WHERE id=? AND teaching_class_id=? LIMIT 1');
                $slotLookup->execute([$slotId, $classId]);
                $attendanceStatus = (string) $slotLookup->fetchColumn();
                if ($attendanceStatus === '') throw new RuntimeException('Không tìm thấy buổi dạy cần sửa.');
                $classConfig = $pdo->prepare('SELECT planned_weekdays FROM teaching_classes WHERE id=?');
                $classConfig->execute([$classId]);
                $isMakeup = in_array((int) (new DateTimeImmutable($date))->format('N'), plannedWeekdays((string) $classConfig->fetchColumn()), true) ? 0 : 1;
                $substituteTeacherId = (int) ($payload['substitute_teacher_id'] ?? 0) ?: null;
                $stmt = $pdo->prepare('UPDATE teaching_schedule_slots SET teaching_date=?, start_time=?, end_time=?, is_makeup=?, substitute_teacher_id=? WHERE id=? AND teaching_class_id=?');
                $stmt->execute([$date, $start, $end, $isMakeup, $substituteTeacherId, $slotId, $classId]);
            } else {
                $classConfig = $pdo->prepare('SELECT planned_weekdays FROM teaching_classes WHERE id=?');
                $classConfig->execute([$classId]);
                $isMakeup = in_array((int) (new DateTimeImmutable($date))->format('N'), plannedWeekdays((string) $classConfig->fetchColumn()), true) ? 0 : 1;
                $substituteTeacherId = (int) ($payload['substitute_teacher_id'] ?? 0) ?: null;
                $pdo->beginTransaction();
                try {
                    $lockClass = $pdo->prepare('SELECT id FROM teaching_classes WHERE id=? FOR UPDATE');
                    $lockClass->execute([$classId]);
                    $beforeSlotsStmt = $pdo->prepare('SELECT id FROM teaching_schedule_slots WHERE teaching_class_id=?');
                    $beforeSlotsStmt->execute([$classId]);
                    $beforeSlotIds = array_map('intval', $beforeSlotsStmt->fetchAll(PDO::FETCH_COLUMN));
                    $stmt = $pdo->prepare('INSERT INTO teaching_schedule_slots (teaching_class_id, teaching_date, start_time, end_time, is_makeup, substitute_teacher_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([$classId, $date, $start, $end, $isMakeup, $substituteTeacherId, (int) $_SESSION['user_id']]);
                    $slotId = (int) $pdo->lastInsertId();
                    rebalancePlannedSchedule($pdo, $classId, (int) $_SESSION['user_id'], true, null, $slotId);
                    $afterSlotsStmt = $pdo->prepare('SELECT id FROM teaching_schedule_slots WHERE teaching_class_id=?');
                    $afterSlotsStmt->execute([$classId]);
                    $afterSlotIds = array_map('intval', $afterSlotsStmt->fetchAll(PDO::FETCH_COLUMN));
                    $deletedSlotIds = array_values(array_diff($beforeSlotIds, $afterSlotIds));
                    $pdo->commit();
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $error;
                }
            }
            writeAuditLog($pdo, 'teaching_schedule.slot_saved', 'teaching_schedule_slot', $slotId, ['class_id' => $classId, 'date' => $date]);
            scheduleResponse(['ok' => true, 'slot' => [
                'id' => $slotId,
                'class_id' => $classId,
                'date' => $date,
                'start_time' => $start,
                'end_time' => $end,
                'substitute_teacher_id' => $substituteTeacherId,
                'attendance_status' => $attendanceStatus,
            ], 'is_new_slot' => $isNewSlot, 'deleted_slot_ids' => $deletedSlotIds]);
        }
        if ($action === 'set_attendance') {
            $slotId = (int) ($payload['slot_id'] ?? 0);
            $attendanceStatus = (string) ($payload['attendance_status'] ?? '');
            if ($slotId <= 0 || !in_array($attendanceStatus, ['present', 'absent'], true)) {
                throw new RuntimeException('Trạng thái buổi học không hợp lệ.');
            }

            $pdo->beginTransaction();
            try {
                $lockClass = $pdo->prepare('SELECT id FROM teaching_classes WHERE id=? FOR UPDATE');
                $lockClass->execute([$classId]);
                $slotLookup = $pdo->prepare('SELECT teaching_date, attendance_status, makeup_student_id FROM teaching_schedule_slots WHERE id=? AND teaching_class_id=? FOR UPDATE');
                $slotLookup->execute([$slotId, $classId]);
                $slot = $slotLookup->fetch(PDO::FETCH_ASSOC);
                if (!$slot) throw new RuntimeException('Không tìm thấy buổi học cần xác nhận.');
                if ((string) $slot['teaching_date'] > date('Y-m-d')) throw new RuntimeException('Chưa thể xác nhận một buổi học trong tương lai.');
                if (!empty($slot['makeup_student_id'])) throw new RuntimeException('Buổi bù cá nhân cần được điểm danh theo đúng học viên.');

                $updateAttendance = $pdo->prepare('UPDATE teaching_schedule_slots SET attendance_status=? WHERE id=? AND teaching_class_id=?');
                $updateAttendance->execute([$attendanceStatus, $slotId, $classId]);
                rebalancePlannedSchedule(
                    $pdo,
                    $classId,
                    (int) $_SESSION['user_id'],
                    $attendanceStatus === 'present',
                    $attendanceStatus === 'absent' ? (string) $slot['teaching_date'] : null,
                    $slotId
                );
                $studentStmt = $pdo->prepare('SELECT id FROM teaching_class_students WHERE teaching_class_id=?');
                $studentStmt->execute([$classId]);
                $studentIds = array_map('intval', $studentStmt->fetchAll(PDO::FETCH_COLUMN));
                if (count($studentIds) >= 2) {
                    foreach ($studentIds as $studentId) {
                        rebalanceStudentSchedule($pdo, $classId, $studentId, (int) $_SESSION['user_id']);
                    }
                }
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
            writeAuditLog($pdo, 'teaching_schedule.attendance_updated', 'teaching_schedule_slot', $slotId, [
                'class_id' => $classId,
                'attendance_status' => $attendanceStatus,
            ]);
            scheduleResponse([
                'ok' => true,
                'attendance_status' => $attendanceStatus,
                'message' => $attendanceStatus === 'present'
                    ? 'Đã xác nhận lớp có học.'
                    : 'Đã ghi nhận lớp vắng và tự xếp thêm một buổi ở cuối lịch.',
            ]);
        }
        if ($action === 'set_student_attendance') {
            $slotId = (int) ($payload['slot_id'] ?? 0);
            $studentId = (int) ($payload['student_id'] ?? 0);
            $attendanceStatus = (string) ($payload['attendance_status'] ?? '');
            if ($slotId <= 0 || $studentId <= 0 || !in_array($attendanceStatus, ['present', 'absent'], true)) {
                throw new RuntimeException('Thông tin điểm danh học viên không hợp lệ.');
            }

            $pdo->beginTransaction();
            try {
                $lockClass = $pdo->prepare('SELECT id FROM teaching_classes WHERE id=? FOR UPDATE');
                $lockClass->execute([$classId]);
                $studentsStmt = $pdo->prepare('SELECT id, student_name, completed_on FROM teaching_class_students WHERE teaching_class_id=? ORDER BY student_name, id');
                $studentsStmt->execute([$classId]);
                $classStudents = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);
                if (count($classStudents) < 2) throw new RuntimeException('Điểm danh riêng chỉ áp dụng cho lớp có từ 2 học viên.');
                $studentNames = [];
                foreach ($classStudents as $classStudent) $studentNames[(int) $classStudent['id']] = (string) $classStudent['student_name'];
                if (!isset($studentNames[$studentId])) throw new RuntimeException('Học viên không còn thuộc lớp này.');

                $slotLookup = $pdo->prepare('SELECT teaching_date, attendance_status, makeup_student_id FROM teaching_schedule_slots WHERE id=? AND teaching_class_id=? FOR UPDATE');
                $slotLookup->execute([$slotId, $classId]);
                $slot = $slotLookup->fetch(PDO::FETCH_ASSOC);
                if (!$slot) throw new RuntimeException('Không tìm thấy buổi học cần điểm danh.');
                if ((string) $slot['teaching_date'] > date('Y-m-d')) throw new RuntimeException('Chưa thể điểm danh một buổi học trong tương lai.');
                foreach ($classStudents as $classStudent) {
                    if ((int) $classStudent['id'] === $studentId && $classStudent['completed_on'] !== null && (string) $slot['teaching_date'] > $classStudent['completed_on']) {
                        throw new RuntimeException('Học viên đã kết thúc trước buổi học này.');
                    }
                }

                $makeupStudentId = (int) ($slot['makeup_student_id'] ?? 0);
                if ($makeupStudentId > 0) {
                    if ($makeupStudentId !== $studentId) throw new RuntimeException('Buổi bù này không thuộc học viên đã chọn.');
                    $pdo->prepare('UPDATE teaching_schedule_slots SET attendance_status=? WHERE id=? AND teaching_class_id=?')->execute([$attendanceStatus, $slotId, $classId]);
                } else {
                    // Điểm danh một người đồng nghĩa lớp đã diễn ra; trạng thái cá nhân
                    // sẽ ghi đè Có học mặc định của lớp cho riêng học viên đó.
                    $pdo->prepare("UPDATE teaching_schedule_slots SET attendance_status='present' WHERE id=? AND teaching_class_id=?")->execute([$slotId, $classId]);
                    $upsert = $pdo->prepare("INSERT INTO teaching_schedule_student_attendance (slot_id, student_id, attendance_status) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE attendance_status=VALUES(attendance_status)");
                    $upsert->execute([$slotId, $studentId, $attendanceStatus]);
                    rebalancePlannedSchedule($pdo, $classId, (int) $_SESSION['user_id'], true, null, $slotId);
                }

                $targetResult = null;
                foreach (array_keys($studentNames) as $classStudentId) {
                    $result = rebalanceStudentSchedule($pdo, $classId, (int) $classStudentId, (int) $_SESSION['user_id'], $classStudentId === $studentId ? $slotId : null);
                    if ((int) $classStudentId === $studentId) $targetResult = $result;
                }
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
            writeAuditLog($pdo, 'teaching_schedule.student_attendance_updated', 'teaching_schedule_slot', $slotId, [
                'class_id' => $classId,
                'student_id' => $studentId,
                'attendance_status' => $attendanceStatus,
            ]);
            $progress = $targetResult['progress'] ?? teachingStudentProgress($pdo, $classId, $studentId);
            scheduleResponse([
                'ok' => true,
                'student_id' => $studentId,
                'student_name' => $studentNames[$studentId],
                'attendance_status' => $attendanceStatus,
                'progress' => $progress,
                'added_slots' => $targetResult['added_slots'] ?? [],
                'deleted_slot_ids' => $targetResult['deleted_slot_ids'] ?? [],
                'message' => $attendanceStatus === 'absent' && $progress['completed'] < $progress['total']
                    ? 'Đã ghi nhận vắng và cân lịch bù riêng cho học viên.'
                    : 'Đã cập nhật điểm danh học viên.',
            ]);
        }
        if ($action === 'delete_slot') {
            $slotId = (int) ($payload['slot_id'] ?? 0);
            $result = teachingScheduleDeleteSlot($pdo, $classId, $slotId, (int) $_SESSION['user_id'], $canManageAllSchedules);
            writeAuditLog($pdo, 'teaching_schedule.slot_deleted', 'teaching_schedule_slot', $slotId, ['class_id' => $classId]);
            $message = $result['added_slots'] ? 'Đã xóa buổi dạy và xếp buổi thay thế phía sau.' : 'Đã xóa buổi dạy.';
            scheduleResponse(['ok' => true, ...$result, 'message' => $message]);
        }
        throw new RuntimeException('Thao tác không hợp lệ.');
    } catch (Throwable $error) {
        scheduleResponse(['ok' => false, 'message' => $error->getMessage()], 422);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'create_class') {
        $className = trim((string) ($_POST['class_name'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $totalSessions = max(0, min(500, (int) ($_POST['total_sessions'] ?? 0)));
        $plannedDays = plannedWeekdays($_POST['planned_weekdays'] ?? []);
        $plannedStartDate = (string) ($_POST['planned_start_date'] ?? '');
        $plannedStartTime = scheduleTime24($_POST['planned_start_time'] ?? '');
        $plannedEndTime = scheduleTime24($_POST['planned_end_time'] ?? '');
        $useSecondDailyShift = (string) ($_POST['use_second_daily_shift'] ?? '') === '1';
        $plannedSecondStartTime = $useSecondDailyShift ? scheduleTime24($_POST['planned_second_start_time'] ?? '') : '';
        $plannedSecondEndTime = $useSecondDailyShift ? scheduleTime24($_POST['planned_second_end_time'] ?? '') : '';
        $timeShift = (string) ($_POST['time_shift'] ?? 'morning');
        if (!in_array($timeShift, ['morning', 'afternoon', 'evening'], true)) $timeShift = 'morning';
        if ($totalSessions > 0 && $plannedStartTime !== '') $timeShift = scheduleMajorShift($plannedStartTime, $timeShift);
        $teacherId = $canManageAllSchedules ? ((int) ($_POST['teacher_id'] ?? 0) ?: null) : (int) $_SESSION['user_id'];
        $names = teachingClassStudentNames((string) ($_POST['student_names'] ?? ''));
        if ($className === '') {
            $_SESSION['error'] = 'Vui lòng nhập tên lớp.';
        } elseif ($totalSessions > 0 && (!$plannedDays || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $plannedStartDate) || $plannedStartTime === '' || $plannedEndTime === '' || $plannedStartTime >= $plannedEndTime)) {
            $_SESSION['error'] = 'Vui lòng nhập đủ số buổi, thứ học, ngày bắt đầu và giờ học dự kiến.';
        } elseif ($totalSessions > 0 && $useSecondDailyShift && ($plannedSecondStartTime === '' || $plannedSecondEndTime === '' || $plannedSecondStartTime >= $plannedSecondEndTime || $plannedSecondStartTime < $plannedEndTime)) {
            $_SESSION['error'] = 'Ca thứ hai phải có giờ hợp lệ, bắt đầu sau khi ca thứ nhất kết thúc và không được trùng giờ.';
        } else {
            $pdo->beginTransaction();
            try {
                $nextOrder = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM teaching_classes')->fetchColumn();
                $stmt = $pdo->prepare('INSERT INTO teaching_classes (class_name, notes, total_sessions, planned_weekdays, planned_start_date, planned_start_time, planned_end_time, planned_second_start_time, planned_second_end_time, time_shift, teacher_id, created_by, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([$className, $notes ?: null, $totalSessions ?: null, $plannedDays ? implode(',', $plannedDays) : null, $totalSessions ? $plannedStartDate : null, $totalSessions ? $plannedStartTime : null, $totalSessions ? $plannedEndTime : null, $totalSessions && $useSecondDailyShift ? $plannedSecondStartTime : null, $totalSessions && $useSecondDailyShift ? $plannedSecondEndTime : null, $timeShift, $teacherId, (int) $_SESSION['user_id'], $nextOrder]);
                $classId = (int) $pdo->lastInsertId();
                $studentInsert = $pdo->prepare('INSERT INTO teaching_class_students (teaching_class_id, student_name, student_id) VALUES (?, ?, NULL)');
                foreach ($names as $name) $studentInsert->execute([$classId, mb_substr($name, 0, 191, 'UTF-8')]);
                appendPlannedSlots($pdo, $classId, (int) $_SESSION['user_id']);
                $pdo->commit();
                $studentCount = count($names);
                writeAuditLog($pdo, 'teaching_schedule.class_created', 'teaching_class', $classId, ['class_name' => $className, 'student_count' => $studentCount]);
                $_SESSION['success'] = 'Đã tạo lớp và xếp ' . $studentCount . ' học viên.';
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $_SESSION['error'] = 'Không thể tạo lớp: ' . $error->getMessage();
            }
        }
    } elseif ($action === 'delete_class') {
        $classId = (int) ($_POST['class_id'] ?? 0);
        if ($classId <= 0 || !canManageTeachingClass($pdo, $classId, (int) $_SESSION['user_id'], $canManageAllSchedules)) {
            $_SESSION['error'] = 'Bạn không có quyền xóa lớp này.';
        } else {
            try {
                $className = teachingScheduleDeleteClass($pdo, $classId, (int) $_SESSION['user_id'], $canManageAllSchedules);
                writeAuditLog($pdo, 'teaching_schedule.class_deleted', 'teaching_class', $classId, ['class_name' => $className]);
                $_SESSION['success'] = 'Đã xóa nhóm lịch “' . $className . '” và toàn bộ buổi dạy của nhóm.';
            } catch (Throwable $error) {
                error_log('Teaching class deletion failed: ' . $error->getMessage());
                $_SESSION['error'] = ($error instanceof DomainException || ($error instanceof RuntimeException && !($error instanceof PDOException)))
                    ? $error->getMessage() : 'Không thể xóa nhóm lịch. Vui lòng thử lại hoặc liên hệ quản trị viên.';
            }
        }
    } elseif ($action === 'complete_class') {
        $classId = (int) ($_POST['class_id'] ?? 0);
        if ($classId <= 0 || !canManageTeachingClass($pdo, $classId, (int) $_SESSION['user_id'], $canManageAllSchedules)) {
            $_SESSION['error'] = 'Bạn không có quyền kết thúc lớp này.';
        } else {
            $pdo->prepare("UPDATE teaching_classes SET status='completed' WHERE id=?")->execute([$classId]);
            writeAuditLog($pdo, 'teaching_schedule.class_completed', 'teaching_class', $classId);
            $_SESSION['success'] = 'Đã kết thúc lớp. Bạn vẫn có thể xem lại lớp trong các tuần lớp còn hoạt động.';
        }
    } elseif ($action === 'pause_class' || $action === 'resume_class') {
        $classId = (int) ($_POST['class_id'] ?? 0);
        if ($classId <= 0 || !canManageTeachingClass($pdo, $classId, (int) $_SESSION['user_id'], $canManageAllSchedules)) {
            $_SESSION['error'] = 'Bạn không có quyền thay đổi trạng thái lớp này.';
        } else {
            $newStatus = $action === 'pause_class' ? 'paused' : 'active';
            $pdo->prepare('UPDATE teaching_classes SET status=? WHERE id=?')->execute([$newStatus, $classId]);
            writeAuditLog($pdo, 'teaching_schedule.class_' . $newStatus, 'teaching_class', $classId);
            $_SESSION['success'] = $newStatus === 'paused' ? 'Đã tạm dừng lớp. Bạn có thể mở lại từ nút “Lớp tạm dừng”.' : 'Đã mở lại lớp.';
        }
    } elseif ($action === 'move_class') {
        $classId = (int) ($_POST['class_id'] ?? 0);
        $direction = (string) ($_POST['direction'] ?? '');
        if (!in_array($direction, ['up', 'down'], true) || $classId <= 0 || !canManageTeachingClass($pdo, $classId, (int) $_SESSION['user_id'], $canManageAllSchedules)) {
            $_SESSION['error'] = 'Không thể thay đổi thứ tự lớp.';
        } else {
            $currentStmt = $pdo->prepare('SELECT id, sort_order, status FROM teaching_classes WHERE id=?');
            $currentStmt->execute([$classId]);
            $current = $currentStmt->fetch(PDO::FETCH_ASSOC);
            if ($current) {
                $operator = $direction === 'up' ? '<' : '>';
                $orderBy = $direction === 'up' ? 'DESC' : 'ASC';
                $scope = $canManageAllSchedules ? '' : ' AND teacher_id=' . (int) $_SESSION['user_id'];
                $neighborStmt = $pdo->prepare("SELECT id, sort_order FROM teaching_classes WHERE status=? AND (sort_order {$operator} ? OR (sort_order=? AND id " . ($direction === 'up' ? '<' : '>') . " ?)) {$scope} ORDER BY sort_order {$orderBy}, id {$orderBy} LIMIT 1");
                $neighborStmt->execute([$current['status'], (int) $current['sort_order'], (int) $current['sort_order'], $classId]);
                $neighbor = $neighborStmt->fetch(PDO::FETCH_ASSOC);
                if ($neighbor) {
                    $pdo->beginTransaction();
                    try {
                        $pdo->prepare('UPDATE teaching_classes SET sort_order=? WHERE id=?')->execute([(int) $neighbor['sort_order'], $classId]);
                        $pdo->prepare('UPDATE teaching_classes SET sort_order=? WHERE id=?')->execute([(int) $current['sort_order'], (int) $neighbor['id']]);
                        $pdo->commit();
                        writeAuditLog($pdo, 'teaching_schedule.class_reordered', 'teaching_class', $classId, ['direction' => $direction]);
                    } catch (Throwable $error) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        $_SESSION['error'] = 'Không thể đổi thứ tự lớp: ' . $error->getMessage();
                    }
                }
            }
        }
    } elseif ($action === 'update_class') {
        $classId = (int) ($_POST['class_id'] ?? 0);
        $className = trim((string) ($_POST['class_name'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $timeShift = (string) ($_POST['time_shift'] ?? 'morning');
        if (!in_array($timeShift, ['morning', 'afternoon', 'evening'], true)) $timeShift = 'morning';
        $updateSchedule = (string) ($_POST['update_schedule'] ?? '') === '1';
        $totalSessions = max(0, min(500, (int) ($_POST['total_sessions'] ?? 0)));
        $plannedDays = plannedWeekdays($_POST['planned_weekdays'] ?? []);
        $scheduleApplyDate = (string) ($_POST['schedule_apply_date'] ?? '');
        $plannedStartTime = scheduleTime24($_POST['planned_start_time'] ?? '');
        $plannedEndTime = scheduleTime24($_POST['planned_end_time'] ?? '');
        $useSecondDailyShift = (string) ($_POST['use_second_daily_shift'] ?? '') === '1';
        $plannedSecondStartTime = $useSecondDailyShift ? scheduleTime24($_POST['planned_second_start_time'] ?? '') : '';
        $plannedSecondEndTime = $useSecondDailyShift ? scheduleTime24($_POST['planned_second_end_time'] ?? '') : '';
        if ($updateSchedule && $totalSessions > 0 && $plannedStartTime !== '') $timeShift = scheduleMajorShift($plannedStartTime, $timeShift);
        if ($canManageAllSchedules) {
            $teacherId = ((int) ($_POST['teacher_id'] ?? 0) ?: null);
        } else {
            $primaryStmt = $pdo->prepare('SELECT teacher_id FROM teaching_classes WHERE id=?');
            $primaryStmt->execute([$classId]);
            $teacherId = ((int) $primaryStmt->fetchColumn()) ?: null;
        }
        $names = teachingClassStudentNames((string) ($_POST['student_names'] ?? ''));
        if ($classId <= 0 || !canManageTeachingClass($pdo, $classId, (int) $_SESSION['user_id'], $canManageAllSchedules)) {
            $_SESSION['error'] = 'Bạn không có quyền sửa lớp này.';
        } else {
            if ($className === '') {
                $_SESSION['error'] = 'Vui lòng nhập tên lớp.';
            } elseif ($updateSchedule && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduleApplyDate) || $scheduleApplyDate < date('Y-m-d') || ($totalSessions > 0 && (!$plannedDays || $plannedStartTime === '' || $plannedEndTime === '' || $plannedStartTime >= $plannedEndTime)))) {
                $_SESSION['error'] = 'Lịch mới cần có số buổi, thứ học, ngày áp dụng (từ hôm nay) và khung giờ hợp lệ.';
            } elseif ($updateSchedule && $totalSessions > 0 && $useSecondDailyShift && ($plannedSecondStartTime === '' || $plannedSecondEndTime === '' || $plannedSecondStartTime >= $plannedSecondEndTime || $plannedSecondStartTime < $plannedEndTime)) {
                $_SESSION['error'] = 'Ca thứ hai phải bắt đầu sau khi ca thứ nhất kết thúc và không được trùng giờ.';
            } else {
                $pdo->beginTransaction();
                try {
                    if ($updateSchedule) {
                        $pdo->prepare('DELETE FROM teaching_schedule_slots WHERE teaching_class_id=? AND teaching_date>=?')->execute([$classId, $scheduleApplyDate]);
                        $pdo->prepare('UPDATE teaching_classes SET class_name=?, notes=?, teacher_id=?, time_shift=?, total_sessions=?, planned_weekdays=?, planned_start_date=?, planned_start_time=?, planned_end_time=?, planned_second_start_time=?, planned_second_end_time=? WHERE id=?')->execute([
                            $className, $notes ?: null, $teacherId, $timeShift,
                            $totalSessions ?: null, $plannedDays ? implode(',', $plannedDays) : null,
                            $totalSessions ? $scheduleApplyDate : null, $totalSessions ? $plannedStartTime : null, $totalSessions ? $plannedEndTime : null,
                            $totalSessions && $useSecondDailyShift ? $plannedSecondStartTime : null, $totalSessions && $useSecondDailyShift ? $plannedSecondEndTime : null,
                            $classId,
                        ]);
                        if ($totalSessions > 0) appendPlannedSlots($pdo, $classId, (int) $_SESSION['user_id']);
                    } else {
                        $pdo->prepare('UPDATE teaching_classes SET class_name=?, notes=?, teacher_id=?, time_shift=? WHERE id=?')->execute([$className, $notes ?: null, $teacherId, $timeShift, $classId]);
                    }
                    // Lock the roster while synchronizing it so two simultaneous saves cannot add duplicates.
                    $pdo->prepare('SELECT id FROM teaching_classes WHERE id=? FOR UPDATE')->execute([$classId]);
                    $existingStudents = $pdo->prepare('SELECT id, student_name, student_id FROM teaching_class_students WHERE teaching_class_id=? ORDER BY id FOR UPDATE');
                    $existingStudents->execute([$classId]);
                    $selectedNames = [];
                    foreach ($names as $name) $selectedNames[teachingClassStudentNameKey($name)] = $name;
                    $existingNames = [];
                    $existingRosterKeys = [];
                    $deleteStudent = $pdo->prepare('DELETE FROM teaching_class_students WHERE id=? AND teaching_class_id=?');
                    $moveAttendance = $pdo->prepare('UPDATE IGNORE teaching_schedule_student_attendance SET student_id=? WHERE student_id=?');
                    $removeOldAttendance = $pdo->prepare('DELETE FROM teaching_schedule_student_attendance WHERE student_id=?');
                    $moveMakeupSlots = $pdo->prepare('UPDATE teaching_schedule_slots SET makeup_student_id=? WHERE makeup_student_id=?');
                    foreach ($existingStudents->fetchAll(PDO::FETCH_ASSOC) as $student) {
                        $studentRowId = (int) $student['id'];
                        $studentName = (string) $student['student_name'];
                        $studentKey = teachingClassStudentNameKey($studentName);
                        $identityKey = $student['student_id'] === null ? 'free-text' : 'user:' . (int) $student['student_id'];
                        $rosterKey = $studentKey . '|' . $identityKey;
                        if (!isset($selectedNames[$studentKey])) {
                            $deleteStudent->execute([$studentRowId, $classId]);
                        } elseif (isset($existingRosterKeys[$rosterKey])) {
                            $keeperId = $existingRosterKeys[$rosterKey];
                            $moveAttendance->execute([$keeperId, $studentRowId]);
                            $removeOldAttendance->execute([$studentRowId]);
                            $moveMakeupSlots->execute([$keeperId, $studentRowId]);
                            $deleteStudent->execute([$studentRowId, $classId]);
                        } else {
                            $existingRosterKeys[$rosterKey] = $studentRowId;
                            $existingNames[$studentKey] = true;
                        }
                    }
                    $insertStudent = $pdo->prepare('INSERT INTO teaching_class_students (teaching_class_id, student_name, student_id) VALUES (?, ?, NULL)');
                    foreach ($selectedNames as $studentKey => $name) {
                        if (!isset($existingNames[$studentKey])) $insertStudent->execute([$classId, mb_substr($name, 0, 191, 'UTF-8')]);
                    }
                    $pdo->commit();
                    writeAuditLog($pdo, 'teaching_schedule.class_updated', 'teaching_class', $classId, ['class_name' => $className, 'student_count' => count($names), 'schedule_updated' => $updateSchedule, 'schedule_apply_date' => $updateSchedule ? $scheduleApplyDate : null]);
                    $_SESSION['success'] = $updateSchedule ? 'Đã cập nhật lớp và áp dụng lịch mới từ ' . date('d/m/Y', strtotime($scheduleApplyDate)) . '. Các buổi trước ngày này được giữ nguyên.' : 'Đã cập nhật lớp.';
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $_SESSION['error'] = 'Không thể cập nhật lớp: ' . $error->getMessage();
                }
            }
        }
    }
    $redirectDate = (string) ($_POST['date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $redirectDate)) $redirectDate = date('Y-m-d');
    header('Location: teaching_schedule.php?date=' . rawurlencode($redirectDate) . ($showOwnSchedule ? '&scope=mine' : ''));
    exit;
}

$selectedDate = (string) ($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) $selectedDate = date('Y-m-d');
try {
    $selectedDay = new DateTimeImmutable($selectedDate);
} catch (Throwable) {
    $selectedDay = new DateTimeImmutable('today');
    $selectedDate = $selectedDay->format('Y-m-d');
}
$firstDay = $selectedDay->modify('-' . ((int) $selectedDay->format('N') - 1) . ' days');
$lastDay = $firstDay->modify('+6 days');
$month = $selectedDay->format('Y-m');
$previousWeek = $firstDay->modify('-7 days')->format('Y-m-d');
$nextWeek = $firstDay->modify('+7 days')->format('Y-m-d');
$todayDate = date('Y-m-d');
$days = [];
for ($day = $firstDay; $day <= $lastDay; $day = $day->modify('+1 day')) $days[] = $day;
$showCompleted = ((string) ($_GET['show_completed'] ?? '')) === '1';

$substituteTeachers = $pdo->query("SELECT id, name, email FROM users WHERE role IN ('teacher','administrative_staff','admin') AND is_approved=1 AND COALESCE(is_locked,0)=0 ORDER BY name, id")->fetchAll(PDO::FETCH_ASSOC);
$teachers = $canManageAllSchedules ? $substituteTeachers : [];
$rangeStartSql = $pdo->quote($firstDay->format('Y-m-d'));
$rangeEndSql = $pdo->quote($lastDay->format('Y-m-d'));
$classSql =
    "SELECT tc.id, tc.class_name, tc.notes, tc.status, tc.sort_order, tc.time_shift, tc.teacher_id, tc.total_sessions, u.name AS primary_teacher_name, u.name AS teacher_name,
            COALESCE(range_schedule.first_start_time, tc.planned_start_time,
                CASE tc.time_shift WHEN 'afternoon' THEN '12:00:00' WHEN 'evening' THEN '17:30:00' ELSE '00:00:00' END) AS display_start_time,
            COALESCE(range_schedule.first_end_time, tc.planned_end_time, '23:59:59') AS display_end_time,
            CASE
                WHEN COALESCE(range_schedule.first_start_time, tc.planned_start_time, CASE tc.time_shift WHEN 'afternoon' THEN '12:00:00' WHEN 'evening' THEN '17:30:00' ELSE '00:00:00' END) >= '17:30:00' THEN 'evening'
                WHEN COALESCE(range_schedule.first_start_time, tc.planned_start_time, CASE tc.time_shift WHEN 'afternoon' THEN '12:00:00' WHEN 'evening' THEN '17:30:00' ELSE '00:00:00' END) >= '12:00:00' THEN 'afternoon'
                ELSE 'morning'
            END AS display_time_shift,
            GROUP_CONCAT(DISTINCT tcs.student_name ORDER BY tcs.student_name SEPARATOR ', ') AS students,
            COUNT(DISTINCT tcs.id) AS student_count,
            COALESCE(progress.learned_sessions, 0) AS learned_sessions,
            COALESCE(progress.scheduled_sessions, 0) AS scheduled_sessions
     FROM teaching_classes tc
     LEFT JOIN users u ON u.id=tc.teacher_id
     LEFT JOIN (
         SELECT teaching_class_id, MIN(start_time) AS first_start_time, MIN(end_time) AS first_end_time
         FROM teaching_schedule_slots
         WHERE teaching_date BETWEEN {$rangeStartSql} AND {$rangeEndSql}
         GROUP BY teaching_class_id
     ) range_schedule ON range_schedule.teaching_class_id=tc.id
     LEFT JOIN (
         SELECT teaching_class_id,
                SUM(CASE WHEN makeup_student_id IS NULL AND attendance_status='present' THEN 1 ELSE 0 END) AS learned_sessions,
                SUM(CASE WHEN makeup_student_id IS NULL THEN 1 ELSE 0 END) AS scheduled_sessions
         FROM teaching_schedule_slots
         GROUP BY teaching_class_id
     ) progress ON progress.teaching_class_id=tc.id
     LEFT JOIN teaching_class_students tcs ON tcs.teaching_class_id=tc.id";
$classSql .= teachingScheduleClassDatesJoinSql();
if (!$canManageAllSchedules) $classSql .= ' WHERE (tc.teacher_id = ' . (int) $_SESSION['user_id'] . ' OR EXISTS (SELECT 1 FROM teaching_schedule_slots own_ts WHERE own_ts.teaching_class_id=tc.id AND own_ts.substitute_teacher_id=' . (int) $_SESSION['user_id'] . '))';
else $classSql .= ' WHERE 1=1';
$classVisibility = teachingScheduleClassVisibilitySql($firstDay->format('Y-m-d'), $lastDay->format('Y-m-d'), $showCompleted);
$classSql .= ' AND ' . $classVisibility['sql'];
$classSql .= ' GROUP BY tc.id';
$classSql .= " ORDER BY FIELD(display_time_shift, 'morning', 'afternoon', 'evening'), display_start_time, display_end_time, tc.sort_order, tc.id";
$classStmt = $pdo->prepare($classSql);
$classStmt->execute($classVisibility['params']);
$classes = $classStmt->fetchAll();
$shiftGroups = ['morning' => [], 'afternoon' => [], 'evening' => []];
foreach ($classes as $class) {
    $shift = $class['display_time_shift'] ?? $class['time_shift'] ?? 'morning';
    if (!isset($shiftGroups[$shift])) $shift = 'morning';
    $shiftGroups[$shift][] = $class;
}
$shiftLabels = ['morning' => '🌅 BUỔI SÁNG', 'afternoon' => '☀️ BUỔI CHIỀU', 'evening' => '🌙 BUỔI TỐI'];
$shiftColors = ['morning' => '#2563eb', 'afternoon' => '#ea580c', 'evening' => '#7c3aed'];
$pausedSql = "SELECT tc.id, tc.class_name, u.name AS teacher_name FROM teaching_classes tc LEFT JOIN users u ON u.id=tc.teacher_id WHERE tc.status='paused'";
if (!$canManageAllSchedules) $pausedSql .= ' AND tc.teacher_id=' . (int) $_SESSION['user_id'];
$pausedSql .= ' ORDER BY tc.updated_at DESC, tc.id DESC';
$pausedClasses = $pdo->query($pausedSql)->fetchAll();
$slotStmt = $pdo->prepare('SELECT ts.id, ts.teaching_class_id, ts.teaching_date, ts.start_time, ts.end_time, ts.substitute_teacher_id, ts.attendance_status, ts.makeup_student_id, makeup_student.student_name AS makeup_student_name FROM teaching_schedule_slots ts LEFT JOIN teaching_class_students makeup_student ON makeup_student.id=ts.makeup_student_id WHERE ts.teaching_date BETWEEN ? AND ? AND (ts.makeup_student_id IS NULL OR makeup_student.completed_on IS NULL OR ts.teaching_date<=makeup_student.completed_on) ORDER BY ts.teaching_date, ts.start_time, ts.end_time, ts.teaching_class_id, ts.id');
$slotStmt->execute([$firstDay->format('Y-m-d'), $lastDay->format('Y-m-d')]);
$slots = [];
foreach ($slotStmt as $slot) $slots[(int) $slot['teaching_class_id']][$slot['teaching_date']][] = $slot;
$classStudents = [];
if ($classes) {
    $classIds = array_map('intval', array_column($classes, 'id'));
    $studentStmt = $pdo->query('SELECT id, teaching_class_id, student_name, completed_on FROM teaching_class_students WHERE teaching_class_id IN (' . implode(',', $classIds) . ') ORDER BY student_name, id');
    foreach ($studentStmt as $student) $classStudents[(int) $student['teaching_class_id']][] = ['id' => (int) $student['id'], 'name' => (string) $student['student_name'], 'completed_on' => $student['completed_on']];
}
$studentAttendanceMap = [];
$studentAttendanceStmt = $pdo->prepare('SELECT sa.slot_id, sa.student_id, sa.attendance_status FROM teaching_schedule_student_attendance sa JOIN teaching_schedule_slots ts ON ts.id=sa.slot_id WHERE ts.teaching_date BETWEEN ? AND ?');
$studentAttendanceStmt->execute([$firstDay->format('Y-m-d'), $lastDay->format('Y-m-d')]);
foreach ($studentAttendanceStmt as $attendance) $studentAttendanceMap[(int) $attendance['slot_id']][(int) $attendance['student_id']] = (string) $attendance['attendance_status'];
$customShiftStmt = $pdo->query("SELECT id, name, start_time, end_time, major_shift FROM teaching_shift_presets ORDER BY FIELD(major_shift, 'morning', 'afternoon', 'evening'), start_time, end_time, name, id");
$customShiftPresets = $customShiftStmt->fetchAll(PDO::FETCH_ASSOC);
$scheduleTimePresets = [
    ['id' => 'default-morning', 'name' => 'Ca sáng', 'icon' => '🌅', 'start_time' => '08:00', 'end_time' => '11:00', 'major_shift' => 'morning', 'is_default' => true],
    ['id' => 'default-afternoon', 'name' => 'Ca chiều', 'icon' => '☀️', 'start_time' => '14:00', 'end_time' => '17:00', 'major_shift' => 'afternoon', 'is_default' => true],
    ['id' => 'default-evening', 'name' => 'Ca tối', 'icon' => '🌙', 'start_time' => '18:00', 'end_time' => '21:00', 'major_shift' => 'evening', 'is_default' => true],
];
foreach ($customShiftPresets as $preset) {
    $scheduleTimePresets[] = [
        'id' => 'preset-' . (int) $preset['id'],
        'name' => (string) $preset['name'],
        'icon' => '⏰',
        'start_time' => scheduleTime24($preset['start_time']),
        'end_time' => scheduleTime24($preset['end_time']),
        'major_shift' => (string) $preset['major_shift'],
        'is_default' => false,
    ];
}
usort($scheduleTimePresets, static function (array $first, array $second): int {
    return [$first['start_time'], $first['end_time'], $first['name']]
        <=> [$second['start_time'], $second['end_time'], $second['name']];
});

$page_title = $showOwnSchedule ? 'Lịch dạy của tôi' : 'Lịch dạy';
require_once '../includes/header.php';
?>
<style>
.schedule-layout{display:grid;grid-template-columns:minmax(290px,360px) minmax(0,1fr);gap:22px;align-items:start}.schedule-card{padding:24px;background:var(--glass-bg);border:1px solid var(--border-color);border-radius:18px}.schedule-card h2{margin:0 0 18px;font-size:22px}.schedule-form{display:grid;gap:14px}.schedule-form label{display:grid;gap:7px;font-weight:700}.schedule-form textarea{min-height:150px;resize:vertical}.schedule-note{color:var(--text-muted);font-size:13px;line-height:1.55;margin:0}.calendar-wrap{overflow:auto;border:1px solid var(--border-color);border-radius:16px;background:var(--glass-bg);max-height:calc(100vh - 215px)}.schedule-table{border-collapse:separate;border-spacing:0;width:max-content;min-width:100%;font-size:13px}.schedule-table th{position:sticky;top:0;z-index:4;background:#1f517e;color:#fff;text-align:center;padding:12px 8px;border-right:1px solid rgba(255,255,255,.18);border-bottom:1px solid rgba(255,255,255,.2)}.schedule-table th.weekend{background:#3d3d3d}.schedule-table th.info-head{left:0;z-index:6}.schedule-table td{border-right:1px solid var(--border-color);border-bottom:1px solid var(--border-color);padding:6px;min-width:118px;height:68px;background:rgba(255,255,255,.012)}.schedule-table td.info-cell{position:sticky;left:0;z-index:3;min-width:260px;max-width:260px;background:var(--sidebar-bg);padding:10px 12px}.class-head{display:flex;align-items:start;gap:8px;justify-content:space-between}.class-title{font-weight:800;font-size:14px}.class-actions{display:flex;gap:4px}.class-actions form{margin:0}.class-edit,.class-complete,.class-delete{padding:4px 7px;border-radius:7px;background:transparent;cursor:pointer;line-height:1}.class-edit{border:1px solid #57b7ff;color:#85ccff}.class-complete{border:1px solid #17bd86;color:#42d6a5}.class-delete{border:1px solid #ef476f;color:#ff7895}.class-edit:hover{background:rgba(87,183,255,.16)}.class-complete:hover{background:rgba(23,189,134,.16)}.class-delete:hover{background:rgba(239,71,111,.16)}.completed-badge{display:block;width:max-content;margin-top:3px;color:#ffd166;font-size:10px}.class-meta{margin-top:4px;color:var(--text-muted);font-size:12px;line-height:1.45}.schedule-table td.weekend{background:rgba(0,0,0,.2)}.schedule-cell{cursor:pointer;transition:.18s}.schedule-cell:hover{background:rgba(var(--primary-rgb),.12)!important;box-shadow:inset 0 0 0 1px var(--primary)}.slot{display:block;width:100%;padding:6px 8px;border:0;border-radius:7px;background:#b6e5d0;color:#12352a;font:700 12px inherit;cursor:pointer;margin:2px 0}.slot:hover{filter:brightness(1.05)}.empty-cell{color:var(--text-muted);font-size:19px;opacity:0}.schedule-cell:hover .empty-cell{opacity:.65}.month-bar{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;margin-bottom:18px}.month-control{display:flex;align-items:center;gap:9px}.month-control input{width:150px}.schedule-dialog{width:min(440px,calc(100vw - 28px));padding:0;border:1px solid var(--border-color);border-radius:17px;color:var(--text-main);background:var(--sidebar-bg);box-shadow:0 24px 70px rgba(0,0,0,.5)}.schedule-dialog::backdrop{background:rgba(2,6,23,.7)}.schedule-dialog form{display:grid;gap:15px;padding:22px}.dialog-title{margin:0;font-size:21px}.time-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.time-grid label{display:grid;gap:7px;font-weight:700}.dialog-actions{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap}.delete-slot{margin-right:auto}@media(max-width:900px){.schedule-layout{grid-template-columns:1fr}.calendar-wrap{max-height:none}}@media(max-width:600px){.schedule-card{padding:17px}.schedule-table td{min-width:104px}.schedule-table td.info-cell{min-width:210px;max-width:210px}.time-grid{grid-template-columns:1fr}}
</style>
<style>.class-progress{display:inline-flex;align-items:center;gap:5px;margin-top:5px;padding:3px 7px;border:1px solid rgba(34,197,94,.38);border-radius:999px;background:rgba(34,197,94,.1);color:#86efac;font-size:11px;line-height:1.2}.class-progress i{font-size:14px}.class-progress strong{color:#dcfce7}.class-progress.is-complete{border-color:rgba(250,204,21,.48);background:rgba(250,204,21,.1);color:#fde68a}.class-progress.is-complete strong{color:#fef3c7}</style>
<style>.class-head-side{display:grid;flex:0 0 auto;justify-items:end;gap:5px}.class-head-side .class-actions{justify-content:flex-end}.class-head-side .class-progress{margin-top:0;white-space:nowrap}.class-head>.class-title{min-width:0;flex:1}</style>
<style>
.teaching-page-header{display:grid;grid-template-columns:minmax(0,1fr);row-gap:18px;margin-bottom:22px}
.teaching-page-header>h1{margin:0;line-height:1.3}
.teaching-page-header>.schedule-page-actions{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:0;min-height:44px}
.teaching-page-header>.schedule-page-description{margin:0;padding-top:8px;color:var(--text-muted);line-height:1.6}
</style>
<div class="teaching-page-header">
  <h1><i class='bx bx-calendar-event'></i> <?php echo $showOwnSchedule ? 'Lịch dạy của tôi' : 'Lịch dạy'; ?></h1>
  <div class="schedule-page-actions" id="schedule-page-actions">
    <button type="button" class="btn btn-primary" id="open-create-class"><i class='bx bx-plus-circle'></i> Tạo nhóm lịch</button>
  </div>
  <p class="schedule-page-description">Lịch này chỉ dùng để theo dõi và sắp xếp buổi dạy, hoàn toàn độc lập với lớp học và quyền truy cập khóa học trong hệ thống.</p>
</div>
<?php if (!empty($_SESSION['success'])): ?><div class="alert alert-success"><?php echo htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?></div><?php endif; ?>
<?php if (!empty($_SESSION['error'])): ?><div class="alert alert-error"><?php echo htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?></div><?php endif; ?>
<?php
$progressExportContext = ['scope' => $showOwnSchedule ? 'mine' : 'all', 'show_completed' => $showCompleted ? '1' : '0', 'date' => $selectedDate];
require __DIR__ . '/../includes/teaching_progress_export_form.php';
?>
<style>
#complete-class-dialog{width:min(520px,calc(100vw - 28px));max-height:calc(100dvh - 28px);margin:auto;overflow:auto}
#complete-class-dialog .dialog-title{display:flex;align-items:center;gap:10px}
#complete-class-dialog .dialog-title i{color:var(--success,#22c55e);font-size:28px}
#complete-class-dialog .dialog-actions .btn{min-height:44px}
#complete-class-dialog .btn:disabled{opacity:.6;cursor:wait}
</style>
<dialog class="schedule-dialog" id="complete-class-dialog" aria-labelledby="complete-class-title" aria-describedby="complete-class-description">
  <form method="post" id="complete-class-form">
    <?php echo csrfField(); ?>
    <input type="hidden" name="action" value="complete_class">
    <input type="hidden" name="class_id" id="complete-class-id">
    <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES); ?>">
    <input type="hidden" name="scope" value="<?php echo $showOwnSchedule ? 'mine' : 'all'; ?>">
    <h2 class="dialog-title" id="complete-class-title"><i class='bx bx-check-circle'></i> Kết thúc lớp học?</h2>
    <p id="complete-class-description" style="margin:0;line-height:1.6">Bạn muốn kết thúc lớp <strong id="complete-class-name" style="overflow-wrap:anywhere"></strong>? Bạn vẫn có thể xem lại lịch dạy của lớp trong các tuần còn hoạt động.</p>
    <div class="dialog-actions">
      <button type="button" class="btn btn-outline" id="cancel-complete-class" autofocus>Hủy</button>
      <button type="submit" class="btn btn-primary" id="confirm-complete-class"><i class='bx bx-check'></i> Kết thúc lớp</button>
    </div>
  </form>
</dialog>
<style>
#schedule-delete-dialog{width:min(520px,calc(100vw - 28px));max-height:calc(100dvh - 28px);margin:auto;overflow:auto}
#schedule-delete-dialog .dialog-title{display:flex;align-items:center;gap:10px}
#schedule-delete-dialog .dialog-title i{color:var(--danger,#ef4444);font-size:28px}
#schedule-delete-dialog p{margin:0;line-height:1.6;overflow-wrap:anywhere}
#schedule-delete-dialog .dialog-actions .btn{min-height:44px}
#confirm-schedule-delete{background:var(--danger,#ef4444);color:#fff}
.schedule-delete-feedback{position:fixed;right:20px;bottom:24px;z-index:5000;max-width:min(420px,calc(100vw - 40px));margin:0;padding:14px 18px;border:1px solid var(--success,#22c55e);border-radius:12px;background:var(--sidebar-bg);color:var(--text-main);box-shadow:0 10px 30px rgba(0,0,0,.25);line-height:1.5;pointer-events:none}
</style>
<p class="schedule-delete-feedback" id="schedule-delete-feedback" role="status" aria-live="polite" hidden></p>
<dialog class="schedule-dialog" id="schedule-delete-dialog" aria-labelledby="schedule-delete-title" aria-describedby="schedule-delete-description schedule-delete-warning">
  <form method="dialog">
    <h2 class="dialog-title"><i class='bx bx-trash'></i> <span id="schedule-delete-title">Xóa lịch?</span></h2>
    <p id="schedule-delete-description"></p>
    <p class="schedule-note" id="schedule-delete-warning"></p>
    <div class="dialog-actions">
      <button type="button" class="btn btn-outline" id="cancel-schedule-delete" autofocus>Hủy</button>
      <button type="button" class="btn" id="confirm-schedule-delete">Xóa lịch</button>
    </div>
  </form>
</dialog>
<form method="post" id="delete-class-form" hidden>
  <?php echo csrfField(); ?>
  <input type="hidden" name="action" value="delete_class">
  <input type="hidden" name="class_id">
  <input type="hidden" name="date" value="<?php echo htmlspecialchars($selectedDate, ENT_QUOTES); ?>">
  <input type="hidden" name="scope" value="<?php echo $showOwnSchedule ? 'mine' : 'all'; ?>">
</form>
<script src="../assets/js/teaching-schedule-delete.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/teaching-schedule-delete.js'); ?>"></script>
<div class="schedule-layout">
  <section class="schedule-card"><div class="month-bar"><div><h2 style="margin:0"><i class='bx bx-table'></i> Lịch dạy tháng <?php echo $firstDay->format('m/Y'); ?></h2><p class="schedule-note" style="margin-top:6px">Giờ hiển thị theo định dạng 24 giờ. Các nhóm lịch và buổi học tự xếp theo giờ bắt đầu → giờ kết thúc.</p></div><form class="month-control" method="get"><input type="month" name="month" value="<?php echo htmlspecialchars($month); ?>"><button class="btn btn-outline">Xem lịch</button></form></div><div class="calendar-wrap"><table class="schedule-table"><thead><tr><th class="info-head">NHÓM LỊCH / HỌC VIÊN</th><?php foreach ($days as $day): $weekend=(int)$day->format('N')>=6; $isToday=$day->format('Y-m-d')===$todayDate; ?><th class="<?php echo trim(($weekend ? 'weekend ' : '') . ($isToday ? 'today' : '')); ?>"><small><?php echo ['T2','T3','T4','T5','T6','T7','CN'][(int)$day->format('N')-1]; ?></small><br><?php echo $day->format('d'); ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach ($shiftGroups as $shiftKey => $shiftClasses): ?><tr class="shift-header shift-<?php echo $shiftKey; ?>"><td colspan="<?php echo count($days)+1; ?>" class="shift-label" style="--shift-color:<?php echo $shiftColors[$shiftKey]; ?>"><?php echo $shiftLabels[$shiftKey]; ?></td></tr><?php if (empty($shiftClasses)): ?><tr class="shift-zone shift-<?php echo $shiftKey; ?>"><td colspan="<?php echo count($days)+1; ?>" class="shift-empty">Chưa có lịch nào trong ca này</td></tr><?php endif; ?><?php foreach ($shiftClasses as $class): $displayName = (string) $class['class_name']; $learnedSessions = (int) $class['learned_sessions']; $totalClassSessions = (int) $class['total_sessions'] > 0 ? (int) $class['total_sessions'] : (int) $class['scheduled_sessions']; ?><tr class="shift-zone shift-<?php echo $shiftKey; ?>"><td class="info-cell"><div class="class-head"><div class="class-title"><?php echo htmlspecialchars($displayName); ?><?php if ($class['status'] === 'completed'): ?><span class="completed-badge">&#272;&#227; k&#7871;t th&#250;c</span><?php endif; ?></div></div><div class="class-meta"><?php echo htmlspecialchars($class['teacher_name'] ?: 'Chưa phân công giáo viên'); ?> · <?php echo (int)$class['student_count']; ?> học viên</div><div class="class-progress <?php echo $totalClassSessions > 0 && $learnedSessions >= $totalClassSessions ? 'is-complete' : ''; ?>" data-progress-class-id="<?php echo (int)$class['id']; ?>" data-learned="<?php echo $learnedSessions; ?>" data-total="<?php echo $totalClassSessions; ?>" title="Số ca đã điểm danh Có học"><i class='bx bx-check-circle'></i><strong class="class-progress-value"><?php echo $learnedSessions; ?>/<?php echo $totalClassSessions; ?> buổi</strong></div><div class="class-meta"><?php echo htmlspecialchars($class['students'] ?: 'Chưa nhập học viên'); ?></div><?php if ((int) $class['student_count'] >= 2): ?><details class="student-progress" data-class-id="<?php echo (int) $class['id']; ?>"><summary>Xem ti&#7871;n &#273;&#7897; t&#7915;ng h&#7885;c vi&#234;n</summary><div class="student-progress-list" aria-live="polite"></div></details><?php endif; ?></td><?php foreach ($days as $day): $date=$day->format('Y-m-d'); $cellSlots=$slots[(int)$class['id']][$date]??[]; $weekend=(int)$day->format('N')>=6; ?><td class="schedule-cell <?php echo $weekend ? 'weekend' : ''; ?>" data-class-id="<?php echo (int)$class['id']; ?>" data-class-name="<?php echo htmlspecialchars($displayName, ENT_QUOTES); ?>" data-date="<?php echo $date; ?>"><?php foreach ($cellSlots as $slot): $slotStart=scheduleTime24($slot['start_time']); $slotEnd=scheduleTime24($slot['end_time']); ?><button type="button" class="slot" data-slot-id="<?php echo (int)$slot['id']; ?>" data-start="<?php echo $slotStart; ?>" data-end="<?php echo $slotEnd; ?>"><?php echo scheduleTimeRange24($slotStart, $slotEnd); ?></button><?php endforeach; ?><button type="button" class="add-slot" aria-label="Thêm ca dạy trong ô" title="Thêm ca dạy trong ô">+</button></td><?php endforeach; ?></tr><?php endforeach; ?><?php endforeach; ?><?php if (!$classes): ?><tr><td colspan="<?php echo count($days)+1; ?>" style="padding:34px;text-align:center;color:var(--text-muted)">Chưa có lịch nào. Hãy tạo nhóm lịch đầu tiên bằng nút "Tạo lịch mới".</td></tr><?php endif; ?></tbody></table></div></section>
</div>
<dialog class="schedule-dialog" id="class-dialog"><form method="post" id="class-form"><?php echo csrfField(); ?><input type="hidden" name="action" value="update_class"><input type="hidden" name="class_id" id="edit-class-id"><input type="hidden" name="month" value="<?php echo htmlspecialchars($month); ?>"><input type="hidden" name="scope" value="<?php echo $showOwnSchedule ? 'mine' : 'all'; ?>"><h2 class="dialog-title">Sửa nhóm lịch</h2><label>Tên hiển thị<input name="class_name" id="edit-class-name" required maxlength="191"></label><?php if ($canManageAllSchedules): ?><label>Giáo viên phụ trách<select name="teacher_id" id="edit-teacher-id"><option value="">Chưa phân công</option><?php foreach ($teachers as $teacher): ?><option value="<?php echo (int) $teacher['id']; ?>"><?php echo htmlspecialchars($teacher['name']); ?></option><?php endforeach; ?></select></label><?php endif; ?><label>Ca học<select name="time_shift" id="edit-time-shift"><option value="morning">🌅 Ca sáng (8h – 11h)</option><option value="afternoon">☀️ Ca chiều (14h – 17h)</option><option value="evening">🌙 Ca tối (18h – 21h)</option></select></label><label>Danh sách hiển thị<textarea name="student_names" id="edit-student-names"></textarea></label><div class="dialog-actions"><button class="btn btn-outline" type="button" id="close-class-dialog">Hủy</button><button class="btn btn-primary" type="submit"><i class='bx bx-save'></i> Lưu lịch</button></div></form></dialog>
<dialog class="schedule-dialog" id="schedule-dialog"><form id="slot-form"><h2 class="dialog-title" id="slot-title">Thêm buổi dạy</h2><p class="schedule-note" id="slot-subtitle"></p><input type="hidden" id="slot-class-id"><input type="hidden" id="slot-date"><input type="hidden" id="slot-id"><label>Chọn nhanh khung giờ<select id="slot-time-preset"><option value="custom">✏️ Giờ tùy chỉnh</option></select></label><div class="time-grid"><label>Giờ bắt đầu (24 giờ)<input id="slot-start" type="time" lang="vi-VN" step="60" required></label><label>Giờ kết thúc (24 giờ)<input id="slot-end" type="time" lang="vi-VN" step="60" required></label></div><p class="schedule-note">Nhập theo dạng HH:mm, ví dụ 08:00 hoặc 18:30.</p><div class="dialog-actions"><button class="btn btn-outline delete-slot" id="delete-slot" type="button" hidden><i class='bx bx-trash'></i> Xóa buổi</button><button class="btn btn-outline" type="button" id="close-dialog">Hủy</button><button class="btn btn-primary" type="submit"><i class='bx bx-save'></i> Lưu thời gian</button></div></form></dialog>
<style>#class-dialog{width:min(620px,calc(100vw - 28px))}#class-dialog label{display:grid;gap:7px;font-weight:700}#class-dialog input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]),#class-dialog select,#class-dialog textarea{width:100%;box-sizing:border-box;background:var(--input-bg,#101c31)!important;color:var(--text-main)!important;border:1px solid var(--border-color)!important;border-radius:10px!important;font:inherit}#class-dialog input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]),#class-dialog select{min-height:48px;padding:11px 14px}#class-dialog textarea{min-height:78px;padding:11px 14px;resize:vertical}#class-dialog input:focus,#class-dialog select:focus,#class-dialog textarea:focus{outline:none;border-color:var(--primary)!important;box-shadow:0 0 0 3px rgba(var(--primary-rgb),.16)}</style>
<style>.class-pause{padding:4px 7px;border:1px solid #f5b642;border-radius:7px;background:transparent;color:#ffd166;cursor:pointer;line-height:1}.class-pause:hover{background:rgba(245,182,66,.16)}.paused-list{display:grid;gap:9px;min-width:340px}.paused-item{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:11px;border:1px solid var(--border-color);border-radius:10px}.paused-item small{display:block;color:var(--text-muted);margin-top:3px}</style>
<dialog class="schedule-dialog" id="paused-dialog"><form method="dialog"><h2 class="dialog-title">Lịch tạm dừng</h2><p class="schedule-note">Chọn mở lại để đưa nhóm về lịch dạy đang hoạt động.</p><div class="paused-list"><?php foreach ($pausedClasses as $pausedClass): $pausedName = (string) $pausedClass['class_name']; ?><div class="paused-item"><div><strong><?php echo htmlspecialchars($pausedName); ?></strong><small><?php echo htmlspecialchars($pausedClass['teacher_name'] ?: 'Chưa phân công giáo viên'); ?></small></div><form method="post"><?php echo csrfField(); ?><input type="hidden" name="action" value="resume_class"><input type="hidden" name="class_id" value="<?php echo (int) $pausedClass['id']; ?>"><input type="hidden" name="month" value="<?php echo htmlspecialchars($month); ?>"><button class="btn btn-primary" type="submit">Mở lại</button></form></div><?php endforeach; ?><?php if (!$pausedClasses): ?><p class="schedule-note">Không có lịch nào đang tạm dừng.</p><?php endif; ?></div><div class="dialog-actions"><button class="btn btn-outline" value="cancel">Đóng</button></div></form></dialog>
<style>.schedule-table tbody tr.dragging{opacity:.45}.schedule-table tbody tr.drag-target td{box-shadow:inset 0 3px 0 #57b7ff}.class-drag{padding:4px 6px;border:1px dashed #6ea9d6;border-radius:7px;background:transparent;color:#9fd1fb;cursor:grab;line-height:1}.class-drag:active{cursor:grabbing}.class-order-status{display:inline-flex;align-items:center;gap:6px;margin-left:auto;color:var(--text-muted);font-size:12px}.class-order-status.saving{color:#ffd166}.class-order-status.saved{color:#42d6a5}.class-order-status.error{color:#ff7895}</style>
<style>.schedule-layout{display:block}.schedule-layout>.schedule-card{display:block;width:100%;box-sizing:border-box}.create-class-dialog{width:min(620px,calc(100vw - 28px))}</style>
<dialog class="schedule-dialog create-class-dialog" id="create-class-dialog"><form class="schedule-form" method="post"><?php echo csrfField(); ?><input type="hidden" name="action" value="create_class"><input type="hidden" name="month" value="<?php echo htmlspecialchars($month); ?>"><h2 class="dialog-title">Tạo nhóm lịch mới</h2><label>Tên hiển thị<input required name="class_name" maxlength="191" placeholder="Ví dụ: Ca Tin học tối"></label><?php if ($isAdmin): ?><label>Giáo viên phụ trách<select name="teacher_id"><option value="">Chưa phân công</option><?php foreach ($teachers as $teacher): ?><option value="<?php echo (int) $teacher['id']; ?>"><?php echo htmlspecialchars($teacher['name']); ?></option><?php endforeach; ?></select></label><?php endif; ?><fieldset class="shift-fieldset"><legend>Ca học</legend><div class="shift-options"><label class="shift-option shift-option-morning"><input type="radio" name="time_shift" value="morning" checked><span class="shift-icon">🌅</span><div><strong>Ca sáng</strong><small>8h – 11h</small></div></label><label class="shift-option shift-option-afternoon"><input type="radio" name="time_shift" value="afternoon"><span class="shift-icon">☀️</span><div><strong>Ca chiều</strong><small>14h – 17h</small></div></label><label class="shift-option shift-option-evening"><input type="radio" name="time_shift" value="evening"><span class="shift-icon">🌙</span><div><strong>Ca tối</strong><small>18h – 21h</small></div></label></div></fieldset><label>Danh sách hiển thị<textarea name="student_names" placeholder="Mỗi dòng một tên cần hiển thị trên lịch"></textarea></label><label>Ghi chú lịch<textarea name="notes" placeholder="Ví dụ: Phòng T357 · ghi chú ca dạy"></textarea></label><div class="dialog-actions"><button type="button" class="btn btn-outline" id="close-create-class">Hủy</button><button class="btn btn-primary"><i class='bx bx-save'></i> Tạo lịch</button></div></form></dialog>
<style>.create-class-dialog input:not([type="checkbox"]):not([type="radio"]),.create-class-dialog select,.create-class-dialog textarea,.edit-schedule-fields input:not([type="checkbox"]):not([type="radio"]){box-sizing:border-box;background:var(--input-bg,#101c31)!important;color:var(--text-main)!important;border:1px solid var(--border-color)!important;border-radius:10px!important}.create-class-dialog input:not([type="checkbox"]):not([type="radio"]),.create-class-dialog select,.edit-schedule-fields input:not([type="checkbox"]):not([type="radio"]){min-height:48px;padding:11px 14px}.create-class-dialog input[name="total_sessions"]{max-width:180px}.create-class-dialog fieldset,.edit-schedule-fields{display:grid;gap:10px;margin:0;border:1px solid var(--border-color);border-radius:12px;padding:14px}.create-class-dialog legend,.edit-schedule-fields legend{padding:0 5px;font-weight:800}.create-class-dialog textarea[name="student_names"],.create-class-dialog textarea[name="notes"]{min-height:75px!important;height:75px}.weekday-label{font-weight:700}.weekday-options{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}.weekday-options .weekday-option{display:flex!important;align-items:center;gap:8px;margin:0!important;padding:8px 10px;border:1px solid var(--border-color);border-radius:9px;font-weight:600!important;cursor:pointer}.weekday-options .weekday-option input{width:auto!important;margin:0!important;accent-color:var(--primary)}.weekday-options .weekday-option span{white-space:nowrap}.lesson-shift-select{grid-column:span 2}.lesson-shift-select small{margin-top:4px;color:var(--text-muted);font-weight:400;line-height:1.35}.edit-schedule-toggle,.second-shift-toggle{display:flex!important;align-items:center;gap:8px;font-weight:700!important;cursor:pointer}.second-shift-toggle{padding:11px 13px!important;border:1px solid rgba(96,165,250,.45);border-radius:10px;background:rgba(37,99,235,.08)}.second-shift-toggle input{width:auto!important;margin:0!important;accent-color:var(--primary)}.second-shift-fields{display:grid;gap:10px;padding:12px;border:1px dashed rgba(96,165,250,.55);border-radius:11px;background:rgba(37,99,235,.055)}.second-shift-fields[hidden]{display:none!important}.second-shift-fields>strong{color:#bfdbfe}.second-shift-fields .time-grid{margin:0}.edit-schedule-inputs{display:grid;gap:12px;opacity:.55}.edit-schedule-fields.is-enabled .edit-schedule-inputs{opacity:1}@media(max-width:520px){.weekday-options{grid-template-columns:repeat(2,minmax(0,1fr))}.lesson-shift-select{grid-column:auto}}
.shift-fieldset{border:1px solid var(--border-color)!important;border-radius:14px!important;padding:16px!important}.shift-options{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}.shift-option{display:flex!important;align-items:center;gap:10px;padding:12px 14px!important;border:2px solid var(--border-color);border-radius:12px;cursor:pointer;transition:all .2s;margin:0!important;font-weight:400!important}.shift-option:hover{border-color:rgba(var(--primary-rgb),.5);background:rgba(var(--primary-rgb),.04)}.shift-option input[type="radio"]{width:auto!important;margin:0!important;accent-color:var(--primary)}.shift-option input[type="radio"]:checked ~ *{opacity:1}.shift-option:has(input:checked){border-color:var(--primary);background:rgba(var(--primary-rgb),.08);box-shadow:0 0 0 1px rgba(var(--primary-rgb),.2)}.shift-icon{font-size:22px;line-height:1}.shift-option div{display:grid;gap:2px}.shift-option strong{font-size:13px;line-height:1.2}.shift-option small{color:var(--text-muted);font-size:11px}
.shift-label{position:sticky;top:52px;z-index:3;padding:8px 14px!important;height:auto!important;font-weight:800;font-size:13px;letter-spacing:.5px;background:var(--shift-color,#2563eb)!important;color:#fff!important;border-bottom:2px solid color-mix(in srgb,var(--shift-color) 80%,#000)!important;text-align:left!important}
.shift-zone.shift-morning td{background:rgba(37,99,235,.04)}.shift-zone.shift-morning td.info-cell{background:color-mix(in srgb,var(--sidebar-bg) 96%,#2563eb)}
.shift-zone.shift-afternoon td{background:rgba(234,88,12,.04)}.shift-zone.shift-afternoon td.info-cell{background:color-mix(in srgb,var(--sidebar-bg) 96%,#ea580c)}
.shift-zone.shift-evening td{background:rgba(124,58,237,.04)}.shift-zone.shift-evening td.info-cell{background:color-mix(in srgb,var(--sidebar-bg) 96%,#7c3aed)}
.shift-empty{padding:18px 14px!important;text-align:center!important;color:var(--text-muted)!important;font-style:italic;height:auto!important;background:rgba(255,255,255,.02)!important}
@media(max-width:520px){.shift-options{grid-template-columns:1fr}}</style>
<style>.schedule-page-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:18px 0 14px}.create-class-dialog .custom-shift-form{display:none}.shift-manager-dialog{width:min(680px,calc(100vw - 28px))}.shift-manager-dialog form{gap:16px}.shift-preset-list{display:grid;grid-template-columns:repeat(3,1fr);gap:9px}.shift-preset-item{display:grid;gap:4px;padding:11px;border:1px solid var(--border-color);border-radius:10px;background:rgba(255,255,255,.025)}.shift-preset-item span{color:var(--text-muted);font-size:13px}.shift-preset-item.is-custom{border-color:rgba(var(--primary-rgb),.55)}.custom-shift-form{display:grid;grid-template-columns:1.3fr 1fr 1fr auto;gap:10px;align-items:end;padding:13px;margin-top:4px;border:1px dashed rgba(var(--primary-rgb),.65);border-radius:12px;background:rgba(var(--primary-rgb),.045)}.custom-shift-form strong{grid-column:1/-1}.custom-shift-form label{display:grid;gap:6px;font-size:12px;font-weight:700}.custom-shift-form .btn{min-height:48px;white-space:nowrap}@media(max-width:640px){.shift-preset-list{grid-template-columns:1fr}.custom-shift-form{grid-template-columns:1fr 1fr}.custom-shift-form label:first-of-type{grid-column:1/-1}}@media(max-width:520px){.custom-shift-form{grid-template-columns:1fr}.custom-shift-form label:first-of-type{grid-column:auto}}</style>
<style>.month-control{padding:5px 6px 5px 12px;border:1px solid var(--border-color);border-radius:12px;background:rgba(8,20,40,.55)}.month-control input[type="month"]{width:170px!important;min-height:42px;padding:8px 10px;border:1px solid transparent!important;border-radius:8px;background:transparent!important;color:var(--text-main)!important;font:700 14px inherit;cursor:pointer}.month-control input[type="month"]:focus{outline:none;border-color:var(--primary)!important;background:rgba(255,255,255,.04)!important}.month-control input[type="month"]::-webkit-calendar-picker-indicator{filter:invert(1);opacity:.9;cursor:pointer}</style>
<style>.schedule-table{width:100%;min-width:0;table-layout:fixed;font-size:12px}.schedule-table th{padding:8px 6px}.schedule-table th.info-head,.schedule-table td.info-cell{width:240px;min-width:240px;max-width:240px}.schedule-table td{min-width:0;height:48px;padding:4px}.schedule-table td.info-cell{padding:7px 10px}.class-meta{margin-top:2px;line-height:1.3;word-break:normal;overflow-wrap:normal}.class-meta.class-students,.info-cell>.class-meta:last-of-type{white-space:pre-line}.slot{padding:4px 6px;margin:1px 0;font-size:11px}.add-slot{display:block;width:100%;min-height:20px;margin-top:2px;padding:0;border:1px dashed transparent;border-radius:6px;background:transparent;color:var(--text-muted);font:700 15px/1 inherit;cursor:pointer;opacity:.35}.schedule-cell:hover .add-slot,.add-slot:focus-visible{border-color:rgba(var(--primary-rgb),.6);color:var(--primary);opacity:1}@media(max-width:900px){.schedule-table{width:940px;min-width:940px}.schedule-table th.info-head,.schedule-table td.info-cell{width:210px;min-width:210px;max-width:210px}}</style>
<script>
(() => {
  const control = document.querySelector('.month-control');
  const selectedDate = <?php echo json_encode($selectedDate); ?>;
  const weekStart = <?php echo json_encode($firstDay->format('d/m')); ?>;
  const weekEnd = <?php echo json_encode($lastDay->format('d/m/Y')); ?>;
  if (!control) return;
  const dateInput = control.querySelector('input[name="month"]');
  if (dateInput) {
    dateInput.type = 'date';
    dateInput.name = 'date';
    dateInput.value = selectedDate;
  }
  const title = control.closest('.month-bar')?.querySelector('h2');
  if (title) title.innerHTML = "<i class='bx bx-table'></i> Lịch dạy tuần " + weekStart + ' – ' + weekEnd;
  const submit = control.querySelector('button');
  if (submit) submit.textContent = 'Xem tuần';
  const scope = <?php echo json_encode($showOwnSchedule || !$isAdmin ? 'mine' : 'all'); ?>;
  if (scope && !control.querySelector('input[name="scope"]')) control.insertAdjacentHTML('afterbegin', '<input type="hidden" name="scope" value="' + scope + '">');
  const nav = document.createElement('div');
  nav.className = 'week-nav';
  const withScope = (date) => '?date=' + date + (scope ? '&scope=' + scope : '');
  nav.innerHTML = '<a class="btn btn-outline" href="' + withScope(<?php echo json_encode($previousWeek); ?>) + '" title="Tuần trước">‹</a>' +
    '<a class="btn btn-outline" href="' + withScope(<?php echo json_encode($todayDate); ?>) + '">Hôm nay</a>' +
    '<a class="btn btn-outline" href="' + withScope(<?php echo json_encode($nextWeek); ?>) + '" title="Tuần sau">›</a>';
  control.after(nav);
  const exportButton = document.createElement('a');
  exportButton.className = 'btn btn-outline schedule-export';
  exportButton.href = 'export_weekly_schedule.php?date=' + encodeURIComponent(selectedDate) + (scope ? '&scope=' + encodeURIComponent(scope) : '');
  exportButton.innerHTML = "<i class='bx bx-spreadsheet'></i> Xuất tuần";
  const monthExportButton = document.createElement('a');
  monthExportButton.className = 'btn btn-outline schedule-export month-export';
  monthExportButton.href = 'export_weekly_schedule.php?period=month&date=' + encodeURIComponent(selectedDate) + (scope ? '&scope=' + encodeURIComponent(scope) : '');
  monthExportButton.innerHTML = "<i class='bx bx-calendar'></i> Xuất cả tháng";
  nav.after(exportButton, monthExportButton);
})();
</script>
<style>.month-control input[type="date"]{width:170px!important;min-height:42px;padding:8px 10px;border:1px solid transparent!important;border-radius:8px;background:transparent!important;color:var(--text-main)!important;font:700 14px inherit;cursor:pointer}.month-control input[type="date"]::-webkit-calendar-picker-indicator{filter:invert(1);opacity:.9;cursor:pointer}.week-nav{display:flex;align-items:center;gap:8px}.week-nav .btn,.schedule-export{min-height:42px;padding:8px 13px}.schedule-export{display:inline-flex;align-items:center;gap:6px}.month-export{border-color:#22c55e;color:#86efac}.month-export:hover{background:rgba(34,197,94,.14)}</style>
<script>
(() => {
  const dialog = document.getElementById('schedule-dialog');
  const token = <?php echo json_encode(csrfToken()); ?>;
  const request = async (body) => {
    const response = await fetch(location.href, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({...body, csrf_token: token})});
    const data = await response.json();
    if (!data.ok) throw new Error(data.message || 'Không thể lưu dữ liệu.');
    return data;
  };
  const openSlotDialog = (cell, slot = null) => {
    document.getElementById('slot-class-id').value = cell.dataset.classId;
    document.getElementById('slot-date').value = cell.dataset.date;
    document.getElementById('slot-id').value = slot?.dataset.slotId || '';
    document.getElementById('slot-start').value = slot?.dataset.start || '08:00';
    document.getElementById('slot-end').value = slot?.dataset.end || '09:30';
    document.getElementById('slot-title').textContent = slot ? 'Chỉnh sửa buổi dạy' : 'Thêm ca dạy';
    document.getElementById('slot-subtitle').textContent = cell.dataset.className + ' · ' + new Date(cell.dataset.date + 'T00:00:00').toLocaleDateString('vi-VN');
    document.getElementById('delete-slot').hidden = !slot;
    document.getElementById('slot-form').dispatchEvent(new CustomEvent('slotdialogopen', {detail: {slot}}));
    dialog.showModal();
  };
  document.querySelectorAll('.schedule-cell').forEach((cell) => cell.addEventListener('click', (event) => {
    const slot = event.target.closest('.slot');
    if (!slot && !event.target.closest('.add-slot') && event.target !== cell) return;
    openSlotDialog(cell, slot);
  }));
  document.getElementById('close-dialog').addEventListener('click', () => dialog.close());
  document.getElementById('delete-slot').addEventListener('click', async () => {
    if (!await window.lmsScheduleDelete.confirm({kind: 'slot', name: document.getElementById('slot-subtitle').textContent})) return;
    const slotId = +document.getElementById('slot-id').value;
    const classId = +document.getElementById('slot-class-id').value;
    const sourceCell = document.querySelector('.slot[data-slot-id="' + slotId + '"]')?.closest('.schedule-cell');
    const calendar = sourceCell?.closest('.calendar-wrap');
    const scroll = {x: window.scrollX, y: window.scrollY, left: calendar?.scrollLeft, top: calendar?.scrollTop};
    const buttons = [...document.getElementById('slot-form').querySelectorAll('button')];
    const previousDisabled = buttons.map((button) => button.disabled);
    buttons.forEach((button) => { button.disabled = true; });
    try {
      const result = await request({action: 'delete_slot', class_id: classId, slot_id: slotId});
      document.dispatchEvent(new CustomEvent('teachingslotsdeleted', {detail: result}));
      dialog.close();
      sourceCell?.querySelector('.add-slot')?.focus({preventScroll: true});
      if (calendar) {
        calendar.scrollLeft = scroll.left; calendar.scrollTop = scroll.top;
        calendar.dispatchEvent(new Event('scroll'));
      }
      window.scrollTo({left: scroll.x, top: scroll.y, behavior: 'instant'});
      window.lmsScheduleDelete.showFeedback(result.message);
    } catch (error) {
      alert(error.message);
    } finally {
      buttons.forEach((button, index) => { button.disabled = previousDisabled[index]; });
    }
  });
})();
</script>
<script>
// Keep the new-slot defaults in sync with the class section.
document.addEventListener('click', (event) => {
  const cell = event.target.closest('.schedule-cell');
  if (!cell || event.target.closest('.slot')) return;
  const row = cell.closest('.shift-zone');
  const defaults = row?.classList.contains('shift-evening')
    ? ['18:00', '21:00']
    : row?.classList.contains('shift-afternoon')
      ? ['14:00', '17:00']
      : ['08:00', '11:00'];
  document.getElementById('slot-start').value = defaults[0];
  document.getElementById('slot-end').value = defaults[1];
});
</script>
<script>
(() => {
  const token = <?php echo json_encode(csrfToken()); ?>;
  const createClassDialog = document.getElementById('create-class-dialog');
  const createClassButton = document.getElementById('open-create-class');
  createClassButton.addEventListener('click', () => createClassDialog.showModal());
  const scheduleActions = document.getElementById('schedule-page-actions');
  document.getElementById('close-create-class')?.addEventListener('click', () => createClassDialog.close());
  const createForm = createClassDialog.querySelector('form');
  createForm.insertAdjacentHTML('afterbegin', '<input type="hidden" name="scope" value="<?php echo $showOwnSchedule ? 'mine' : 'all'; ?>">');
  const plannedSchedule = document.createElement('fieldset');
  plannedSchedule.innerHTML = `<legend>Lịch học dự kiến <small>(tự tạo lịch)</small></legend><label>Số buổi<input type="number" name="total_sessions" min="0" max="500" value="0"><small>Để 0 nếu chưa muốn tự tạo lịch.</small></label><div class="weekday-label">Thứ học</div><div class="weekday-options"><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="1" checked><span>Thứ 2</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="2"><span>Thứ 3</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="3" checked><span>Thứ 4</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="4"><span>Thứ 5</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="5" checked><span>Thứ 6</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="6"><span>Thứ 7</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="7"><span>Chủ nhật</span></label></div><div class="time-grid"><label>Ngày bắt đầu<input type="date" name="planned_start_date" value="<?php echo date('Y-m-d'); ?>"></label><label class="lesson-shift-select">Chọn nhanh ca dạy<select name="planned_shift"><option value="custom">✏️ Giờ tùy chỉnh</option></select><small>Chọn ca để điền nhanh giờ; vẫn có thể sửa trực tiếp bên dưới.</small></label><label>Giờ bắt đầu<input type="time" name="planned_start_time" value="08:00"></label><label>Giờ kết thúc<input type="time" name="planned_end_time" value="11:00"></label></div><div class="custom-shift-form"><strong><i class='bx bx-plus-circle'></i> Tạo ca mới</strong><label>Tên ca<input type="text" maxlength="80" id="new-shift-name" placeholder="Ví dụ: Ca trưa"></label><label>Bắt đầu<input type="time" id="new-shift-start" value="12:00"></label><label>Kết thúc<input type="time" id="new-shift-end" value="13:30"></label><button type="button" class="btn btn-outline" id="save-shift-preset">Lưu ca</button></div>`;
  plannedSchedule.querySelector('.time-grid').insertAdjacentHTML('afterend', `<label class="second-shift-toggle"><input type="checkbox" name="use_second_daily_shift" value="1" id="use-second-daily-shift"> Một ngày học 2 ca liên tiếp</label><div class="second-shift-fields" id="second-shift-fields" hidden><strong><i class='bx bx-time-five'></i> Ca thứ hai trong cùng ngày</strong><label>Chọn nhanh ca thứ hai<select name="planned_second_shift"><option value="custom">✏️ Giờ tùy chỉnh</option></select></label><div class="time-grid"><label>Giờ bắt đầu ca 2<input type="time" name="planned_second_start_time" value="14:00"></label><label>Giờ kết thúc ca 2<input type="time" name="planned_second_end_time" value="17:00"></label></div><small class="schedule-note">Ca thứ hai diễn ra cùng ngày, phải bắt đầu sau khi ca thứ nhất kết thúc.</small></div>`);
  plannedSchedule.querySelector('input[name="total_sessions"]')?.closest('label')?.querySelector('small')?.replaceChildren(document.createTextNode('Tính theo từng ca. Ví dụ: 10 buổi với 2 ca/ngày sẽ tạo 5 ngày học. Để 0 nếu chưa muốn tự tạo lịch.'));
  createForm.querySelector('.dialog-actions').before(plannedSchedule);
  // Không chọn sẵn ngày nào: người tạo lớp tự chọn đúng lịch học thực tế.
  plannedSchedule.querySelectorAll('input[name="planned_weekdays[]"]').forEach((input) => { input.checked = false; });

  // Auto-fill thời gian khi chọn ca học
  const shiftDefaults = {morning: {start: '08:00', end: '11:00'}, afternoon: {start: '14:00', end: '17:00'}, evening: {start: '18:00', end: '21:00'}};
  const shiftRadios = createForm.querySelectorAll('input[name="time_shift"]');
  const plannedShiftSelect = plannedSchedule.querySelector('select[name="planned_shift"]');
  const secondShiftToggle = plannedSchedule.querySelector('#use-second-daily-shift');
  const secondShiftFields = plannedSchedule.querySelector('#second-shift-fields');
  const plannedSecondShiftSelect = plannedSchedule.querySelector('select[name="planned_second_shift"]');
  const scheduleTimePresets = <?php echo json_encode($scheduleTimePresets, JSON_UNESCAPED_UNICODE); ?>;
  const plannedStartInput = plannedSchedule.querySelector('input[name="planned_start_time"]');
  const plannedEndInput = plannedSchedule.querySelector('input[name="planned_end_time"]');
  const plannedSecondStartInput = plannedSchedule.querySelector('input[name="planned_second_start_time"]');
  const plannedSecondEndInput = plannedSchedule.querySelector('input[name="planned_second_end_time"]');
  const applyShiftDefaults = (shift) => {
    const defaults = shiftDefaults[shift];
    if (!defaults || !plannedStartInput || !plannedEndInput) return;
    plannedStartInput.value = defaults.start;
    plannedEndInput.value = defaults.end;
  };
  const addPresetOptionTo = (selectElement, preset, select = false) => {
    if (!selectElement) return;
    const presetId = String(preset.id).replace(/^preset-/, '');
    selectElement.querySelector('option[data-preset-id="' + presetId + '"]')?.remove();
    const option = document.createElement('option');
    option.value = preset.is_default ? preset.major_shift : 'preset:' + presetId;
    option.textContent = (preset.icon || '⏰') + ' ' + preset.name + ' · ' + preset.start_time.slice(0, 5) + ' – ' + preset.end_time.slice(0, 5);
    option.dataset.presetId = presetId;
    option.dataset.start = preset.start_time.slice(0, 5);
    option.dataset.end = preset.end_time.slice(0, 5);
    option.dataset.majorShift = preset.major_shift || 'morning';
    selectElement.insertBefore(option, selectElement.querySelector('option[value="custom"]'));
    [...selectElement.querySelectorAll('option:not([value="custom"])')]
      .sort((first, second) => first.dataset.start.localeCompare(second.dataset.start)
        || first.dataset.end.localeCompare(second.dataset.end)
        || first.textContent.localeCompare(second.textContent, 'vi'))
      .forEach((item) => selectElement.insertBefore(item, selectElement.querySelector('option[value="custom"]')));
    if (select) selectElement.value = option.value;
  };
  const addPresetOption = (preset, select = true) => {
    addPresetOptionTo(plannedShiftSelect, preset, select);
    addPresetOptionTo(plannedSecondShiftSelect, preset, false);
  };
  scheduleTimePresets.forEach((preset) => addPresetOption(preset, false));
  plannedShiftSelect.value = 'morning';
  plannedSecondShiftSelect.value = 'afternoon';
  const shiftDialog = document.createElement('dialog');
  shiftDialog.className = 'schedule-dialog shift-manager-dialog';
  shiftDialog.innerHTML = `<form method="dialog"><h2 class="dialog-title"><i class='bx bx-time-five'></i> Ca học dùng chung</h2><p class="schedule-note">Buổi sáng, chiều và tối là các vùng lớn của lịch. Ca tạo mới được dùng chung cho tất cả giáo viên và cần thuộc một buổi để được xếp đúng vị trí.</p><div class="shift-preset-list" id="shift-preset-list"></div><div class="custom-shift-form"><strong><i class='bx bx-plus-circle'></i> Tạo ca dùng chung</strong><label>Thuộc buổi<select id="modal-new-shift-major"><option value="morning">🌅 Buổi sáng</option><option value="afternoon">☀️ Buổi chiều</option><option value="evening">🌙 Buổi tối</option></select></label><label>Tên ca<input type="text" maxlength="80" id="modal-new-shift-name" placeholder="Ví dụ: Ca trưa"></label><label>Bắt đầu<input type="time" id="modal-new-shift-start" value="12:00"></label><label>Kết thúc<input type="time" id="modal-new-shift-end" value="13:30"></label><button type="button" class="btn btn-primary" id="modal-save-shift">Lưu ca</button></div><div class="dialog-actions"><button class="btn btn-outline" value="cancel">Đóng</button></div></form>`;
  document.body.append(shiftDialog);
  const shiftPresetList = shiftDialog.querySelector('#shift-preset-list');
  const renderPreset = (name, start, end, custom = false) => {
    const item = document.createElement('div');
    item.className = 'shift-preset-item' + (custom ? ' is-custom' : '');
    const title = document.createElement('strong'); title.textContent = name;
    const time = document.createElement('span'); time.textContent = start.slice(0, 5) + ' – ' + end.slice(0, 5);
    item.append(title, time);
    shiftPresetList.append(item);
  };
  const renderAllPresets = () => {
    shiftPresetList.replaceChildren();
    scheduleTimePresets
      .sort((first, second) => String(first.start_time).localeCompare(String(second.start_time))
        || String(first.end_time).localeCompare(String(second.end_time))
        || String(first.name).localeCompare(String(second.name), 'vi'))
      .forEach((preset) => renderPreset((preset.icon || '⏰') + ' ' + preset.name, preset.start_time, preset.end_time, !preset.is_default));
  };
  renderAllPresets();
  const shiftManagerButton = document.createElement('button');
  shiftManagerButton.type = 'button'; shiftManagerButton.className = 'btn btn-outline';
  shiftManagerButton.innerHTML = "<i class='bx bx-time-five'></i> Ca học";
  shiftManagerButton.addEventListener('click', () => shiftDialog.showModal());
  scheduleActions.append(shiftManagerButton);
  shiftDialog.querySelector('#modal-save-shift').addEventListener('click', async () => {
    const name = shiftDialog.querySelector('#modal-new-shift-name').value.trim();
    const start = shiftDialog.querySelector('#modal-new-shift-start').value;
    const end = shiftDialog.querySelector('#modal-new-shift-end').value;
    const majorShift = shiftDialog.querySelector('#modal-new-shift-major').value;
    if (!name || !start || !end || start >= end) return alert('Hãy nhập tên ca và giờ bắt đầu/kết thúc hợp lệ.');
    try {
      const response = await jsonRequest({action: 'create_shift_preset', name, start_time: start, end_time: end, major_shift: majorShift});
      addPresetOption(response.preset);
      scheduleTimePresets.push({...response.preset, id: 'preset-' + response.preset.id, icon: '⏰', is_default: false});
      renderAllPresets();
      document.dispatchEvent(new CustomEvent('schedulepresetcreated', {detail: response.preset}));
      shiftDialog.querySelector('#modal-new-shift-name').value = '';
      alert('Đã lưu ca “' + name + '”.');
    } catch (error) { alert(error.message); }
  });
  shiftRadios.forEach((radio) => {
    radio.addEventListener('change', () => {
      if (!radio.checked) return;
      if (plannedShiftSelect) plannedShiftSelect.value = radio.value;
      applyShiftDefaults(radio.value);
      if (secondShiftToggle.checked && plannedSecondStartInput.value < plannedEndInput.value) suggestSecondShift();
    });
  });
  plannedShiftSelect?.addEventListener('change', () => {
    if (plannedShiftSelect.value === 'custom') return;
    if (plannedShiftSelect.value.startsWith('preset:')) {
      const option = plannedShiftSelect.selectedOptions[0];
      plannedStartInput.value = option.dataset.start;
      plannedEndInput.value = option.dataset.end;
      const classShift = createForm.querySelector('input[name="time_shift"][value="' + option.dataset.majorShift + '"]');
      if (classShift) classShift.checked = true;
      if (secondShiftToggle.checked && plannedSecondStartInput.value < plannedEndInput.value) suggestSecondShift();
      return;
    }
    const classShift = createForm.querySelector('input[name="time_shift"][value="' + plannedShiftSelect.value + '"]');
    if (classShift) classShift.checked = true;
    applyShiftDefaults(plannedShiftSelect.value);
    if (secondShiftToggle.checked && plannedSecondStartInput.value < plannedEndInput.value) suggestSecondShift();
  });
  const applySecondShift = () => {
    if (plannedSecondShiftSelect.value === 'custom') return;
    if (plannedSecondShiftSelect.value.startsWith('preset:')) {
      const option = plannedSecondShiftSelect.selectedOptions[0];
      plannedSecondStartInput.value = option.dataset.start;
      plannedSecondEndInput.value = option.dataset.end;
      return;
    }
    const defaults = shiftDefaults[plannedSecondShiftSelect.value];
    if (defaults) {
      plannedSecondStartInput.value = defaults.start;
      plannedSecondEndInput.value = defaults.end;
    }
  };
  const suggestSecondShift = () => {
    const candidate = Object.entries(shiftDefaults).find(([, range]) => range.start >= plannedEndInput.value);
    if (!candidate) return;
    plannedSecondShiftSelect.value = candidate[0];
    plannedSecondStartInput.value = candidate[1].start;
    plannedSecondEndInput.value = candidate[1].end;
  };
  const syncSecondShiftFields = () => {
    const enabled = secondShiftToggle.checked;
    secondShiftFields.hidden = !enabled;
    secondShiftFields.querySelectorAll('input,select').forEach((input) => { input.disabled = !enabled; });
    if (enabled && plannedSecondStartInput.value < plannedEndInput.value) suggestSecondShift();
  };
  secondShiftToggle.addEventListener('change', syncSecondShiftFields);
  plannedSecondShiftSelect.addEventListener('change', applySecondShift);
  [plannedSecondStartInput, plannedSecondEndInput].forEach((input) => input.addEventListener('change', () => { plannedSecondShiftSelect.value = 'custom'; }));
  plannedEndInput.addEventListener('change', () => { if (secondShiftToggle.checked && plannedSecondStartInput.value < plannedEndInput.value) suggestSecondShift(); });
  syncSecondShiftFields();
  createForm.addEventListener('submit', (event) => {
    if (!secondShiftToggle.checked) return;
    if (!plannedSecondStartInput.value || !plannedSecondEndInput.value || plannedSecondStartInput.value >= plannedSecondEndInput.value || plannedSecondStartInput.value < plannedEndInput.value) {
      event.preventDefault();
      alert('Ca thứ hai phải bắt đầu sau khi ca thứ nhất kết thúc và không được trùng giờ.');
      plannedSecondStartInput.focus();
    }
  });
  [plannedStartInput, plannedEndInput].forEach((input) => input?.addEventListener('change', () => {
    if (plannedShiftSelect) plannedShiftSelect.value = 'custom';
  }));
  document.getElementById('save-shift-preset')?.addEventListener('click', async () => {
    const name = document.getElementById('new-shift-name').value.trim();
    const start = document.getElementById('new-shift-start').value;
    const end = document.getElementById('new-shift-end').value;
    if (!name || !start || !end || start >= end) return alert('Hãy nhập tên ca và giờ bắt đầu/kết thúc hợp lệ.');
    try {
      const preset = await jsonRequest({action: 'create_shift_preset', name, start_time: start, end_time: end});
      addPresetOption(preset.preset);
      scheduleTimePresets.push({...preset.preset, id: 'preset-' + preset.preset.id, icon: '⏰', is_default: false});
      renderAllPresets();
      document.dispatchEvent(new CustomEvent('schedulepresetcreated', {detail: preset.preset}));
      plannedStartInput.value = start;
      plannedEndInput.value = end;
      document.getElementById('new-shift-name').value = '';
      alert('Đã lưu ca “' + name + '”.');
    } catch (error) { alert(error.message); }
  });

  const classDialog = document.getElementById('class-dialog');
  const editForm = document.getElementById('class-form');
  const noteLabel = document.createElement('label');
  noteLabel.innerHTML = 'Ghi chú lịch<textarea name="notes" id="edit-class-notes" placeholder="Phòng học hoặc thông tin cần lưu trên lịch"></textarea>';
  editForm.querySelector('.dialog-actions').before(noteLabel);
  const editSchedule = document.createElement('fieldset');
  editSchedule.className = 'edit-schedule-fields';
  editSchedule.innerHTML = `<legend>Lịch học</legend>
    <label class="edit-schedule-toggle"><input type="checkbox" name="update_schedule" value="1" id="edit-update-schedule"> Thay đổi lịch từ ngày áp dụng</label>
    <div class="edit-schedule-inputs">
      <p class="schedule-note">Các buổi trước ngày áp dụng được giữ nguyên. Các buổi từ ngày đó trở đi sẽ theo lịch mới.</p>
      <div class="time-grid"><label>Ngày áp dụng<input type="date" name="schedule_apply_date" id="edit-schedule-apply-date" min="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d'); ?>"></label><label>Tổng số buổi<input type="number" name="total_sessions" id="edit-total-sessions" min="0" max="500"></label></div>
      <div class="weekday-label">Thứ học</div>
      <div class="weekday-options"><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="1"><span>Thứ 2</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="2"><span>Thứ 3</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="3"><span>Thứ 4</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="4"><span>Thứ 5</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="5"><span>Thứ 6</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="6"><span>Thứ 7</span></label><label class="weekday-option"><input type="checkbox" name="planned_weekdays[]" value="7"><span>Chủ nhật</span></label></div>
      <div class="time-grid"><label>Giờ bắt đầu<input type="time" name="planned_start_time" id="edit-planned-start-time"></label><label>Giờ kết thúc<input type="time" name="planned_end_time" id="edit-planned-end-time"></label></div>
    </div>`;
  editSchedule.querySelector('.edit-schedule-inputs').insertAdjacentHTML('beforeend', `<label class="second-shift-toggle"><input type="checkbox" name="use_second_daily_shift" value="1" id="edit-use-second-daily-shift"> Một ngày học 2 ca liên tiếp</label><div class="second-shift-fields" id="edit-second-shift-fields" hidden><strong><i class='bx bx-time-five'></i> Ca thứ hai trong cùng ngày</strong><div class="time-grid"><label>Giờ bắt đầu ca 2<input type="time" name="planned_second_start_time" id="edit-planned-second-start-time"></label><label>Giờ kết thúc ca 2<input type="time" name="planned_second_end_time" id="edit-planned-second-end-time"></label></div><small class="schedule-note">Số buổi được tính theo từng ca; ca thứ hai không được trùng giờ ca thứ nhất.</small></div>`);
  noteLabel.after(editSchedule);
  const updateScheduleToggle = document.getElementById('edit-update-schedule');
  const editScheduleInputs = editSchedule.querySelector('.edit-schedule-inputs');
  const editSecondShiftToggle = document.getElementById('edit-use-second-daily-shift');
  const editSecondShiftFields = document.getElementById('edit-second-shift-fields');
  const editSecondStartInput = document.getElementById('edit-planned-second-start-time');
  const editSecondEndInput = document.getElementById('edit-planned-second-end-time');
  const syncEditSecondShift = (scheduleEnabled = updateScheduleToggle.checked) => {
    editSecondShiftFields.hidden = !editSecondShiftToggle.checked;
    editSecondShiftFields.querySelectorAll('input,select').forEach((input) => {
      input.disabled = !scheduleEnabled || !editSecondShiftToggle.checked;
    });
  };
  const setScheduleInputsEnabled = (enabled) => {
    editScheduleInputs.querySelectorAll('input').forEach((input) => { input.disabled = !enabled; });
    editSchedule.classList.toggle('is-enabled', enabled);
    syncEditSecondShift(enabled);
  };
  updateScheduleToggle.addEventListener('change', () => setScheduleInputsEnabled(updateScheduleToggle.checked));
  editSecondShiftToggle.addEventListener('change', () => syncEditSecondShift());
  editForm.addEventListener('submit', (event) => {
    if (!updateScheduleToggle.checked || !editSecondShiftToggle.checked) return;
    const firstEnd = document.getElementById('edit-planned-end-time').value;
    if (!editSecondStartInput.value || !editSecondEndInput.value || editSecondStartInput.value >= editSecondEndInput.value || editSecondStartInput.value < firstEnd) {
      event.preventDefault();
      alert('Ca thứ hai phải bắt đầu sau khi ca thứ nhất kết thúc và không được trùng giờ.');
      editSecondStartInput.focus();
    }
  });
  setScheduleInputsEnabled(false);
  const completionDialog = document.getElementById('complete-class-dialog');
  const completionForm = document.getElementById('complete-class-form');
  const completionButton = document.getElementById('confirm-complete-class');
  const openCompletionDialog = (classId, className) => {
    document.getElementById('complete-class-id').value = classId;
    document.getElementById('complete-class-name').textContent = className || 'đã chọn';
    completionButton.disabled = false;
    if (!completionDialog.open) completionDialog.showModal();
  };
  document.getElementById('cancel-complete-class').addEventListener('click', () => completionDialog.close());
  completionForm.addEventListener('submit', () => { completionButton.disabled = true; });
  completionDialog.addEventListener('close', () => { completionButton.disabled = false; });
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form === completionForm || form.elements.namedItem('action')?.value !== 'complete_class') return;
    event.preventDefault();
    openCompletionDialog(form.elements.namedItem('class_id')?.value, form.closest('.info-cell')?.querySelector('.class-title')?.textContent);
  });
  const jsonRequest = async (body) => {
    const response = await fetch(location.href, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({...body, csrf_token: token})});
    const data = await response.json();
    if (!data.ok) throw new Error(data.message || 'Không thể lấy dữ liệu lớp.');
    return data;
  };
  document.querySelectorAll('.info-cell').forEach((cell) => {
    const row = cell.closest('tr');
    const classId = row?.querySelector('.schedule-cell')?.dataset.classId;
    const head = cell.querySelector('.class-head');
    if (!classId || !head) return;
    head.querySelector('form')?.remove();
    const actions = document.createElement('div');
    actions.className = 'class-actions';
    actions.innerHTML = `<button type="button" class="class-edit" title="Sửa lớp"><i class='bx bx-edit'></i></button><form method="post"><input type="hidden" name="csrf_token" value="${token}"><input type="hidden" name="action" value="complete_class"><input type="hidden" name="class_id" value="${classId}"><input type="hidden" name="month" value="<?php echo htmlspecialchars($month, ENT_QUOTES); ?>"><button type="submit" class="class-complete" title="Kết thúc lớp"><i class='bx bx-check'></i></button></form><form method="post"><input type="hidden" name="csrf_token" value="${token}"><input type="hidden" name="action" value="delete_class"><input type="hidden" name="class_id" value="${classId}"><input type="hidden" name="month" value="<?php echo htmlspecialchars($month, ENT_QUOTES); ?>"><button type="submit" class="class-delete" title="Xóa lớp"><i class='bx bx-trash'></i></button></form>`;
    const pauseForm = document.createElement('form');
    pauseForm.method = 'post';
    pauseForm.innerHTML = `<input type="hidden" name="csrf_token" value="${token}"><input type="hidden" name="action" value="pause_class"><input type="hidden" name="class_id" value="${classId}"><input type="hidden" name="month" value="<?php echo htmlspecialchars($month, ENT_QUOTES); ?>"><button type="submit" class="class-pause" title="Tạm dừng lớp"><i class='bx bx-pause'></i></button>`;
    pauseForm.addEventListener('submit', (event) => { if (!confirm('Tạm dừng lớp này? Lớp sẽ được ẩn khỏi lịch mặc định.')) event.preventDefault(); });
    actions.querySelector('.class-edit').after(pauseForm);
    const moveForm = (direction, icon, label) => {
      const form = document.createElement('form'); form.method = 'post';
      form.innerHTML = `<input type="hidden" name="csrf_token" value="${token}"><input type="hidden" name="action" value="move_class"><input type="hidden" name="class_id" value="${classId}"><input type="hidden" name="direction" value="${direction}"><input type="hidden" name="month" value="<?php echo htmlspecialchars($month, ENT_QUOTES); ?>"><button type="submit" class="class-edit" title="${label}"><i class='bx ${icon}'></i></button>`;
      return form;
    };
    actions.prepend(moveForm('down', 'bx-down-arrow-alt', 'Đưa lớp xuống'));
    actions.prepend(moveForm('up', 'bx-up-arrow-alt', 'Đưa lớp lên'));
    actions.querySelectorAll('form').forEach((form) => form.remove());
    const headSide = document.createElement('div');
    headSide.className = 'class-head-side';
    headSide.append(actions);
    const progressBadge = cell.querySelector('.class-progress');
    if (progressBadge) headSide.append(progressBadge);
    head.append(headSide);
    actions.querySelector('.class-edit').addEventListener('click', async () => {
      try {
        const data = await jsonRequest({action: 'get_class', class_id: +classId});
        const classData = data.class;
        document.getElementById('edit-class-id').value = classData.id;
        document.getElementById('edit-class-name').value = classData.class_name || '';
        document.getElementById('edit-class-notes').value = classData.notes || '';
        const teacher = document.getElementById('edit-teacher-id'); if (teacher) teacher.value = classData.teacher_id || '';
        const editShift = document.getElementById('edit-time-shift'); if (editShift) editShift.value = classData.time_shift || 'morning';
        document.getElementById('edit-student-names').value = classData.students || '';
        updateScheduleToggle.checked = false;
        setScheduleInputsEnabled(false);
        document.getElementById('edit-total-sessions').value = classData.total_sessions || 0;
        document.getElementById('edit-schedule-apply-date').value = <?php echo json_encode(date('Y-m-d')); ?>;
        document.getElementById('edit-planned-start-time').value = String(classData.planned_start_time || '08:00').slice(0, 5);
        document.getElementById('edit-planned-end-time').value = String(classData.planned_end_time || '11:00').slice(0, 5);
        editSecondShiftToggle.checked = Boolean(classData.planned_second_start_time && classData.planned_second_end_time);
        editSecondStartInput.value = String(classData.planned_second_start_time || '14:00').slice(0, 5);
        editSecondEndInput.value = String(classData.planned_second_end_time || '17:00').slice(0, 5);
        syncEditSecondShift(false);
        const plannedDays = String(classData.planned_weekdays || '').split(',');
        editSchedule.querySelectorAll('input[name="planned_weekdays[]"]').forEach((input) => { input.checked = plannedDays.includes(input.value); });
        const formActions = document.querySelector('#class-form .dialog-actions');
        let statusActions = document.getElementById('class-status-actions');
        if (!statusActions) {
          statusActions = document.createElement('div'); statusActions.id = 'class-status-actions'; statusActions.className = 'dialog-actions';
          formActions.before(statusActions);
        }
        const submitClassAction = (action, message) => {
          if (!confirm(message)) return;
          document.querySelector('#class-form input[name="action"]').value = action;
          document.getElementById('class-form').submit();
        };
        statusActions.innerHTML = `<button type="button" class="btn btn-outline" id="pause-edit-class"><i class='bx bx-pause'></i> Tạm dừng lớp</button><button type="button" class="btn btn-outline" id="complete-edit-class"><i class='bx bx-check'></i> Kết thúc lớp</button><button type="button" class="btn btn-outline" id="delete-edit-class"><i class='bx bx-trash'></i> Xóa lớp</button>`;
        document.getElementById('pause-edit-class').addEventListener('click', () => submitClassAction('pause_class', 'Tạm dừng lớp này? Lớp sẽ được ẩn khỏi lịch mặc định.'));
        document.getElementById('complete-edit-class').addEventListener('click', () => openCompletionDialog(classData.id, classData.class_name));
        document.getElementById('delete-edit-class').addEventListener('click', () => window.lmsScheduleDelete.deleteClass(classData.id, classData.class_name));
        classDialog.showModal();
      } catch (error) { alert(error.message); }
    });
  });
  document.getElementById('close-class-dialog')?.addEventListener('click', () => classDialog.close());
  const pausedDialog = document.getElementById('paused-dialog');
  pausedDialog?.querySelectorAll('form[method="post"]').forEach((form) => {
    form.insertAdjacentHTML('afterbegin', '<input type="hidden" name="scope" value="<?php echo $showOwnSchedule ? 'mine' : 'all'; ?>">');
  });
  const pausedButton = document.createElement('button');
  pausedButton.type = 'button'; pausedButton.className = 'btn btn-outline';
  pausedButton.innerHTML = `<i class='bx bx-pause-circle'></i> Lịch tạm dừng (<?php echo count($pausedClasses); ?>)`;
  pausedButton.addEventListener('click', () => pausedDialog.showModal());
  document.querySelector('.month-bar')?.append(pausedButton);

  const orderStatus = document.createElement('span');
  orderStatus.className = 'class-order-status saved';
  orderStatus.innerHTML = "<i class='bx bx-sort-up'></i> Tự xếp theo giờ (24 giờ)";
  document.querySelector('.month-bar')?.append(orderStatus);
})();
</script>
<script>
(() => {
  const form = document.getElementById('slot-form');
  const grid = form?.querySelector('.time-grid');
  if (!form || !grid) return;
  const presetSelect = document.getElementById('slot-time-preset');
  const startInput = document.getElementById('slot-start');
  const endInput = document.getElementById('slot-end');
  const timePresets = <?php echo json_encode($scheduleTimePresets, JSON_UNESCAPED_UNICODE); ?>;
  const addTimePreset = (preset) => {
    const start = String(preset.start_time).slice(0, 5);
    const end = String(preset.end_time).slice(0, 5);
    const presetId = String(preset.id).replace(/^preset-/, '');
    presetSelect.querySelector('option[data-preset-id="' + presetId + '"]')?.remove();
    const option = document.createElement('option');
    option.value = start + '|' + end;
    option.textContent = (preset.icon || '⏰') + ' ' + preset.name + ' · ' + start + ' – ' + end;
    option.dataset.presetId = presetId;
    option.dataset.start = start;
    option.dataset.end = end;
    presetSelect.insertBefore(option, presetSelect.querySelector('option[value="custom"]'));
    [...presetSelect.querySelectorAll('option:not([value="custom"])')]
      .sort((first, second) => first.dataset.start.localeCompare(second.dataset.start)
        || first.dataset.end.localeCompare(second.dataset.end)
        || first.textContent.localeCompare(second.textContent, 'vi'))
      .forEach((item) => presetSelect.insertBefore(item, presetSelect.querySelector('option[value="custom"]')));
  };
  timePresets.forEach(addTimePreset);
  document.addEventListener('schedulepresetcreated', (event) => addTimePreset(event.detail));
  const syncPreset = () => {
    const value = startInput.value + '|' + endInput.value;
    presetSelect.value = [...presetSelect.options].some((option) => option.value === value) ? value : 'custom';
  };
  presetSelect.addEventListener('change', () => {
    if (presetSelect.value === 'custom') return;
    const [start, end] = presetSelect.value.split('|');
    startInput.value = start;
    endInput.value = end;
  });
  startInput.addEventListener('input', syncPreset);
  endInput.addEventListener('input', syncPreset);
  form.addEventListener('slotdialogopen', () => window.setTimeout(syncPreset));
  const options = <?php echo json_encode($substituteTeachers, JSON_UNESCAPED_UNICODE); ?>;
  const label = document.createElement('label');
  label.innerHTML = 'Giáo viên dạy thay <select id="slot-substitute-teacher"><option value="">Giáo viên phụ trách lớp</option></select><small>Chỉ áp dụng cho buổi này; lịch sẽ hiện ở tài khoản giáo viên dạy thay.</small>';
  const select = label.querySelector('select');
  options.forEach((teacher) => {
    const option = document.createElement('option');
    option.value = teacher.id; option.textContent = teacher.name; select.append(option);
  });
  grid.after(label);
  const slotSubstitutes = <?php $slotSubstituteMap = []; foreach ($slots as $classSlots) foreach ($classSlots as $dateSlots) foreach ($dateSlots as $savedSlot) $slotSubstituteMap[(int) $savedSlot['id']] = (int) ($savedSlot['substitute_teacher_id'] ?? 0); echo json_encode($slotSubstituteMap); ?>;
  document.addEventListener('teachingslotsdeleted', ({detail}) => {
    (detail.deleted_slot_ids || []).forEach((id) => { delete slotSubstitutes[id]; });
    (detail.added_slots || []).forEach((slot) => { slotSubstitutes[slot.id] = +(slot.substitute_teacher_id || 0); });
  });
  document.querySelectorAll('.schedule-cell').forEach((cell) => cell.addEventListener('click', (event) => {
    const slot = event.target.closest('.slot');
    select.value = slot ? String(slotSubstitutes[slot.dataset.slotId] || '') : '';
  }));
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const requestedSlotId = +document.getElementById('slot-id').value;
    const submitButton = form.querySelector('button[type="submit"]');
    const originalButtonHtml = submitButton.innerHTML;
    submitButton.disabled = true;
    submitButton.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Đang lưu...";
    try {
      const response = await fetch(location.href, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({
        action: 'save_slot', csrf_token: <?php echo json_encode(csrfToken()); ?>,
        class_id: +document.getElementById('slot-class-id').value,
        slot_id: +document.getElementById('slot-id').value,
        date: document.getElementById('slot-date').value,
        start_time: document.getElementById('slot-start').value,
        end_time: document.getElementById('slot-end').value,
        substitute_teacher_id: +select.value
      })});
      const result = await response.json();
      if (!result.ok) throw new Error(result.message || 'Không thể lưu ca dạy.');
      (result.deleted_slot_ids || []).forEach((slotId) => {
        const removedSlot = document.querySelector('.slot[data-slot-id="' + slotId + '"]');
        if (!removedSlot) return;
        const removedControls = removedSlot.nextElementSibling?.classList.contains('attendance-toggle') ? removedSlot.nextElementSibling : null;
        removedControls?.remove();
        removedSlot.remove();
      });
      const savedSlot = result.slot;
      const cell = document.querySelector('.schedule-cell[data-class-id="' + savedSlot.class_id + '"][data-date="' + savedSlot.date + '"]');
      if (!cell) throw new Error('Đã lưu ca dạy nhưng không tìm thấy ô lịch để cập nhật.');

      let slotButton = document.querySelector('.slot[data-slot-id="' + savedSlot.id + '"]');
      const previousCell = slotButton?.closest('.schedule-cell');
      const movedToAnotherCell = !!slotButton && previousCell !== cell;
      if (movedToAnotherCell) {
        const oldControls = slotButton.nextElementSibling?.classList.contains('attendance-toggle') ? slotButton.nextElementSibling : null;
        oldControls?.remove();
      }
      if (!slotButton) {
        slotButton = document.createElement('button');
        slotButton.type = 'button';
        slotButton.className = 'slot';
      }
      slotButton.dataset.slotId = savedSlot.id;
      slotButton.dataset.start = savedSlot.start_time.slice(0, 5);
      slotButton.dataset.end = savedSlot.end_time.slice(0, 5);
      slotButton.textContent = slotButton.dataset.start + ' – ' + slotButton.dataset.end;
      slotSubstitutes[savedSlot.id] = +(savedSlot.substitute_teacher_id || 0);

      if (movedToAnotherCell || !slotButton.isConnected) cell.insertBefore(slotButton, cell.querySelector('.add-slot'));
      const addButton = cell.querySelector('.add-slot');
      [...cell.querySelectorAll('.slot')]
        .sort((first, second) =>
          first.dataset.start.localeCompare(second.dataset.start)
          || first.dataset.end.localeCompare(second.dataset.end)
          || Number(first.dataset.slotId) - Number(second.dataset.slotId)
        )
        .forEach((button) => cell.insertBefore(button, addButton));
      if ((result.is_new_slot || requestedSlotId <= 0 || movedToAnotherCell) && typeof window.enhanceTeachingScheduleSlot === 'function') {
        window.enhanceTeachingScheduleSlot(slotButton);
      }
      document.getElementById('slot-id').value = savedSlot.id;
      document.getElementById('schedule-dialog').close();
    } catch (error) {
      alert(error.message);
    } finally {
      submitButton.disabled = false;
      submitButton.innerHTML = originalButtonHtml;
    }
  });
})();
</script>
<style>
/* Dùng cùng cơ chế cố định tiêu đề và ca học của teacher_schedules.php. */
.calendar-wrap{position:relative;--schedule-header-height:70px}
.calendar-wrap .schedule-table th,
.calendar-wrap .schedule-table th.info-head{position:static}
.calendar-wrap .schedule-table .shift-label{position:sticky;top:var(--schedule-header-height);z-index:12;box-shadow:0 2px 6px rgba(0,0,0,.24)}
.calendar-wrap .schedule-table th{height:var(--schedule-header-height);box-sizing:border-box}
.calendar-wrap .schedule-table td.info-cell{z-index:4}
.schedule-sticky-head{position:sticky;top:0;left:0;z-index:20;height:0;overflow:visible;pointer-events:none}
.schedule-sticky-head__content{position:absolute;top:0;left:0;height:var(--schedule-header-height);overflow:hidden;background:#1f517e}
.schedule-sticky-head__content table{margin:0!important;border-collapse:separate;border-spacing:0;table-layout:fixed}
.schedule-sticky-head__content th{height:var(--schedule-header-height)!important;box-sizing:border-box;background:#1f517e!important}
.schedule-sticky-head__content th.weekend{background:#3d3d3d!important}
.calendar-wrap .schedule-table th.today,.schedule-sticky-head__content th.today{box-shadow:inset 0 -4px 0 #ff3b6b!important}
.schedule-sticky-shift{position:absolute;top:0;left:0;z-index:19;height:0;overflow:visible;pointer-events:none}
.schedule-sticky-shift__content{position:absolute;top:0;left:0;display:none;box-sizing:border-box;padding:8px 14px;color:#fff;font-weight:800;font-size:13px;letter-spacing:.5px;white-space:nowrap;overflow:hidden;box-shadow:0 2px 6px rgba(0,0,0,.24);will-change:transform}
</style>
<script>
(() => {
    document.querySelectorAll('.calendar-wrap').forEach((wrap) => {
        const table = wrap.querySelector('.schedule-table');
        if (!table || !table.tHead || wrap.querySelector('.schedule-sticky-head')) return;

        const sticky = document.createElement('div');
        sticky.className = 'schedule-sticky-head';
        const content = document.createElement('div');
        content.className = 'schedule-sticky-head__content';
        const cloneTable = table.cloneNode(false);
        const colgroup = document.createElement('colgroup');
        cloneTable.appendChild(colgroup);
        cloneTable.appendChild(table.tHead.cloneNode(true));
        content.appendChild(cloneTable);
        sticky.appendChild(content);
        wrap.prepend(sticky);

        const shiftSticky = document.createElement('div');
        shiftSticky.className = 'schedule-sticky-shift';
        const shiftContent = document.createElement('div');
        shiftContent.className = 'schedule-sticky-shift__content';
        shiftSticky.appendChild(shiftContent);
        wrap.prepend(shiftSticky);
        const shiftLabels = Array.from(table.querySelectorAll('tbody .shift-label'));
        let activeShift = null;

        const syncHeader = () => {
            const cells = Array.from(table.tHead.rows[0].cells);
            colgroup.replaceChildren(...cells.map((cell) => {
                const col = document.createElement('col');
                col.style.width = `${cell.getBoundingClientRect().width}px`;
                return col;
            }));
            const width = table.getBoundingClientRect().width;
            cloneTable.style.width = `${width}px`;
            content.style.width = `${width}px`;
            content.style.transform = `translateX(${-wrap.scrollLeft}px)`;

            const headerHeight = Math.max(70, Math.ceil(table.tHead.getBoundingClientRect().height));
            wrap.style.setProperty('--schedule-header-height', `${headerHeight}px`);
            content.style.height = `${headerHeight}px`;

            const stickyLine = wrap.scrollTop + headerHeight + 1;
            let currentShift = null;
            shiftLabels.forEach((label) => {
                if (label.parentElement.offsetTop <= stickyLine) currentShift = label;
            });

            if (!currentShift) {
                if (activeShift) activeShift.style.visibility = '';
                shiftContent.style.display = 'none';
                activeShift = null;
                return;
            }

            if (currentShift !== activeShift) {
                if (activeShift) activeShift.style.visibility = '';
                shiftContent.textContent = currentShift.textContent.trim();
                shiftContent.style.background = getComputedStyle(currentShift).backgroundColor;
                currentShift.style.visibility = 'hidden';
                activeShift = currentShift;
            }
            shiftContent.style.display = 'block';
            shiftContent.style.width = `${width}px`;
            shiftContent.style.height = `${Math.ceil(currentShift.getBoundingClientRect().height)}px`;
            shiftContent.style.transform = `translate3d(${-wrap.scrollLeft}px, ${wrap.scrollTop + headerHeight}px, 0)`;
        };

        wrap.addEventListener('scroll', syncHeader, { passive: true });
        window.addEventListener('resize', syncHeader);
        syncHeader();
    });
})();
</script>
<style>
.slot.status-pending{background:#dbeafe;color:#173b68}.slot.status-present{background:#86efac;color:#123c22;box-shadow:inset 0 0 0 1px #22c55e}.slot.status-absent{background:#fca5a5;color:#5f1515;box-shadow:inset 0 0 0 1px #ef4444;text-decoration:line-through}.slot.student-makeup{background:#fde68a;color:#5b3b08;text-decoration:none}.schedule-cell.attendance-present{background:rgba(34,197,94,.16)!important}.schedule-cell.attendance-absent{background:rgba(239,68,68,.17)!important}.attendance-toggle{display:grid;grid-template-columns:1fr 1fr;gap:3px;margin:3px 0 1px}.attendance-choice,.attendance-reopen{min-height:25px;padding:3px 4px;border:1px solid var(--border-color);border-radius:6px;background:rgba(255,255,255,.035);color:var(--text-muted);font:700 10px/1.15 inherit;cursor:pointer}.attendance-choice:hover,.attendance-reopen:hover{filter:brightness(1.12)}.attendance-choice.is-present{border-color:#22c55e;background:#166534;color:#dcfce7}.attendance-choice.is-absent{border-color:#ef4444;background:#991b1b;color:#fee2e2}.attendance-choice:disabled{cursor:wait;opacity:.65}.attendance-reopen{display:flex;width:100%;align-items:center;justify-content:center;gap:5px;margin:3px 0 1px;border-color:#60a5fa;background:rgba(37,99,235,.12);color:#bfdbfe}.attendance-reopen:hover{background:rgba(37,99,235,.24)}.individual-attendance-open,.attendance-collapse{grid-column:1/-1}.individual-attendance-open{border-color:#60a5fa;color:#bfdbfe}.attendance-collapse{border-style:dashed}.student-attendance-dialog{width:min(620px,calc(100vw - 28px))}.student-attendance-list{display:grid;gap:8px;max-height:min(58vh,520px);overflow:auto}.student-attendance-row{display:grid;grid-template-columns:minmax(130px,1fr) auto;align-items:center;gap:12px;padding:10px 12px;border:1px solid var(--border-color);border-radius:10px}.student-attendance-row strong{overflow-wrap:anywhere}.student-attendance-actions{display:grid;grid-template-columns:repeat(2,82px);gap:5px}.student-attendance-status{min-height:20px;color:var(--text-muted);font-size:12px}@media(max-width:520px){.student-attendance-row{grid-template-columns:1fr}.student-attendance-actions{grid-template-columns:1fr 1fr}}
</style>
<style>.slot.student-makeup.status-present{background:#86efac;color:#123c22;text-decoration:none}.slot.student-makeup.status-absent{background:#fca5a5;color:#5f1515}</style>
<script>
(() => {
    const today = <?php echo json_encode($todayDate); ?>;
    const token = <?php echo json_encode(csrfToken()); ?>;
    const classStudents = <?php echo json_encode($classStudents, JSON_UNESCAPED_UNICODE); ?>;
    const studentAttendance = <?php echo json_encode($studentAttendanceMap, JSON_UNESCAPED_UNICODE); ?>;
    const attendanceBySlot = <?php $slotAttendanceMap = []; foreach ($slots as $classSlots) foreach ($classSlots as $dateSlots) foreach ($dateSlots as $savedSlot) $slotAttendanceMap[(int) $savedSlot['id']] = (string) ($savedSlot['attendance_status'] ?? 'pending'); echo json_encode($slotAttendanceMap); ?>;
    const makeupStudentBySlot = <?php $slotMakeupStudentMap = []; foreach ($slots as $classSlots) foreach ($classSlots as $dateSlots) foreach ($dateSlots as $savedSlot) if (!empty($savedSlot['makeup_student_id'])) $slotMakeupStudentMap[(int) $savedSlot['id']] = ['id' => (int) $savedSlot['makeup_student_id'], 'name' => (string) $savedSlot['makeup_student_name']]; echo json_encode($slotMakeupStudentMap, JSON_UNESCAPED_UNICODE); ?>;

    const dialog = document.createElement('dialog');
    dialog.className = 'schedule-dialog student-attendance-dialog';
    dialog.innerHTML = '<form method="dialog"><h2 class="dialog-title">Điểm danh từng học viên</h2><p class="schedule-note student-attendance-subtitle"></p><div class="student-attendance-status"></div><div class="student-attendance-list"></div><div class="dialog-actions"><button class="btn btn-outline" value="cancel">Đóng</button></div></form>';
    document.body.append(dialog);
    const dialogList = dialog.querySelector('.student-attendance-list');
    const dialogStatus = dialog.querySelector('.student-attendance-status');
    let activeSlot = null;

    const refreshCellColor = (cell) => {
        const statuses = [...cell.querySelectorAll('.slot')].map((slot) => slot.dataset.attendanceStatus || 'pending');
        cell.classList.remove('attendance-present', 'attendance-absent');
        if (statuses.includes('absent')) cell.classList.add('attendance-absent');
        else if (statuses.length && statuses.every((status) => status === 'present')) cell.classList.add('attendance-present');
    };

    const updateClassLearnedProgress = (classId, previousStatus, nextStatus) => {
        if (previousStatus === nextStatus) return;
        const progress = document.querySelector('.class-progress[data-progress-class-id="' + classId + '"]');
        if (!progress) return;
        let learned = Number(progress.dataset.learned || 0);
        const total = Number(progress.dataset.total || 0);
        if (previousStatus === 'present') learned--;
        if (nextStatus === 'present') learned++;
        learned = Math.max(0, learned);
        progress.dataset.learned = String(learned);
        progress.querySelector('.class-progress-value').textContent = learned + '/' + total + ' buổi';
        progress.classList.toggle('is-complete', total > 0 && learned >= total);
    };

    const paintSlot = (slot, status) => {
        const previousStatus = slot.dataset.attendanceStatus;
        const target = makeupStudentBySlot[slot.dataset.slotId];
        slot.dataset.attendanceStatus = status;
        attendanceBySlot[slot.dataset.slotId] = status;
        slot.classList.remove('status-pending', 'status-present', 'status-absent');
        slot.classList.add('status-' + status);
        if (target) slot.classList.add('student-makeup');
        slot.closest('.schedule-cell')?.querySelectorAll('.attendance-choice').forEach((choice) => {
            if (choice.dataset.slotId !== slot.dataset.slotId || choice.dataset.studentId) return;
            choice.classList.toggle('is-present', status === 'present' && choice.dataset.status === 'present');
            choice.classList.toggle('is-absent', status === 'absent' && choice.dataset.status === 'absent');
        });
        const cell = slot.closest('.schedule-cell');
        if (cell) {
            refreshCellColor(cell);
            if (!target && previousStatus !== undefined) updateClassLearnedProgress(cell.dataset.classId, previousStatus, status);
        }
    };

    const postAttendance = async (payload) => {
        const response = await fetch(location.href, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({...payload, csrf_token: token})});
        const result = await response.json();
        if (!result.ok) throw new Error(result.message || 'Không thể cập nhật điểm danh.');
        return result;
    };

    const removeDeletedSlots = (ids = []) => ids.forEach((id) => {
        const removed = document.querySelector('.slot[data-slot-id="' + id + '"]');
        if (!removed) return;
        const controls = removed.nextElementSibling?.matches('.attendance-toggle, .attendance-reopen') ? removed.nextElementSibling : null;
        const cell = removed.closest('.schedule-cell');
        controls?.remove(); removed.remove(); if (cell) refreshCellColor(cell);
    });

    const renderAddedSlots = (result, sourceCell) => (result.added_slots || []).forEach((added) => {
        makeupStudentBySlot[added.id] = {id: +result.student_id, name: result.student_name};
        attendanceBySlot[added.id] = 'pending';
        const cell = document.querySelector('.schedule-cell[data-class-id="' + sourceCell.dataset.classId + '"][data-date="' + added.date + '"]');
        if (!cell || cell.querySelector('.slot[data-slot-id="' + added.id + '"]')) return;
        const slot = document.createElement('button');
        slot.type = 'button'; slot.className = 'slot'; slot.dataset.slotId = added.id;
        slot.dataset.start = added.start_time; slot.dataset.end = added.end_time;
        cell.insertBefore(slot, cell.querySelector('.add-slot'));
        enhanceSlot(slot);
    });

    const sendStudentAttendance = async (slot, studentId, status, buttons) => {
        const cell = slot.closest('.schedule-cell');
        buttons.querySelectorAll('button').forEach((button) => { button.disabled = true; });
        try {
            const result = await postAttendance({action: 'set_student_attendance', class_id: +cell.dataset.classId, slot_id: +slot.dataset.slotId, student_id: +studentId, attendance_status: status});
            studentAttendance[slot.dataset.slotId] ||= {};
            studentAttendance[slot.dataset.slotId][studentId] = status;
            paintSlot(slot, result.attendance_status || 'present');
            removeDeletedSlots(result.deleted_slot_ids);
            renderAddedSlots(result, cell);
            document.dispatchEvent(new CustomEvent('studentprogresschanged', {detail: {classId: +cell.dataset.classId}}));
            dialogStatus.textContent = result.message + ' Đã học ' + result.progress.completed + '/' + result.progress.total + ' buổi.';
            if (activeSlot === slot) renderStudentRows(slot);
        } catch (error) {
            alert(error.message);
            buttons.querySelectorAll('button').forEach((button) => { button.disabled = false; });
        }
    };

    const choiceButton = (slot, studentId, value, label, current, container) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'attendance-choice' + (current === value ? ' is-' + value : '');
        button.dataset.status = value;
        button.dataset.slotId = slot.dataset.slotId;
        if (studentId) button.dataset.studentId = studentId;
        button.textContent = label;
        button.addEventListener('click', async (event) => {
            event.preventDefault(); event.stopPropagation();
            if (studentId) return sendStudentAttendance(slot, studentId, value, container);
            if (slot.dataset.attendanceStatus === value) return;
            container.querySelectorAll('button').forEach((item) => { item.disabled = true; });
            try {
                const cell = slot.closest('.schedule-cell');
                const result = await postAttendance({action: 'set_attendance', class_id: +cell.dataset.classId, slot_id: +slot.dataset.slotId, attendance_status: value});
                paintSlot(slot, result.attendance_status);
                document.dispatchEvent(new CustomEvent('studentprogresschanged', {detail: {classId: +cell.dataset.classId}}));
            } catch (error) { alert(error.message); }
            container.querySelectorAll('button').forEach((item) => { item.disabled = false; });
        });
        return button;
    };

    function renderStudentRows(slot) {
        const cell = slot.closest('.schedule-cell');
        const students = classStudents[cell.dataset.classId] || [];
        dialogList.replaceChildren();
        students.filter((student) => !student.completed_on || cell.dataset.date <= student.completed_on).forEach((student) => {
            const row = document.createElement('div');
            row.className = 'student-attendance-row';
            const name = document.createElement('strong'); name.textContent = student.name;
            const actions = document.createElement('div'); actions.className = 'student-attendance-actions';
            const explicit = studentAttendance[slot.dataset.slotId]?.[student.id];
            const current = explicit || (slot.dataset.attendanceStatus === 'present' ? 'present' : 'pending');
            actions.append(choiceButton(slot, student.id, 'present', '✓ Có học', current, actions));
            actions.append(choiceButton(slot, student.id, 'absent', '✕ Vắng', current, actions));
            row.append(name, actions); dialogList.append(row);
        });
    }

    const openStudentDialog = (slot) => {
        activeSlot = slot;
        const cell = slot.closest('.schedule-cell');
        dialog.querySelector('.student-attendance-subtitle').textContent = cell.dataset.className + ' · ' + new Date(cell.dataset.date + 'T00:00:00').toLocaleDateString('vi-VN');
        dialogStatus.textContent = 'Người vắng sẽ được tự xếp lịch bù riêng nếu chưa học đủ số buổi.';
        renderStudentRows(slot);
        dialog.showModal();
    };

    const createAttendanceControls = (slot, canCollapse = false) => {
        const status = attendanceBySlot[slot.dataset.slotId] || 'pending';
        const cell = slot.closest('.schedule-cell');
        const target = makeupStudentBySlot[slot.dataset.slotId];
        const controls = document.createElement('div'); controls.className = 'attendance-toggle';
        if (target) {
            controls.append(choiceButton(slot, target.id, 'present', '✓ Có học', status, controls));
            controls.append(choiceButton(slot, target.id, 'absent', '✕ Vắng', status, controls));
        } else {
            controls.append(choiceButton(slot, null, 'present', '✓ Có học', status, controls));
            controls.append(choiceButton(slot, null, 'absent', '✕ Vắng', status, controls));
            if ((classStudents[cell.dataset.classId] || []).length >= 2) {
                const individual = document.createElement('button');
                individual.type = 'button'; individual.className = 'attendance-choice individual-attendance-open'; individual.textContent = '👥 Điểm danh từng người';
                individual.addEventListener('click', (event) => { event.preventDefault(); event.stopPropagation(); openStudentDialog(slot); });
                controls.append(individual);
            }
        }
        if (canCollapse) {
            const collapse = document.createElement('button');
            collapse.type = 'button'; collapse.className = 'attendance-choice attendance-collapse'; collapse.textContent = 'Thu gọn';
            collapse.addEventListener('click', (event) => {
                event.preventDefault(); event.stopPropagation();
                controls.replaceWith(createPastAttendanceButton(slot));
            });
            controls.append(collapse);
        }
        return controls;
    };

    const createPastAttendanceButton = (slot) => {
        const button = document.createElement('button');
        button.type = 'button'; button.className = 'attendance-reopen';
        button.innerHTML = "<i class='bx bx-revision'></i> Điểm danh lại";
        button.addEventListener('click', (event) => {
            event.preventDefault(); event.stopPropagation();
            const controls = createAttendanceControls(slot, true);
            button.replaceWith(controls);
            paintSlot(slot, slot.dataset.attendanceStatus || 'pending');
        });
        return button;
    };

    const enhanceSlot = (slot) => {
        const status = attendanceBySlot[slot.dataset.slotId] || 'pending';
        const cell = slot.closest('.schedule-cell');
        const target = makeupStudentBySlot[slot.dataset.slotId];
        if (target) slot.textContent = slot.dataset.start + ' – ' + slot.dataset.end + ' · Bù ' + target.name;
        paintSlot(slot, status);
        if (!cell || cell.dataset.date > today) return;
        const existingControls = slot.nextElementSibling;
        if (existingControls?.matches('.attendance-toggle, .attendance-reopen')) existingControls.remove();
        if (cell.dataset.date < today) {
            slot.after(createPastAttendanceButton(slot));
            return;
        }
        slot.after(createAttendanceControls(slot));
        paintSlot(slot, status);
    };

    window.enhanceTeachingScheduleSlot = enhanceSlot;
    document.addEventListener('teachingslotsdeleted', ({detail: result}) => {
        document.dispatchEvent(new CustomEvent('studentprogresschanged', {detail: {classId: +result.class_id}}));
        removeDeletedSlots(result.deleted_slot_ids);
        (result.deleted_slot_ids || []).forEach((id) => {
            delete studentAttendance[id];
            delete attendanceBySlot[id];
            delete makeupStudentBySlot[id];
        });
        (result.added_slots || []).forEach((added) => {
            attendanceBySlot[added.id] = added.attendance_status || 'pending';
            const cell = document.querySelector('.schedule-cell[data-class-id="' + result.class_id + '"][data-date="' + added.date + '"]');
            if (!cell || cell.querySelector('.slot[data-slot-id="' + added.id + '"]')) return;
            const slot = document.createElement('button');
            slot.type = 'button'; slot.className = 'slot';
            slot.dataset.slotId = added.id;
            slot.dataset.start = added.start_time; slot.dataset.end = added.end_time;
            slot.textContent = added.start_time + ' – ' + added.end_time;
            const next = [...cell.querySelectorAll('.slot')].find((existing) =>
                existing.dataset.start > added.start_time
                || (existing.dataset.start === added.start_time && existing.dataset.end > added.end_time));
            cell.insertBefore(slot, next || cell.querySelector('.add-slot'));
            enhanceSlot(slot);
        });
        const progress = document.querySelector('.class-progress[data-progress-class-id="' + result.class_id + '"]');
        if (progress && result.class_progress) {
            const {learned, total} = result.class_progress;
            progress.dataset.learned = String(learned); progress.dataset.total = String(total);
            progress.querySelector('.class-progress-value').textContent = learned + '/' + total + ' buổi';
            progress.classList.toggle('is-complete', total > 0 && learned >= total);
        }
    });
    document.querySelectorAll('.slot').forEach(enhanceSlot);
})();
</script>
<script>
document.querySelectorAll('input[type="time"]').forEach((input) => {
  input.lang = 'vi-VN';
  input.step = '60';
  input.setAttribute('aria-label', (input.getAttribute('aria-label') || input.closest('label')?.textContent || 'Thời gian').trim() + ' (24 giờ, HH:mm)');
});
document.querySelectorAll('form[method="post"]').forEach((form) => {
  if (form.querySelector('input[name="date"]')) return;
  const input = document.createElement('input');
  input.type = 'hidden';
  input.name = 'date';
  input.value = <?php echo json_encode($selectedDate); ?>;
  form.prepend(input);
});
</script>
<style>
.student-progress{margin-top:7px;font-size:12px}.student-progress summary{cursor:pointer;color:#93c5fd;font-weight:700}.student-progress-list{display:grid;gap:8px;margin-top:7px}.student-progress-row{display:grid;grid-template-columns:1fr auto;gap:4px 8px;line-height:1.35}.student-progress-row span{overflow-wrap:anywhere}.student-progress-row strong{white-space:nowrap}.student-progress-status{color:#ffd166}.student-progress-action{grid-column:1/-1;justify-self:start;border:1px solid var(--border-color);border-radius:6px;background:transparent;color:#93c5fd;padding:3px 7px;font:inherit;cursor:pointer}.student-progress-action:disabled{opacity:.6;cursor:wait}
</style>
<script>
(() => {
  const token = <?php echo json_encode(csrfToken()); ?>;
  document.querySelectorAll('.student-progress').forEach((panel) => {
    const loadProgress = async () => {
      if (!panel.open) return;
      const list = panel.querySelector('.student-progress-list');
      list.textContent = 'Đang tải...';
      try {
        const response = await fetch(location.href, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({action: 'get_student_progress', class_id: Number(panel.dataset.classId), csrf_token: token})});
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'Không thể tải tiến độ.');
        list.replaceChildren();
        if (!data.students.length) { list.textContent = 'Chưa có học viên.'; return; }
        data.students.forEach((student) => {
          const row = document.createElement('div'); row.className = 'student-progress-row';
          const name = document.createElement('span'); name.textContent = student.student_name;
          const progress = document.createElement('strong'); progress.textContent = Number(student.completed) + '/' + data.total + ' buổi';
          row.append(name, progress); list.append(row);
          if (student.completed_on) {
            const status = document.createElement('span'); status.className = 'student-progress-status';
            status.textContent = 'Đã kết thúc (' + student.completed_on.split('-').reverse().join('/') + ')';
            row.append(status);
          }
          if (data.can_manage) {
            const button = document.createElement('button'); button.type = 'button'; button.className = 'student-progress-action';
            button.textContent = student.completed_on ? 'Mở lại học viên' : 'Kết thúc học viên';
            button.addEventListener('click', async () => {
              const completing = !student.completed_on;
              if (!confirm(completing ? 'Kết thúc học viên ' + student.student_name + '? Các buổi sau hôm nay sẽ không tính vào tiến độ của học viên này.' : 'Mở lại học viên ' + student.student_name + '? Các buổi của lớp sẽ được tính trở lại.')) return;
              button.disabled = true;
              try {
                const response = await fetch(location.href, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json'}, body: JSON.stringify({action: 'set_student_completion', class_id: Number(panel.dataset.classId), student_id: Number(student.id), completed: completing, csrf_token: token})});
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.message || 'Không thể cập nhật học viên.');
                location.reload();
              } catch (error) { alert(error.message); button.disabled = false; }
            });
            row.append(button);
          }
        });
      } catch (error) { list.textContent = error.message; }
    };
    panel.addEventListener('toggle', loadProgress);
    document.addEventListener('studentprogresschanged', (event) => { if (Number(panel.dataset.classId) === event.detail.classId) loadProgress(); });
  });
})();
</script>
<?php require_once '../includes/footer.php'; ?>
