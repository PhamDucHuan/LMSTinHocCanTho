<?php
declare(strict_types=1);

/** Add shared-makeup membership without changing existing schedules or attendance. */
return static function (PDO $pdo): void {
    $columns = $pdo->query('SHOW COLUMNS FROM teaching_schedule_slots')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('is_shared_makeup', $columns, true)) {
        $pdo->exec('ALTER TABLE teaching_schedule_slots ADD COLUMN is_shared_makeup TINYINT(1) NOT NULL DEFAULT 0 AFTER is_makeup');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS teaching_schedule_makeup_students (
        slot_id INT(11) NOT NULL,
        student_id INT(11) NOT NULL,
        PRIMARY KEY (slot_id, student_id),
        INDEX idx_teaching_makeup_student (student_id, slot_id),
        CONSTRAINT fk_teaching_makeup_slot FOREIGN KEY (slot_id) REFERENCES teaching_schedule_slots(id) ON DELETE CASCADE,
        CONSTRAINT fk_teaching_makeup_student FOREIGN KEY (student_id) REFERENCES teaching_class_students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
