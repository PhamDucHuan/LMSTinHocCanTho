<?php
declare(strict_types=1);

require_once '../includes/security.php';
secureSessionStart();
require_once '../config/database.php';
require_once '../includes/schedule_time.php';
require_once '../includes/teaching_schedule_visibility.php';
require_once '../includes/teaching_schedule_export.php';

global $pdo;

$userId = (int) ($_SESSION['user_id'] ?? 0);
$role = (string) ($_SESSION['user_role'] ?? '');
if ($userId <= 0 || !in_array($role, ['admin', 'teacher', 'administrative_staff'], true)) {
    header('Location: ../index.php');
    exit;
}

$selectedDate = (string) ($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}
try {
    $anchorDay = new DateTimeImmutable($selectedDate);
} catch (Throwable) {
    $anchorDay = new DateTimeImmutable('today');
}
$exportPeriod = (string) ($_GET['period'] ?? 'week');
$isMonthExport = $exportPeriod === 'month';
if ($isMonthExport) {
    $rangeStart = $anchorDay->modify('first day of this month');
    $rangeEnd = $anchorDay->modify('last day of this month');
    $rangeTitle = 'THÁNG ' . $rangeStart->format('m/Y');
    $rangeNoun = 'tháng';
} else {
    $rangeStart = $anchorDay->modify('-' . ((int) $anchorDay->format('N') - 1) . ' days');
    $rangeEnd = $rangeStart->modify('+6 days');
    $rangeTitle = 'TUẦN ' . $rangeStart->format('d/m/Y') . ' - ' . $rangeEnd->format('d/m/Y');
    $rangeNoun = 'tuần';
}

$requestedTeacherId = filter_input(INPUT_GET, 'teacher_id', FILTER_VALIDATE_INT);
$scope = (string) ($_GET['scope'] ?? '');
$canViewOtherTeachers = in_array($role, ['admin', 'administrative_staff'], true);
$teacherId = null;
if ($canViewOtherTeachers && $requestedTeacherId) {
    $teacherId = (int) $requestedTeacherId;
} elseif ($role !== 'admin' || $scope === 'mine') {
    $teacherId = $userId;
}

$teacherName = 'Tất cả giáo viên';
if ($teacherId !== null) {
    $teacherStmt = $pdo->prepare("SELECT name FROM users WHERE id=? AND role IN ('teacher','administrative_staff','admin') AND is_approved=1 AND COALESCE(is_locked,0)=0 LIMIT 1");
    $teacherStmt->execute([$teacherId]);
    $teacherNameResult = $teacherStmt->fetchColumn();
    if ($teacherNameResult === false) {
        http_response_code(404);
        exit('Không tìm thấy giáo viên.');
    }
    $teacherName = (string) $teacherNameResult;
}

$classVisibility = teachingScheduleClassVisibilitySql($rangeStart->format('Y-m-d'), $rangeEnd->format('Y-m-d'));
$sql =
    "SELECT ts.id, ts.teaching_date, ts.start_time, ts.end_time, ts.substitute_teacher_id,
            tc.id AS class_id, tc.class_name, tc.time_shift, tc.sort_order,
            COALESCE(c.title, tc.class_name) AS display_name,
            tc.teacher_id, owner.name AS teacher_name, replacement.name AS substitute_teacher_name,
            COUNT(DISTINCT tcs.id) AS student_count,
            GROUP_CONCAT(DISTINCT tcs.student_name ORDER BY tcs.student_name SEPARATOR ', ') AS student_names
     FROM teaching_schedule_slots ts
     JOIN teaching_classes tc ON tc.id=ts.teaching_class_id
     LEFT JOIN courses c ON c.id=tc.course_id
     LEFT JOIN users owner ON owner.id=tc.teacher_id
     LEFT JOIN users replacement ON replacement.id=ts.substitute_teacher_id
     LEFT JOIN teaching_class_students tcs ON tcs.teaching_class_id=tc.id
        AND (ts.makeup_student_id IS NULL OR ts.makeup_student_id=tcs.id)
        AND (ts.is_shared_makeup=0 OR EXISTS (SELECT 1 FROM teaching_schedule_makeup_students member
            WHERE member.slot_id=ts.id AND member.student_id=tcs.id))
     " . teachingScheduleClassDatesJoinSql() . "
     WHERE " . $classVisibility['sql'] . " AND ts.teaching_date BETWEEN ? AND ?";
