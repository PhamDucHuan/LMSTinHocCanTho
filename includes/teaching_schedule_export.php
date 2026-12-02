<?php
declare(strict_types=1);

require_once __DIR__ . '/schedule_time.php';

/** One occupied time interval on one date counts as one session across all classes. */
function teachingScheduleExportGroupSessions(array $rows): array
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
                'teachers' => [],
                'substitutes' => [],
            ];
        }
        // Duplicate slots for the same class must not repeat its roster or headcount.
        $groups[$key]['classes'][(int) $row['class_id']] = $row;
        $groups[$key]['teachers'][(string) ($row['teacher_name'] ?: 'Chưa phân công')] = true;
        if (!empty($row['substitute_teacher_name'])) {
            $groups[$key]['substitutes'][(string) $row['substitute_teacher_name']] = true;
        }
    }
    ksort($groups, SORT_STRING);

    $sessions = [];
    foreach ($groups as $group) {
        $classes = array_values($group['classes']);
        $sessions[] = [
            'teaching_date' => $group['teaching_date'],
            'start_time' => $group['start_time'],
            'end_time' => $group['end_time'],
            'time_shift' => $group['time_shift'],
            'class_ids' => array_keys($group['classes']),
            'display_name' => implode("\n", array_unique(array_column($classes, 'display_name'))),
            'teacher_name' => implode("\n", array_keys($group['teachers'])),
            'substitute_teacher_name' => implode("\n", array_keys($group['substitutes'])),
            'student_count' => array_sum(array_map(static fn (array $class): int => (int) $class['student_count'], $classes)),
            'student_names' => implode("\n", array_filter(array_column($classes, 'student_names'), static fn ($names): bool => (string) $names !== '')),
        ];
    }
    return $sessions;
}
