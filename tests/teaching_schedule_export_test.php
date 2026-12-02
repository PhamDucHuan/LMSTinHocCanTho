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
    'teacher_id' => 10,
    'substitute_teacher_id' => null,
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

$transferredSlot = $slot(['substitute_teacher_id' => 20, 'substitute_teacher_name' => 'Giáo viên B']);
$sender = teachingScheduleExportGroupSessions([$transferredSlot], 10);
scheduleExportAssert(count($sender) === 1 && $sender[0]['class_ids'] === [1], 'Transferred slots must stay visible to the owner.');
scheduleExportAssert(!$sender[0]['counts_toward_total'] && $sender[0]['counted_class_ids'] === [] && $sender[0]['counted_student_count'] === 0, 'Transferred slots must not count toward the owner teaching totals.');
scheduleExportAssert($sender[0]['transfer_note'] === 'Đã chuyển cho Giáo viên B', 'Transferred slots must name the receiving teacher.');
scheduleExportAssert($sender[0]['student_names'] === 'An, Bình', 'Transferred slots must retain their roster.');
$receiver = teachingScheduleExportGroupSessions([$transferredSlot], 20);
scheduleExportAssert($receiver[0]['counts_toward_total'] && $receiver[0]['counted_student_count'] === 2, 'Received slots must count toward the substitute teaching totals.');
scheduleExportAssert($receiver[0]['transfer_note'] === '', 'Received slots must not be labeled as transferred away.');
$everyone = teachingScheduleExportGroupSessions([$transferredSlot]);
scheduleExportAssert($everyone[0]['counts_toward_total'], 'Transferring a slot must not remove it from all-teacher totals.');

$mixed = teachingScheduleExportGroupSessions([
    $transferredSlot,
    $slot(['class_id' => 2, 'display_name' => 'Lớp B', 'student_count' => '1', 'student_names' => 'Chi']),
], 10);
scheduleExportAssert(count($mixed) === 1 && $mixed[0]['counts_toward_total'], 'A shared interval still taught by the owner must count exactly once.');
scheduleExportAssert($mixed[0]['counted_class_ids'] === [2] && $mixed[0]['counted_student_count'] === 1 && $mixed[0]['student_count'] === 3, 'Mixed intervals must distinguish teaching totals from the full visible roster.');
scheduleExportAssert($mixed[0]['transfer_note'] === 'Lớp A: Đã chuyển cho Giáo viên B', 'Mixed intervals must identify the transferred class.');
$allTransferred = teachingScheduleExportGroupSessions([
    $transferredSlot,
    $slot(['class_id' => 2, 'substitute_teacher_id' => 30, 'substitute_teacher_name' => 'Giáo viên C']),
], 10);
scheduleExportAssert(count($allTransferred) === 1 && !$allTransferred[0]['counts_toward_total'], 'An interval fully transferred to other teachers must count zero for its owner.');
scheduleExportAssert(str_contains($allTransferred[0]['transfer_note'], 'Giáo viên B') && str_contains($allTransferred[0]['transfer_note'], 'Giáo viên C'), 'Multiple transfers must preserve every receiving teacher.');
$self = teachingScheduleSlotAssignment($slot(['substitute_teacher_id' => 10, 'substitute_teacher_name' => 'Giáo viên A']), 10);
scheduleExportAssert($self['counts_toward_total'] && $self['transfer_note'] === '', 'Assigning a slot back to its owner must restore its count and remove the transfer label.');
scheduleExportAssert(teachingScheduleSlotAssignment($slot(), 10)['counts_toward_total'], 'Regular owner slots must count.');
scheduleExportAssert(!teachingScheduleSlotAssignment($slot(), 20)['counts_toward_total'], 'Another teacher must not receive credit for an unrelated slot.');

echo "[PASS] Shared intervals, rosters, dates, empty months; outgoing/incoming transfers; sender/receiver/global totals; mixed intervals; multiple recipients; assigning back to the owner.\n";
