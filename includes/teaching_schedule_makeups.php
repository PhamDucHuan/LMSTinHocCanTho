<?php
declare(strict_types=1);

require_once __DIR__ . '/teaching_schedule_management.php';

/** Shared makeups credit only the students assigned to that session. */
function teachingSharedMakeupStudentSql(string $slot = 'ts', string $student = 'student'): string
{
    return "($slot.is_shared_makeup=0 OR EXISTS (SELECT 1 FROM teaching_schedule_makeup_students makeup_member
        WHERE makeup_member.slot_id=$slot.id AND makeup_member.student_id=$student.id))";
}

function teachingStudentProgress(PDO $pdo, int $classId, int $studentId, array $excludedSlots = []): array
{
    $totalStmt = $pdo->prepare('SELECT total_sessions FROM teaching_classes WHERE id=?');
    $totalStmt->execute([$classId]);
    $total = max(0, (int) $totalStmt->fetchColumn());
    $sql = "SELECT
        SUM(CASE WHEN ts.attendance_status<>'absent'
            AND (ts.makeup_student_id=student.id OR COALESCE(sa.attendance_status,'present')<>'absent') THEN 1 ELSE 0 END) AS eligible,
        SUM(CASE WHEN ts.attendance_status='present'
            AND (ts.makeup_student_id=student.id OR COALESCE(sa.attendance_status,'present')='present') THEN 1 ELSE 0 END) AS completed
        FROM teaching_schedule_slots ts
        JOIN teaching_class_students student ON student.id=? AND student.teaching_class_id=ts.teaching_class_id
        LEFT JOIN teaching_schedule_student_attendance sa ON sa.slot_id=ts.id AND sa.student_id=student.id
        WHERE ts.teaching_class_id=? AND (ts.makeup_student_id IS NULL OR ts.makeup_student_id=student.id)
            AND (student.completed_on IS NULL OR ts.teaching_date<=student.completed_on)
            AND " . teachingSharedMakeupStudentSql();
    $params = [$studentId, $classId];
    if ($excludedSlots) {
        $sql .= ' AND ts.id NOT IN (' . implode(',', array_fill(0, count($excludedSlots), '?')) . ')';
        array_push($params, ...$excludedSlots);
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $progress = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['total' => $total, 'eligible' => (int) ($progress['eligible'] ?? 0), 'completed' => (int) ($progress['completed'] ?? 0)];
}

/** Caller holds the class lock and transaction. Reuse pending slots, then append shared sessions. */
function rebalanceClassMakeupSchedule(PDO $pdo, int $classId, int $userId, ?int $protectedSlotId = null, ?string $today = null): array
{
    $result = ['added_slots' => [], 'updated_slots' => [], 'deleted_slot_ids' => []];
    $today ??= date('Y-m-d');
    $configStmt = $pdo->prepare('SELECT total_sessions, planned_weekdays, planned_start_date, planned_start_time, planned_end_time, planned_second_start_time, planned_second_end_time FROM teaching_classes WHERE id=?');
    $configStmt->execute([$classId]);
    $config = $configStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $total = (int) ($config['total_sessions'] ?? 0);
    $days = plannedWeekdays($config['planned_weekdays'] ?? '');
    $ranges = plannedDailyTimeRanges($config);
    if ($total <= 0 || !$days || !$ranges || empty($config['planned_start_date'])) return $result;

    $poolStmt = $pdo->prepare("SELECT id, teaching_date, start_time, end_time, substitute_teacher_id
        FROM teaching_schedule_slots WHERE teaching_class_id=? AND attendance_status='pending'
            AND teaching_date>=? AND (is_shared_makeup=1 OR makeup_student_id IS NOT NULL)
            AND COALESCE(substitute_teacher_id,0)=0
            AND NOT EXISTS (SELECT 1 FROM teaching_schedule_student_attendance saved_attendance WHERE saved_attendance.slot_id=teaching_schedule_slots.id)
            AND id<>? ORDER BY teaching_date, start_time, end_time, id");
    $poolStmt->execute([$classId, $today, $protectedSlotId ?? 0]);
    $pool = $poolStmt->fetchAll(PDO::FETCH_ASSOC);
    $poolIds = array_map('intval', array_column($pool, 'id'));
    $studentsStmt = $pdo->prepare('SELECT id, student_name FROM teaching_class_students WHERE teaching_class_id=? AND completed_on IS NULL ORDER BY student_name, id');
    $studentsStmt->execute([$classId]);
    $students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);
    $needed = [];
    foreach ($students as $student) {
        $progress = teachingStudentProgress($pdo, $classId, (int) $student['id'], $poolIds);
        $needed[(int) $student['id']] = $progress['completed'] >= $total ? 0 : max(0, $total - $progress['eligible']);
    }

    $clearMembers = $pdo->prepare('DELETE FROM teaching_schedule_makeup_students WHERE slot_id=?');
    $addMember = $pdo->prepare('INSERT INTO teaching_schedule_makeup_students (slot_id, student_id) VALUES (?, ?)');
    $deleteSlot = $pdo->prepare('DELETE FROM teaching_schedule_slots WHERE id=? AND teaching_class_id=?');
    $shareSlot = $pdo->prepare('UPDATE teaching_schedule_slots SET is_shared_makeup=1, is_makeup=1, makeup_student_id=NULL WHERE id=? AND teaching_class_id=?');
    $assign = static function (array $slot, bool $isNew) use (&$needed, &$result, $classId, $clearMembers, $addMember): void {
        $ids = array_keys(array_filter($needed, static fn (int $count): bool => $count > 0));
        $clearMembers->execute([(int) $slot['id']]);
        foreach ($ids as $id) {
            $addMember->execute([(int) $slot['id'], $id]);
            $needed[$id]--;
        }
        $result[$isNew ? 'added_slots' : 'updated_slots'][] = [
            'id' => (int) $slot['id'], 'class_id' => $classId, 'date' => $slot['teaching_date'],
            'start_time' => scheduleTime24($slot['start_time']), 'end_time' => scheduleTime24($slot['end_time']),
            'attendance_status' => 'pending', 'is_shared_makeup' => true, 'makeup_student_id' => null,
            'student_ids' => $ids, 'substitute_teacher_id' => $slot['substitute_teacher_id'] ?? null,
        ];
    };
    $usedTimes = [];
    foreach ($pool as $slot) {
        $key = $slot['teaching_date'] . '|' . scheduleTimeRange24($slot['start_time'], $slot['end_time']);
        if (max($needed ?: [0]) <= 0 || isset($usedTimes[$key])) {
            $clearMembers->execute([(int) $slot['id']]);
            $deleteSlot->execute([(int) $slot['id'], $classId]);
            $result['deleted_slot_ids'][] = (int) $slot['id'];
            continue;
        }
        $usedTimes[$key] = true;
        $shareSlot->execute([(int) $slot['id'], $classId]);
        $assign($slot, false);
    }
    if (max($needed ?: [0]) <= 0) return $result;

    $lastStmt = $pdo->prepare('SELECT MAX(teaching_date) FROM teaching_schedule_slots WHERE teaching_class_id=?');
    $lastStmt->execute([$classId]);
    $anchor = max($today, (string) ($lastStmt->fetchColumn() ?: $config['planned_start_date']));
    $cursor = (new DateTimeImmutable($anchor))->modify('+1 day');
    $insert = $pdo->prepare('INSERT INTO teaching_schedule_slots (teaching_class_id, teaching_date, start_time, end_time, is_makeup, is_shared_makeup, created_by) VALUES (?, ?, ?, ?, 1, 1, ?)');
    for ($guard = 0; max($needed ?: [0]) > 0 && $guard < 3660; $guard++, $cursor = $cursor->modify('+1 day')) {
        if (!in_array((int) $cursor->format('N'), $days, true)) continue;
        foreach ($ranges as [$start, $end]) {
            if (max($needed ?: [0]) <= 0) break;
            $insert->execute([$classId, $cursor->format('Y-m-d'), $start, $end, $userId]);
            $assign(['id' => (int) $pdo->lastInsertId(), 'teaching_date' => $cursor->format('Y-m-d'), 'start_time' => $start, 'end_time' => $end], true);
        }
    }
    return $result;
}
