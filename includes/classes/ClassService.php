<?php
// Shared atomic class creation. Caller owns the transaction.
final class ClassService
{
    public static function create(PDO $db, $manager, array $dates, array $lesson, int $courseId, array $students): array
    {
        if (!$db->inTransaction()) throw new LogicException('Class creation requires a transaction.');
        $group = $lesson['recurrence_group'] ?? bin2hex(random_bytes(8));
        $lesson['recurrence_group'] = $group;
        $teacher = $lesson['teacher_id'] ?? null;
        $ids = array_map('intval', array_keys($students));
        if ($teacher !== null) $ids[] = (int)$teacher;
        $ids = array_unique($ids);
        sort($ids, SORT_NUMERIC);
        // Serialize competing class creations for the same participants.
        $lock = $db->prepare('SELECT user_id FROM users WHERE user_id=? FOR UPDATE');
        foreach ($ids as $id) {
            $lock->execute([$id]);
            if (!$lock->fetchColumn()) throw new RuntimeException('A class participant no longer exists.');
            $lock->closeCursor();
        }
        $teacherCheck = $db->prepare("SELECT lesson_id FROM lessons WHERE teacher_id=? AND lesson_date=? AND start_time < ? AND end_time > ? AND status <> 'CANCELLED' LIMIT 1 FOR UPDATE");
        $studentCheck = $db->prepare("SELECT l.lesson_id FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id WHERE e.student_id=? AND l.lesson_date=? AND l.start_time < ? AND l.end_time > ? AND l.status <> 'CANCELLED' LIMIT 1 FOR UPDATE");
        $link = $db->prepare('UPDATE lessons SET course_id=? WHERE lesson_id=?');
        $roster = $db->prepare('INSERT INTO course_students (course_id, student_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE student_id=VALUES(student_id)');
        $monthly = $db->prepare("INSERT INTO monthly_fees (student_id, month, recurrence_group, amount, status) VALUES (?, ?, ?, ?, 'UNPAID') ON DUPLICATE KEY UPDATE fee_id=fee_id");
        $created = [];
        foreach (array_unique($dates) as $date) {
            [$ok, $error] = $manager->checkSlot($date, $lesson['start_time'], $lesson['end_time']);
            if (!$ok) throw new RuntimeException($error);
            $slot = [$date, $lesson['end_time'], $lesson['start_time']];
            if ($teacher !== null) {
                $teacherCheck->execute(array_merge([$teacher], $slot));
                $conflict = $teacherCheck->fetchColumn();
                $teacherCheck->closeCursor();
                if ($conflict) throw new RuntimeException('Teacher already has a class on ' . $date . ' during this time.');
            }
            foreach ($students as $sid => $fee) {
                $studentCheck->execute(array_merge([$sid], $slot));
                $conflict = $studentCheck->fetchColumn();
                $studentCheck->closeCursor();
                if ($conflict) throw new RuntimeException('Student #' . $sid . ' already has a class on ' . $date . ' during this time.');
            }
            $lesson['lesson_date'] = $date;
            $id = $manager->createLesson($lesson);
            $link->execute([$courseId, $id]);
            foreach ($students as $sid => $fee) {
                $manager->addEnrollment($id, $sid, $fee);
                $roster->execute([$courseId, $sid]);
                $monthly->execute([$sid, substr($date,0,7), $group, $fee]);
            }
            $created[] = $id;
        }
        return $created;
    }
}