$params = [...$classVisibility['params'], $rangeStart->format('Y-m-d'), $rangeEnd->format('Y-m-d')];
if ($teacherId !== null) {
    $sql .= ' AND (tc.teacher_id=? OR ts.substitute_teacher_id=?)';
    $params[] = $teacherId;
    $params[] = $teacherId;
}
$sql .=
    " GROUP BY ts.id, ts.teaching_date, ts.start_time, ts.end_time, ts.substitute_teacher_id,
               tc.id, tc.class_name, tc.time_shift, tc.sort_order, c.title,
               tc.teacher_id, owner.name, replacement.name
      ORDER BY ts.teaching_date, ts.start_time, ts.end_time,
               tc.sort_order, tc.id, ts.id";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as &$row) {
    $row = array_merge($row, teachingScheduleSlotAssignment($row, $teacherId));
}
unset($row);

$matrixClasses = [];
if (!$isMonthExport) {
    $classSql =
    "SELECT tc.id, tc.class_name, tc.time_shift, tc.sort_order,
            COALESCE(range_schedule.first_start_time, tc.planned_start_time,
                CASE tc.time_shift WHEN 'afternoon' THEN '12:00:00' WHEN 'evening' THEN '17:30:00' ELSE '00:00:00' END) AS display_start_time,
            COALESCE(range_schedule.first_end_time, tc.planned_end_time, '23:59:59') AS display_end_time,
            CASE
                WHEN COALESCE(range_schedule.first_start_time, tc.planned_start_time, CASE tc.time_shift WHEN 'afternoon' THEN '12:00:00' WHEN 'evening' THEN '17:30:00' ELSE '00:00:00' END) >= '17:30:00' THEN 'evening'
                WHEN COALESCE(range_schedule.first_start_time, tc.planned_start_time, CASE tc.time_shift WHEN 'afternoon' THEN '12:00:00' WHEN 'evening' THEN '17:30:00' ELSE '00:00:00' END) >= '12:00:00' THEN 'afternoon'
                ELSE 'morning'
            END AS display_time_shift,
            COALESCE(c.title, tc.class_name) AS display_name,
            owner.name AS teacher_name,
            COUNT(DISTINCT tcs.id) AS student_count,
            GROUP_CONCAT(DISTINCT tcs.student_name ORDER BY tcs.student_name SEPARATOR ', ') AS student_names
     FROM teaching_classes tc
     LEFT JOIN courses c ON c.id=tc.course_id
     LEFT JOIN users owner ON owner.id=tc.teacher_id
     LEFT JOIN (
         SELECT teaching_class_id, MIN(start_time) AS first_start_time, MIN(end_time) AS first_end_time
         FROM teaching_schedule_slots
         WHERE teaching_date BETWEEN ? AND ?
         GROUP BY teaching_class_id
     ) range_schedule ON range_schedule.teaching_class_id=tc.id
     LEFT JOIN teaching_class_students tcs ON tcs.teaching_class_id=tc.id
     " . teachingScheduleClassDatesJoinSql() . "
     WHERE " . $classVisibility['sql'];
    $classParams = [$rangeStart->format('Y-m-d'), $rangeEnd->format('Y-m-d'), ...$classVisibility['params']];
    if ($teacherId !== null) {
        $classSql .= ' AND (tc.teacher_id=? OR EXISTS (
        SELECT 1 FROM teaching_schedule_slots substitute_slot
        WHERE substitute_slot.teaching_class_id=tc.id AND substitute_slot.substitute_teacher_id=?))';
        $classParams[] = $teacherId;
        $classParams[] = $teacherId;
    }
    $classSql .=
    " GROUP BY tc.id, tc.class_name, tc.time_shift, tc.sort_order, tc.planned_start_time, tc.planned_end_time, c.title, owner.name, range_schedule.first_start_time, range_schedule.first_end_time
      ORDER BY FIELD(display_time_shift, 'morning', 'afternoon', 'evening'), display_start_time, display_end_time, tc.sort_order, tc.id";
    $classStmt = $pdo->prepare($classSql);
    $classStmt->execute($classParams);
    $matrixClasses = $classStmt->fetchAll(PDO::FETCH_ASSOC);
}

$timeSlotNames = [];
if ($isMonthExport) {
    $rows = teachingScheduleExportGroupSessions($rows, $teacherId);
    $presetStmt = $pdo->query('SELECT name, start_time, end_time FROM teaching_shift_presets ORDER BY id');
    foreach ($presetStmt as $preset) {
        $timeKey = scheduleTimeRange24($preset['start_time'], $preset['end_time'], ' - ');
        $timeSlotNames[$timeKey] ??= (string) $preset['name'];
    }
}

