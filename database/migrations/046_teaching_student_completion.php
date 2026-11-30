<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $columns = $pdo->query('SHOW COLUMNS FROM teaching_class_students')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('completed_on', $columns, true)) {
        $pdo->exec('ALTER TABLE teaching_class_students ADD COLUMN completed_on DATE NULL DEFAULT NULL');
    }
};
