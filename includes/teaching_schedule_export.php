<?php
declare(strict_types=1);

require_once __DIR__ . '/schedule_time.php';
require_once __DIR__ . '/teaching_schedule_assignment.php';

/** One occupied time interval on one date counts as one session across all classes. */
function teachingScheduleExportGroupSessions(array $rows, ?int $teacherId = null): array
{
    $groups = [];
    foreach ($rows as $row) {
        if ((int) $row['student_count'] <= 0) {
            continue;
        }
        $start = scheduleTime24($row['start_time']);
        $end = scheduleTime24($row['end_time']);
        $key = $row['teaching_date'] . '|' . $start . '|' . $end;
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'teaching_date' => (string) $row['teaching_date'],
                'start_time' => $start,
                'end_time' => $end,
                'time_shift' => scheduleMajorShift($start, (string) $row['time_shift']),
                'classes' => [],
                'counted_classes' => [],
                'transfer_notes' => [],
                'teachers' => [],
                'substitutes' => [],
            ];
        }
        // Duplicate slots for the same class must not repeat its roster or headcount.
        $groups[$key]['classes'][(int) $row['class_id']] = $row;
        $assignment = teachingScheduleSlotAssignment($row, $teacherId);
        if ($assignment['counts_toward_total']) {
            $groups[$key]['counted_classes'][(int) $row['class_id']] = $row;
        }
        if ($assignment['transfer_note'] !== '') {
            $groups[$key]['transfer_notes'][(int) $row['class_id']] = $assignment['transfer_note'];
        }
        $groups[$key]['teachers'][(string) ($row['teacher_name'] ?: 'Chưa phân công')] = true;
        if (!empty($row['substitute_teacher_name'])) {
            $groups[$key]['substitutes'][(string) $row['substitute_teacher_name']] = true;
        }
    }
    ksort($groups, SORT_STRING);

    $sessions = [];
    foreach ($groups as $group) {
        $classes = array_values($group['classes']);
        $notes = [];
        foreach ($group['transfer_notes'] as $classId => $note) {
            $notes[] = (count($classes) > 1 ? $group['classes'][$classId]['display_name'] . ': ' : '') . $note;
        }
        $sessions[] = [
            'teaching_date' => $group['teaching_date'],
            'start_time' => $group['start_time'],
            'end_time' => $group['end_time'],
            'time_shift' => $group['time_shift'],
            'class_ids' => array_keys($group['classes']),
            'counts_toward_total' => $group['counted_classes'] !== [],
            'counted_class_ids' => array_keys($group['counted_classes']),
            'counted_student_count' => array_sum(array_column($group['counted_classes'], 'student_count')),
            'transfer_note' => implode("\n", $notes),
            'display_name' => implode("\n", array_unique(array_column($classes, 'display_name'))),
            'teacher_name' => implode("\n", array_keys($group['teachers'])),
            'substitute_teacher_name' => implode("\n", array_keys($group['substitutes'])),
            'student_count' => array_sum(array_map(static fn (array $class): int => (int) $class['student_count'], $classes)),
            'student_names' => implode("\n", array_filter(array_column($classes, 'student_names'), static fn ($names): bool => (string) $names !== '')),
        ];
    }
    return $sessions;
}