$shiftLabels = [
    'morning' => 'Ca sáng',
    'afternoon' => 'Ca chiều',
    'evening' => 'Ca tối',
];
$matrixShiftTitles = [
    'morning' => 'BUỔI SÁNG',
    'afternoon' => 'BUỔI CHIỀU',
    'evening' => 'BUỔI TỐI',
];
$weekdayLabels = ['Thứ 2', 'Thứ 3', 'Thứ 4', 'Thứ 5', 'Thứ 6', 'Thứ 7', 'Chủ nhật'];
$summaries = [];
foreach ($shiftLabels as $key => $label) {
    $summaries[$key] = [
        'label' => $label,
        'sessions' => 0,
        'visible_sessions' => 0,
        'classes' => [],
        'students' => 0,
    ];
}
foreach ($rows as &$row) {
    $shift = scheduleMajorShift($row['start_time'] ?? '', (string) ($row['time_shift'] ?? 'morning'));
    $row['_shift'] = $shift;
    $summaries[$shift]['visible_sessions']++;
    if (!$row['counts_toward_total']) {
        continue;
    }
    $summaries[$shift]['sessions']++;
    foreach ($isMonthExport ? $row['counted_class_ids'] : [(int) $row['class_id']] as $classId) {
        $summaries[$shift]['classes'][$classId] = true;
    }
    $summaries[$shift]['students'] += (int) ($isMonthExport ? $row['counted_student_count'] : $row['student_count']);
}
unset($row);

$matrixSlots = [];
$matrixShiftGroups = ['morning' => [], 'afternoon' => [], 'evening' => []];
if ($isMonthExport) {
    foreach ($rows as $row) {
        $timeKey = scheduleTimeRange24($row['start_time'], $row['end_time'], ' - ');
        $matrixShiftGroups[$row['_shift']][$timeKey]['sessions'][$row['teaching_date']] = $row;
    }
    foreach ($matrixShiftGroups as &$timeSlots) {
        ksort($timeSlots, SORT_STRING);
    }
    unset($timeSlots);
} else {
    foreach ($rows as $row) {
        $matrixSlots[(int) $row['class_id']][(string) $row['teaching_date']][] =
            scheduleTimeRange24($row['start_time'], $row['end_time'], ' - ')
                . ($row['transfer_note'] !== '' ? "\n" . $row['transfer_note'] : '');
    }
    foreach ($matrixClasses as $class) {
        $shift = (string) ($class['display_time_shift'] ?? $class['time_shift'] ?? 'morning');
        if (!isset($matrixShiftGroups[$shift])) {
            $shift = 'morning';
        }
        $matrixShiftGroups[$shift][] = $class;
    }
}
$periodDays = [];
for ($day = $rangeStart; $day <= $rangeEnd; $day = $day->modify('+1 day')) {
    $periodDays[] = $day;
}

require_once __DIR__ . '/../includes/simple_xlsx.php';

$cell = static fn (mixed $value, int $style = 0, string $type = 'string'): array => [
    'value' => $value,
    'style' => $style,
    'type' => $type,
];

$summaryRows = [];
$summaryMerges = ['A1:J1', 'A2:J2', 'A4:J4'];
$summaryRows[] = ['height' => 30, 'cells' => [1 => $cell(
    'TỔNG HỢP LỊCH DẠY ' . $rangeTitle,
    1
)]];
$summaryRows[] = ['cells' => [1 => $cell(
    'Phạm vi: ' . $teacherName . ' · Xuất lúc ' . date('d/m/Y H:i')
        . ($isMonthExport ? "\nCùng ngày và cùng khung giờ tính 1 ca, không phụ thuộc số học viên." : '')
        . ($teacherId !== null ? "\nCa đã chuyển vẫn hiển thị và không cộng vào tổng ca dạy." : ''),
    $isMonthExport ? 19 : 2
)]];
if ($isMonthExport || $teacherId !== null) {
    $summaryRows[1]['height'] = $isMonthExport && $teacherId !== null ? 48 : 32;
    $summaryRows[1]['cells'][1]['style'] = 19;
}
$summaryRows[] = ['cells' => []];
$summaryRows[] = ['height' => 22, 'cells' => [1 => $cell('TỔNG HỢP THEO CA HỌC', 3)]];
$summaryRows[] = ['height' => 26, 'cells' => [
    1 => $cell('Ca học', 4),
    2 => $cell($isMonthExport ? 'Số ca' : 'Số buổi', 4),
    3 => $cell('Số lớp', 4),
    4 => $cell('Tổng lượt học viên', 4),
]];
foreach ($summaries as $summary) {
    if ($isMonthExport && $summary['visible_sessions'] === 0) {
        continue;
    }
    $summaryRows[] = ['cells' => [
        1 => $cell($summary['label'], 5),
        2 => $cell($summary['sessions'], 6, 'number'),
        3 => $cell(count($summary['classes']), 6, 'number'),
        4 => $cell($summary['students'], 6, 'number'),
    ]];
}
if ($isMonthExport) {
    $allClassIds = [];
    foreach ($summaries as $summary) {
        $allClassIds += $summary['classes'];
    }
    $summaryRows[] = ['cells' => [
        1 => $cell('Tổng cộng', 5),
        2 => $cell(array_sum(array_column($summaries, 'sessions')), 6, 'number'),
        3 => $cell(count($allClassIds), 6, 'number'),
        4 => $cell(array_sum(array_column($summaries, 'students')), 6, 'number'),
    ]];
}
$summaryRows[] = ['cells' => []];
$detailTitleRow = count($summaryRows) + 1;
$summaryRows[] = ['height' => 22, 'cells' => [1 => $cell($isMonthExport ? 'CHI TIẾT TỪNG CA HỌC' : 'CHI TIẾT TỪNG BUỔI HỌC', 3)]];
$summaryMerges[] = 'A' . $detailTitleRow . ':J' . $detailTitleRow;
$detailHeaderIndex = count($summaryRows);
$summaryRows[] = ['height' => 30, 'cells' => []];
foreach (['STT', 'Ngày', 'Thứ', 'Ca học', 'Giờ học', 'Lớp', 'Giáo viên phụ trách', 'Giáo viên dạy thay', 'Số học viên', 'Danh sách học viên'] as $column => $heading) {
    $summaryRows[$detailHeaderIndex]['cells'][$column + 1] = $cell($heading, 4);
}

