<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/teaching_schedule_export.php';

function scheduleExportAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$slot = static fn (array $changes = []): array => array_replace([
    'class_id' => 1,
    'teaching_date' => '2026-12-01',
    'start_time' => '08:00:00',
    'end_time' => '09:30:00',
    'time_shift' => 'morning',
    'display_name' => 'Lớp A',
    'teacher_name' => 'Giáo viên A',
    'substitute_teacher_name' => null,
    'student_count' => '2',
    'student_names' => 'An, Bình',
], $changes);

$shared = teachingScheduleExportGroupSessions([
    $slot(),
    $slot(['class_id' => 2, 'display_name' => 'Lớp B', 'teacher_name' => 'Giáo viên B',
        'substitute_teacher_name' => 'Giáo viên C', 'student_count' => '1', 'student_names' => 'Chi']),
]);
scheduleExportAssert(count($shared) === 1, 'Classes at the same time must count as one session.');
scheduleExportAssert($shared[0]['student_count'] === 3, 'Grouping must preserve the combined headcount.');
scheduleExportAssert($shared[0]['class_ids'] === [1, 2], 'Grouping must preserve all classes.');
foreach (['An, Bình', 'Chi'] as $names) {
    scheduleExportAssert(str_contains($shared[0]['student_names'], $names), 'Grouping lost student names.');
}
foreach (['Giáo viên A', 'Giáo viên B'] as $name) {
    scheduleExportAssert(str_contains($shared[0]['teacher_name'], $name), 'Grouping lost a teacher.');
}
scheduleExportAssert($shared[0]['substitute_teacher_name'] === 'Giáo viên C', 'Grouping lost a substitute teacher.');

$duplicate = teachingScheduleExportGroupSessions([$slot(), $slot(['start_time' => '8:00'])]);
scheduleExportAssert(count($duplicate) === 1 && $duplicate[0]['student_count'] === 2, 'Duplicate slots must not repeat the class roster or count.');
scheduleExportAssert($duplicate[0]['student_names'] === 'An, Bình', 'Duplicate slots repeated student names.');

$separate = teachingScheduleExportGroupSessions([
    $slot(['teaching_date' => '2026-12-31']),
    $slot(['start_time' => '09:30:00', 'end_time' => '11:00:00']),
    $slot(['end_time' => '10:00:00']),
    $slot(),
]);
scheduleExportAssert(count($separate) === 4, 'Different dates or start/end times must remain separate.');
scheduleExportAssert(array_column($separate, 'start_time') === ['08:00', '08:00', '09:30', '08:00'], 'Sessions must be ordered by date and time.');
scheduleExportAssert($separate[0]['end_time'] === '09:30' && $separate[3]['teaching_date'] === '2026-12-31', 'Month boundaries or end-time ordering were lost.');

$occupied = teachingScheduleExportGroupSessions([
    $slot(['class_id' => 2, 'student_count' => '0', 'student_names' => null]),
    $slot(),
    $slot(['class_id' => 3, 'start_time' => '18:00:00', 'end_time' => '19:30:00', 'student_count' => '0']),
]);
scheduleExportAssert(count($occupied) === 1 && $occupied[0]['class_ids'] === [1], 'Empty classes must not create sessions or join populated sessions.');
scheduleExportAssert(teachingScheduleExportGroupSessions([]) === [], 'An empty month must remain empty.');
scheduleExportAssert(teachingScheduleExportGroupSessions([$slot(['student_count' => '0'])]) === [], 'A month without students must have no sessions.');

echo "[PASS] Shared time slots count once; rosters and teachers preserved; duplicate slots; separate dates and intervals; chronological order; empty classes and months.\n";
