<?php
// Shared atomic class creation. Caller owns the transaction.
class ClassConflictException extends RuntimeException {}

final class ClassService
{
    // Weekly teaching hours are a preference for admin scheduling; real overlaps
    // and operating hours are always enforced. Strict consumers can opt in.
    public static function assertAvailable(PDO $db, $manager, string $date, string $start, string $end, ?int $teacher, array $students, array $exclude = [], bool $enforceWeeklyAvailability = false): void
    {
        if (!$db->inTransaction()) throw new LogicException('Availability checks require a transaction.');
        [$ok, $error] = $manager->checkSlot($date, $start, $end);
        if (!$ok) throw new ClassConflictException($error);
        $ids = array_map('intval', $students);
        if ($teacher !== null) $ids[] = $teacher;
        $ids = array_unique($ids);
        sort($ids, SORT_NUMERIC);
        $lock = $db->prepare('SELECT user_id FROM users WHERE user_id=? FOR UPDATE');
        foreach ($ids as $id) {
            $lock->execute([$id]);
            if (!$lock->fetchColumn()) throw new ClassConflictException('A class participant no longer exists.');
            $lock->closeCursor();
        }
        if ($teacher !== null && $enforceWeeklyAvailability) {
            $availability = $manager->getTeacherAvailability($teacher);
            if ($availability !== []) {
                $covered = false;
                $dow = (int)date('N', strtotime($date));
                foreach ($availability as $slot) {
                    if ((int)($slot['dow'] ?? 0) === $dow
                        && substr((string)($slot['start'] ?? ''),0,5) <= substr($start,0,5)
                        && substr((string)($slot['end'] ?? ''),0,5) >= substr($end,0,5)) {
                        $covered = true;
                        break;
                    }
                }
                if (!$covered) throw new ClassConflictException('Teacher is not available on ' . $date . ' during this time.');
            }
        }
        $excluded = array_values(array_unique(array_map('intval', $exclude)));
        $suffix = $excluded ? ' AND l.lesson_id NOT IN (' . implode(',', array_fill(0,count($excluded),'?')) . ')' : '';
        $where = " AND l.lesson_date=? AND l.start_time < ? AND l.end_time > ? AND l.status <> 'CANCELLED'";
        $params = array_merge([$date,$end,$start],$excluded);
        $teacherCheck = $db->prepare('SELECT l.lesson_id FROM lessons l WHERE l.teacher_id=?' . $where . $suffix . ' LIMIT 1 FOR UPDATE');
        $studentCheck = $db->prepare('SELECT l.lesson_id FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id WHERE e.student_id=?' . $where . $suffix . ' LIMIT 1 FOR UPDATE');
        if ($teacher !== null) {
            $teacherCheck->execute(array_merge([$teacher],$params));
            $conflict = $teacherCheck->fetchColumn();
            $teacherCheck->closeCursor();
            if ($conflict) throw new ClassConflictException('Teacher already has a class on ' . $date . ' during this time.');
        }
        foreach ($students as $sid) {
            $studentCheck->execute(array_merge([(int)$sid],$params));
            $conflict = $studentCheck->fetchColumn();
            $studentCheck->closeCursor();
            if ($conflict) throw new ClassConflictException('Student #' . $sid . ' already has a class on ' . $date . ' during this time.');
        }
    }

    // Serialize new course references against permanent deletion/deactivation.
    public static function lockActiveCourse(PDO $db, int $courseId): array
    {
        if (!$db->inTransaction()) throw new LogicException('Course locking requires a transaction.');
        $course = $db->prepare('SELECT course_name, is_active FROM courses WHERE course_id=? FOR UPDATE');
        $course->execute([$courseId]);
        $row = $course->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['is_active'] !== 1) throw new ClassConflictException('Choose an active configured course.');
        return $row;
    }

    public static function create(PDO $db, $manager, array $dates, array $lesson, int $courseId, array $students, bool $enforceWeeklyAvailability = false): array
    {
        if (!$db->inTransaction()) throw new LogicException('Class creation requires a transaction.');
        $group = $lesson['recurrence_group'] ?? bin2hex(random_bytes(8));
        $lesson['recurrence_group'] = $group;
        $teacher = $lesson['teacher_id'] ?? null;
        $link = $db->prepare('UPDATE lessons SET course_id=? WHERE lesson_id=?');
        $roster = $db->prepare('INSERT INTO course_students (course_id, student_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE student_id=VALUES(student_id)');
        $monthly = $db->prepare("INSERT INTO monthly_fees (student_id, month, recurrence_group, amount, status) VALUES (?, ?, ?, ?, 'UNPAID') ON DUPLICATE KEY UPDATE fee_id=fee_id");
        $created = [];
        foreach (array_unique($dates) as $date) {
            self::assertAvailable($db, $manager, $date, $lesson['start_time'], $lesson['end_time'], $teacher, array_keys($students), [], $enforceWeeklyAvailability);
            if (!$created) {
                $course = self::lockActiveCourse($db, $courseId);
                $lesson['title'] = (string)$course['course_name'];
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