if ($rows === []) {
    $emptyRowNumber = count($summaryRows) + 1;
    $summaryRows[] = ['cells' => [1 => $cell('Không có buổi học trong ' . $rangeNoun . ' này.', 5)]];
    $summaryMerges[] = 'A' . $emptyRowNumber . ':J' . $emptyRowNumber;
} else {
    $previousDetailDate = '';
    foreach ($rows as $index => $row) {
        $date = new DateTimeImmutable((string) $row['teaching_date']);
        $weekday = $weekdayLabels[(int) $date->format('N') - 1];
        $time = scheduleTimeRange24($row['start_time'], $row['end_time'], ' - ');

        if ($previousDetailDate !== (string) $row['teaching_date']) {
            $previousDetailDate = (string) $row['teaching_date'];
            $groupRowNumber = count($summaryRows) + 1;
            $summaryRows[] = ['height' => 22, 'cells' => [
                1 => $cell('NGÀY ' . $date->format('d/m/Y') . ' · ' . $weekday, 7),
            ]];
            $summaryMerges[] = 'A' . $groupRowNumber . ':J' . $groupRowNumber;
        }

        $detailHeight = 34;
        if ($isMonthExport || $row['transfer_note'] !== '') {
            foreach (['display_name', 'teacher_name', 'substitute_teacher_name', 'student_names', 'transfer_note'] as $field) {
                $detailHeight = max($detailHeight, min(409, 16 * (substr_count((string) $row[$field], "\n") + 1) + 12));
            }
        }
        $summaryRows[] = ['height' => $detailHeight, 'cells' => [
            1 => $cell($index + 1, 6, 'number'),
            2 => $cell($date->format('d/m/Y'), 5),
            3 => $cell($weekday, 5),
            4 => $cell($isMonthExport ? ($timeSlotNames[$time] ?? $shiftLabels[$row['_shift']]) : ($shiftLabels[$row['_shift']] ?? 'Ca học'), 5),
            5 => $cell($time, 5),
            6 => $cell($row['display_name'], 5),
            7 => $cell($row['teacher_name'] ?: 'Chưa phân công', 5),
            8 => $cell($row['transfer_note'] !== '' ? $row['transfer_note'] : ($row['substitute_teacher_name'] ?: ''), 5),
            9 => $cell((int) $row['student_count'], 6, 'number'),
            10 => $cell($row['student_names'] ?: '', 5),
        ]];
    }
}

