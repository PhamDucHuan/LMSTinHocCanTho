<?php
declare(strict_types=1);

/** Keep the owner's transferred slots visible while crediting the assigned teacher. */
function teachingScheduleSlotAssignment(array $slot, ?int $teacherId): array
{
    $ownerId = (int) ($slot['teacher_id'] ?? 0);
    $substituteId = (int) ($slot['substitute_teacher_id'] ?? 0);
    $assignedTeacherId = $substituteId > 0 ? $substituteId : $ownerId;
    $showTransfer = $substituteId > 0 && $substituteId !== $ownerId
        && ($teacherId === null || $teacherId === $ownerId);

    return [
        'counts_toward_total' => $teacherId === null || $assignedTeacherId === $teacherId,
        'transfer_note' => $showTransfer
            ? 'Đã chuyển cho ' . ((string) ($slot['substitute_teacher_name'] ?? '') ?: 'giáo viên #' . $substituteId)
            : '',
    ];
}
