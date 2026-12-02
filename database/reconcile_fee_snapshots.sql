-- Optional one-time reconciliation. Back up the database first.
-- Existing monthly charges are authoritative; no financial records are changed.
START TRANSACTION;
UPDATE lesson_enrollments e
JOIN lessons l ON l.lesson_id=e.lesson_id
JOIN monthly_fees mf ON mf.student_id=e.student_id
 AND mf.month=LEFT(l.lesson_date,7)
 AND mf.recurrence_group=l.recurrence_group
SET e.fee_amount=mf.amount
WHERE COALESCE(l.recurrence_group,'')<>'' AND e.fee_amount<>mf.amount;
SELECT ROW_COUNT() AS updated_enrollment_snapshots;
COMMIT;