$excelColumnName = static function (int $column): string {
    $name = '';
    while ($column > 0) {
        $column--;
        $name = chr(65 + ($column % 26)) . $name;
        $column = intdiv($column, 26);
    }
    return $name;
};
$matrixLastColumn = $excelColumnName(count($periodDays) + 1);
$matrixRows = [];
$matrixMerges = ['A1:' . $matrixLastColumn . '1', 'A2:' . $matrixLastColumn . '2'];
$matrixRows[] = ['height' => 30, 'cells' => [1 => $cell(
    'BẢNG LỊCH DẠY ' . $rangeTitle,
    1
)]];
$matrixRows[] = ['cells' => [1 => $cell('Phạm vi: ' . $teacherName, 2)]];
$matrixRows[] = ['height' => 34, 'cells' => [1 => $cell($isMonthExport ? 'CA HỌC / GIỜ HỌC' : 'LỚP / HỌC VIÊN', 8)]];
foreach ($periodDays as $index => $day) {
    $isWeekend = (int) $day->format('N') >= 6;
    $matrixRows[2]['cells'][$index + 2] = $cell(
        $weekdayLabels[(int) $day->format('N') - 1] . "\n" . $day->format('d/m'),
        $isWeekend ? 9 : 8
    );
}

$shiftStyleIds = ['morning' => 13, 'afternoon' => 14, 'evening' => 15];
if ($isMonthExport && $rows === []) {
    $matrixRows[] = ['height' => 24, 'cells' => [1 => $cell('Không có buổi học có học viên trong tháng này.', 12)]];
    $matrixMerges[] = 'A4:' . $matrixLastColumn . '4';
}
foreach ($matrixShiftGroups as $shiftKey => $classesInShift) {
    if ($isMonthExport && $classesInShift === []) {
        continue;
    }
    $shiftRowNumber = count($matrixRows) + 1;
    $matrixRows[] = ['height' => 24, 'cells' => [
        1 => $cell($matrixShiftTitles[$shiftKey], $shiftStyleIds[$shiftKey]),
    ]];
    $matrixMerges[] = 'A' . $shiftRowNumber . ':' . $matrixLastColumn . $shiftRowNumber;

    if ($classesInShift === []) {
        $emptyRowNumber = count($matrixRows) + 1;
        $matrixRows[] = ['height' => 24, 'cells' => [1 => $cell('Chưa có lớp trong ca này.', 12)]];
        $matrixMerges[] = 'A' . $emptyRowNumber . ':' . $matrixLastColumn . $emptyRowNumber;
        continue;
    }

    foreach ($classesInShift as $timeKey => $class) {
        if ($isMonthExport) {
            $description = (isset($timeSlotNames[$timeKey]) ? $timeSlotNames[$timeKey] . "\n" : '')
                . $timeKey . "\n" . array_sum(array_column($class['sessions'], 'counts_toward_total')) . ' ca dạy trong tháng';
            $rowCells = [1 => $cell($description, 10)];
            $rowHeight = 58;
            foreach ($periodDays as $index => $day) {
                $session = $class['sessions'][$day->format('Y-m-d')] ?? null;
                $text = '';
                if ($session) {
                    $text = $session['counts_toward_total']
                        ? '1 ca · ' . $session['counted_student_count'] . ' học viên'
                        : $session['student_count'] . ' học viên';
                    if ($session['transfer_note'] !== '') $text .= "\n" . $session['transfer_note'];
                    if ((string) $session['student_names'] !== '') $text .= "\n" . $session['student_names'];
                }
                $rowCells[$index + 2] = $cell($text, $session ? 11 : 12);
                $rowHeight = max($rowHeight, min(409, 16 * (substr_count($text, "\n") + 1) + 12));
            }
            $matrixRows[] = ['height' => $rowHeight, 'cells' => $rowCells];
            continue;
        }
        $classDescription = (string) $class['display_name']
            . "\n" . ($shiftLabels[$shiftKey] ?? 'Ca học')
            . ' · ' . (string) ($class['teacher_name'] ?: 'Chưa phân công')
            . ' · ' . (int) $class['student_count'] . ' học viên'
            . ((string) ($class['student_names'] ?? '') !== '' ? "\n" . (string) $class['student_names'] : '');
        $rowCells = [1 => $cell($classDescription, 10)];
        foreach ($periodDays as $index => $day) {
            $cellTimes = $matrixSlots[(int) $class['id']][$day->format('Y-m-d')] ?? [];
            $rowCells[$index + 2] = $cell(implode("\n", $cellTimes), $cellTimes ? 11 : 12);
        }
        $matrixRows[] = ['height' => 58, 'cells' => $rowCells];
    }
}

$workbook = new SimpleXlsxWorkbook();
$workbook->addSheet(
    'Tổng hợp',
    $summaryRows,
    [6, 14, 12, 13, 14, 32, 22, 22, 13, 42],
    $summaryMerges,
    ['freeze_rows' => $detailHeaderIndex + 1]
);
$workbook->addSheet(
    $isMonthExport ? 'Bảng lịch tháng' : 'Bảng lịch tuần',
    $matrixRows,
    array_merge([42], array_fill(0, count($periodDays), 18)),
    $matrixMerges,
    ['freeze_rows' => 3, 'freeze_columns' => 1]
);

