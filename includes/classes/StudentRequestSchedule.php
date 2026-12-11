<?php
// Read-only student timetable check. A request is not a reservation.
final class StudentRequestSchedule
{
    public const DAYS = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];

    public static function dates(string $day, string $earliest, string $start, DateTimeImmutable $now): array
    {
        if (!in_array($day, self::DAYS, true)) throw new InvalidArgumentException('Choose Monday to Saturday.');
        $today = $now->format('Y-m-d');
        if ($earliest === '') $earliest = $today;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $earliest)
            || !checkdate((int)substr($earliest,5,2),(int)substr($earliest,8,2),(int)substr($earliest,0,4))
            || $earliest < $today) throw new InvalidArgumentException('Please choose a start date from today onwards.');
        $first = new DateTimeImmutable($earliest . ' ' . $start, $now->getTimezone());
        while ($first->format('l') !== $day || $first <= $now) $first = $first->modify('+1 day');
        // Same initial monthly recurrence as administrator approval.
        $last = $first->format('Y-m-t');
        $dates = [];
        for ($date = $first; $date->format('Y-m-d') <= $last; $date = $date->modify('+7 days')) {
            $dates[] = $date->format('Y-m-d');
        }
        return $dates;
    }

    public static function check(PDO $db, $manager, int $studentId, array $days, string $earliest, string $start, int $duration, ?DateTimeImmutable $now = null): array
    {
        if (!$manager || $studentId <= 0) throw new LogicException('Student scheduling service unavailable.');
        if (!$days || array_diff($days, self::DAYS)) throw new InvalidArgumentException('Select at least one day from Monday to Saturday.');
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $start) || $duration <= 0 || $duration > 480 || $duration % 15 !== 0) {
            throw new InvalidArgumentException('Choose a valid start time and lesson duration.');
        }
        $total = (int)substr($start,0,2)*60 + (int)substr($start,3,2) + $duration;
        if ($total >= 1440) throw new InvalidArgumentException('This lesson would finish after midnight.');
        $end = sprintf('%02d:%02d', intdiv($total,60), $total%60);
        $now = $now ?? new DateTimeImmutable();
        $q = $db->prepare("SELECT l.lesson_date,l.title,l.start_time,l.end_time
            FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id
            WHERE e.student_id=? AND l.lesson_date=? AND l.status<>'CANCELLED'
            AND l.start_time<? AND l.end_time>? ORDER BY l.start_time,l.lesson_id");
        $conflicts = [];
        foreach (array_unique($days) as $day) {
            foreach (self::dates($day, $earliest, $start, $now) as $date) {
                [$ok,$why] = $manager->checkSlot($date,$start,$end);
                if (!$ok) throw new InvalidArgumentException($day . ': ' . $why);
                $q->execute([$studentId,$date,$end,$start]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $lesson) {
                    $conflicts[] = $day . ' ' . date('j M Y', strtotime($date)) . ': '
                        . ($lesson['title'] ?: 'Registered class') . ' ('
                        . substr($lesson['start_time'],0,5) . '–' . substr($lesson['end_time'],0,5) . ')';
                }
                $q->closeCursor();
            }
        }
        return $conflicts;
    }
}
