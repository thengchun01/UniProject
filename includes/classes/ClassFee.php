<?php
final class ClassFee
{
    public static function minimum(PDO $db, string $month, string $group): float
    {
        $q=$db->prepare("SELECT COALESCE(MAX(c.minimum_fee),0) FROM lessons l JOIN courses c ON c.course_id=l.course_id
            WHERE LEFT(l.lesson_date,7)=? AND COALESCE(l.recurrence_group,'')=?");
        $q->execute([$month,$group]);
        return (float)$q->fetchColumn();
    }

    public static function save(PDO $db, int $student, string $month, string $group, float $amount): void
    {
        if (!$db->inTransaction()) throw new LogicException('Fee writes require a transaction.');
        $amount = round($amount,2);
        $minimum=self::minimum($db,$month,$group);
        if ($amount<$minimum) throw new DomainException('The minimum monthly fee is RM '.number_format($minimum,2).'.');

        $q = $db->prepare("INSERT INTO monthly_fees (student_id,month,recurrence_group,amount,status)
            VALUES (?,?,?,?,'UNPAID') ON DUPLICATE KEY UPDATE amount=VALUES(amount)");
        $q->execute([$student,$month,$group,$amount]);
        $q = $db->prepare("UPDATE lesson_enrollments e JOIN lessons l ON l.lesson_id=e.lesson_id
            SET e.fee_amount=? WHERE e.student_id=? AND LEFT(l.lesson_date,7)=? AND COALESCE(l.recurrence_group,'')=?");
        $q->execute([$amount,$student,$month,$group]);
    }

    public static function existing(PDO $db, int $student, string $month, string $group): ?float
    {
        $q=$db->prepare("SELECT amount FROM monthly_fees WHERE student_id=? AND month=? AND COALESCE(recurrence_group,'')=? LIMIT 1");
        $q->execute([$student,$month,$group]);
        $value=$q->fetchColumn();
        return $value===false ? null : (float)$value;
    }
}