$temporaryFile = tempnam(sys_get_temp_dir(), 'lms_schedule_');
if ($temporaryFile === false) {
    http_response_code(500);
    exit('Không thể tạo file Excel tạm.');
}

try {
    $workbook->save($temporaryFile);
    $filename = $isMonthExport
        ? 'lich-day-thang-' . $rangeStart->format('Y-m') . '.xlsx'
        : 'lich-day-tuan-' . $rangeStart->format('Y-m-d') . '-den-' . $rangeEnd->format('Y-m-d') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($temporaryFile));
    header('Cache-Control: max-age=0, no-cache, no-store, must-revalidate');
    readfile($temporaryFile);
} catch (Throwable $exception) {
    http_response_code(500);
    echo 'Không thể xuất file XLSX: ' . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8');
} finally {
    @unlink($temporaryFile);
}
exit;

function excelXmlText(mixed $value): string
{
    $text = (string) $value;
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '';
    return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function excelCell(mixed $value, string $type = 'String', string $style = ''): string
{
    $styleAttribute = $style !== '' ? ' ss:StyleID="' . excelXmlText($style) . '"' : '';
    return '<Cell' . $styleAttribute . '><Data ss:Type="' . $type . '">' . excelXmlText($value) . '</Data></Cell>';
}

$filename = 'lich-day-tuan-' . $weekStart->format('Y-m-d') . '-den-' . $weekEnd->format('Y-m-d') . '.xml';
header('Content-Type: application/xml; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0, no-cache, no-store, must-revalidate');

echo '<?xml version="1.0" encoding="UTF-8"?>';
?>
<?php echo '<?mso-application progid="Excel.Sheet"?>'; ?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
 xmlns:o="urn:schemas-microsoft-com:office:office"
 xmlns:x="urn:schemas-microsoft-com:office:excel"
 xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">
 <Styles>
  <Style ss:ID="Default" ss:Name="Normal"><Alignment ss:Vertical="Center"/><Font ss:FontName="Arial" ss:Size="10"/></Style>
  <Style ss:ID="Title"><Alignment ss:Horizontal="Center" ss:Vertical="Center"/><Font ss:FontName="Arial" ss:Size="16" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#1F517E" ss:Pattern="Solid"/></Style>
  <Style ss:ID="Subtitle"><Font ss:FontName="Arial" ss:Size="10" ss:Italic="1" ss:Color="#475569"/></Style>
  <Style ss:ID="Section"><Font ss:FontName="Arial" ss:Size="12" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#334155" ss:Pattern="Solid"/></Style>
  <Style ss:ID="Header"><Alignment ss:Horizontal="Center" ss:Vertical="Center" ss:WrapText="1"/><Font ss:FontName="Arial" ss:Size="10" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#2563EB" ss:Pattern="Solid"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1"/></Borders></Style>
  <Style ss:ID="Body"><Alignment ss:Vertical="Top" ss:WrapText="1"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/></Borders></Style>
  <Style ss:ID="Number"><Alignment ss:Horizontal="Center" ss:Vertical="Center"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/></Borders></Style>
  <Style ss:ID="DateGroup"><Alignment ss:Vertical="Center"/><Font ss:FontName="Arial" ss:Size="10" ss:Bold="1" ss:Color="#0F5132"/><Interior ss:Color="#D1FAE5" ss:Pattern="Solid"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#6EE7B7"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#6EE7B7"/></Borders></Style>
  <Style ss:ID="MatrixHeader"><Alignment ss:Horizontal="Center" ss:Vertical="Center" ss:WrapText="1"/><Font ss:FontName="Arial" ss:Size="10" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#245986" ss:Pattern="Solid"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#FFFFFF"/><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#5B83A7"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#5B83A7"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#5B83A7"/></Borders></Style>
  <Style ss:ID="MatrixWeekend"><Alignment ss:Horizontal="Center" ss:Vertical="Center" ss:WrapText="1"/><Font ss:FontName="Arial" ss:Size="10" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#3D3D3D" ss:Pattern="Solid"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#FFFFFF"/><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#666666"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#666666"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#666666"/></Borders></Style>
  <Style ss:ID="MatrixClass"><Alignment ss:Vertical="Top" ss:WrapText="1"/><Font ss:FontName="Arial" ss:Size="10" ss:Bold="1" ss:Color="#0F172A"/><Interior ss:Color="#E8F1F8" ss:Pattern="Solid"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#8BA9C1"/><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#8BA9C1"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#8BA9C1"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#8BA9C1"/></Borders></Style>
  <Style ss:ID="MatrixCell"><Alignment ss:Horizontal="Center" ss:Vertical="Center" ss:WrapText="1"/><Font ss:FontName="Arial" ss:Size="9" ss:Bold="1" ss:Color="#12352A"/><Interior ss:Color="#EAF7F1" ss:Pattern="Solid"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#8BA9C1"/><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#8BA9C1"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#8BA9C1"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#8BA9C1"/></Borders></Style>
  <Style ss:ID="MatrixEmpty"><Interior ss:Color="#F8FAFC" ss:Pattern="Solid"/><Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/><Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/><Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/><Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/></Borders></Style>
  <Style ss:ID="ShiftMorning"><Font ss:FontName="Arial" ss:Size="11" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#2563EB" ss:Pattern="Solid"/></Style>
  <Style ss:ID="ShiftAfternoon"><Font ss:FontName="Arial" ss:Size="11" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#EA580C" ss:Pattern="Solid"/></Style>
  <Style ss:ID="ShiftEvening"><Font ss:FontName="Arial" ss:Size="11" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#7C3AED" ss:Pattern="Solid"/></Style>
 </Styles>
 <Worksheet ss:Name="Tổng hợp">
  <Table>
   <Column ss:Width="36"/><Column ss:Width="76"/><Column ss:Width="66"/><Column ss:Width="68"/><Column ss:Width="82"/><Column ss:Width="170"/><Column ss:Width="115"/><Column ss:Width="115"/><Column ss:Width="74"/><Column ss:Width="240"/>
   <Row ss:Height="30"><Cell ss:MergeAcross="9" ss:StyleID="Title"><Data ss:Type="String">TỔNG HỢP LỊCH DẠY TUẦN <?php echo excelXmlText($weekStart->format('d/m/Y') . ' - ' . $weekEnd->format('d/m/Y')); ?></Data></Cell></Row>
   <Row><Cell ss:MergeAcross="9" ss:StyleID="Subtitle"><Data ss:Type="String">Phạm vi: <?php echo excelXmlText($teacherName); ?> · Xuất lúc <?php echo excelXmlText(date('d/m/Y H:i')); ?></Data></Cell></Row>
   <Row/>
   <Row><Cell ss:MergeAcross="9" ss:StyleID="Section"><Data ss:Type="String">TỔNG HỢP THEO CA HỌC</Data></Cell></Row>
   <Row><?php echo excelCell('Ca học', 'String', 'Header') . excelCell('Số buổi', 'String', 'Header') . excelCell('Số lớp', 'String', 'Header') . excelCell('Tổng lượt học viên', 'String', 'Header'); ?><Cell ss:MergeAcross="5"/></Row>
<?php foreach ($summaries as $summary): ?>
   <Row><?php echo excelCell($summary['label'], 'String', 'Body') . excelCell($summary['sessions'], 'Number', 'Number') . excelCell(count($summary['classes']), 'Number', 'Number') . excelCell($summary['students'], 'Number', 'Number'); ?></Row>
<?php endforeach; ?>
   <Row/>
   <Row><Cell ss:MergeAcross="9" ss:StyleID="Section"><Data ss:Type="String">CHI TIẾT TỪNG BUỔI HỌC</Data></Cell></Row>
   <Row><?php foreach (['STT','Ngày','Thứ','Ca học','Giờ học','Lớp','Giáo viên phụ trách','Giáo viên dạy thay','Số học viên','Danh sách học viên'] as $heading) echo excelCell($heading, 'String', 'Header'); ?></Row>
<?php if (!$rows): ?>
   <Row><Cell ss:MergeAcross="9" ss:StyleID="Body"><Data ss:Type="String">Không có buổi học trong tuần này.</Data></Cell></Row>
<?php else:
$previousDetailDate = '';
foreach ($rows as $index => $row):
    $date = new DateTimeImmutable((string) $row['teaching_date']);
    $weekday = $weekdayLabels[(int) $date->format('N') - 1];
    $time = scheduleTimeRange24($row['start_time'], $row['end_time'], ' - ');
    if ($previousDetailDate !== (string) $row['teaching_date']):
        $previousDetailDate = (string) $row['teaching_date'];
?>
   <Row ss:Height="22"><Cell ss:MergeAcross="9" ss:StyleID="DateGroup"><Data ss:Type="String"><?php echo excelXmlText('NGÀY ' . $date->format('d/m/Y') . ' · ' . $weekday); ?></Data></Cell></Row>
<?php endif; ?>
   <Row><?php
    echo excelCell($index + 1, 'Number', 'Number');
    echo excelCell($date->format('d/m/Y'), 'String', 'Body');
    echo excelCell($weekday, 'String', 'Body');
    echo excelCell($shiftLabels[$row['_shift']] ?? 'Ca học', 'String', 'Body');
    echo excelCell($time, 'String', 'Body');
    echo excelCell($row['display_name'], 'String', 'Body');
    echo excelCell($row['teacher_name'] ?: 'Chưa phân công', 'String', 'Body');
    echo excelCell($row['substitute_teacher_name'] ?: '', 'String', 'Body');
    echo excelCell((int) $row['student_count'], 'Number', 'Number');
    echo excelCell($row['student_names'] ?: '', 'String', 'Body');
   ?></Row>
<?php endforeach; endif; ?>
  </Table>
  <WorksheetOptions xmlns="urn:schemas-microsoft-com:office:excel"><FreezePanes/><FrozenNoSplit/><SplitHorizontal>10</SplitHorizontal><TopRowBottomPane>10</TopRowBottomPane><ActivePane>2</ActivePane><Selected/></WorksheetOptions>
 </Worksheet>
 <Worksheet ss:Name="Bảng lịch tuần">
  <Table>
   <Column ss:Width="230"/><?php foreach ($weekDays as $_): ?><Column ss:Width="105"/><?php endforeach; ?>
   <Row ss:Height="30"><Cell ss:MergeAcross="7" ss:StyleID="Title"><Data ss:Type="String">BẢNG LỊCH DẠY TUẦN <?php echo excelXmlText($weekStart->format('d/m/Y') . ' - ' . $weekEnd->format('d/m/Y')); ?></Data></Cell></Row>
   <Row><Cell ss:MergeAcross="7" ss:StyleID="Subtitle"><Data ss:Type="String">Phạm vi: <?php echo excelXmlText($teacherName); ?></Data></Cell></Row>
   <Row ss:Height="34">
    <?php echo excelCell('LỚP / HỌC VIÊN', 'String', 'MatrixHeader'); ?>
<?php foreach ($weekDays as $day): $isWeekend = (int) $day->format('N') >= 6; ?>
    <?php echo excelCell($weekdayLabels[(int) $day->format('N') - 1] . "\n" . $day->format('d/m'), 'String', $isWeekend ? 'MatrixWeekend' : 'MatrixHeader'); ?>
<?php endforeach; ?>
   </Row>
<?php
$shiftStyleIds = ['morning' => 'ShiftMorning', 'afternoon' => 'ShiftAfternoon', 'evening' => 'ShiftEvening'];
foreach ($matrixShiftGroups as $shiftKey => $classesInShift):
?>
   <Row ss:Height="24"><Cell ss:MergeAcross="7" ss:StyleID="<?php echo $shiftStyleIds[$shiftKey]; ?>"><Data ss:Type="String"><?php echo excelXmlText($matrixShiftTitles[$shiftKey]); ?></Data></Cell></Row>
<?php if (!$classesInShift): ?>
   <Row><Cell ss:MergeAcross="7" ss:StyleID="MatrixEmpty"><Data ss:Type="String">Chưa có lớp trong ca này.</Data></Cell></Row>
<?php else: foreach ($classesInShift as $class):
    $classShiftLabel = $shiftLabels[$shiftKey] ?? 'Ca học';
    $classDescription = (string) $class['display_name']
        . "\n" . $classShiftLabel . ' · ' . ((string) ($class['teacher_name'] ?: 'Chưa phân công')) . ' · ' . (int) $class['student_count'] . ' học viên'
        . ((string) ($class['student_names'] ?? '') !== '' ? "\n" . (string) $class['student_names'] : '');
?>
   <Row ss:Height="58">
    <?php echo excelCell($classDescription, 'String', 'MatrixClass'); ?>
<?php foreach ($weekDays as $day):
    $cellTimes = $matrixSlots[(int) $class['id']][$day->format('Y-m-d')] ?? [];
?>
    <?php echo excelCell(implode("\n", $cellTimes), 'String', $cellTimes ? 'MatrixCell' : 'MatrixEmpty'); ?>
<?php endforeach; ?>
   </Row>
<?php endforeach; endif; endforeach; ?>
  </Table>
  <WorksheetOptions xmlns="urn:schemas-microsoft-com:office:excel"><FreezePanes/><FrozenNoSplit/><SplitHorizontal>3</SplitHorizontal><TopRowBottomPane>3</TopRowBottomPane><SplitVertical>1</SplitVertical><LeftColumnRightPane>1</LeftColumnRightPane><ActivePane>0</ActivePane></WorksheetOptions>
 </Worksheet>
</Workbook>
