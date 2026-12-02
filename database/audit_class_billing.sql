-- Read-only diagnostics. Run in the installed PSM database, not a fresh dump.
-- No rows are inserted, updated or deleted. Review results before migration.
-- One class charge per student/month/recurrence group is the current policy.
-- 1. Legacy lessons without a recurrence identity.
SELECT l.lesson_id,l.lesson_date,l.title,l.course_id,l.teacher_id,
       e.student_id,e.fee_amount,e.payment_status
FROM lessons l LEFT JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id
WHERE COALESCE(l.recurrence_group,'')=''
ORDER BY l.lesson_date,l.lesson_id,e.student_id;

-- 2. Ambiguous legacy charges: more than one ungrouped lesson for a student/month.
-- Do not assume these are separate classes or divide paid amounts automatically.
SELECT e.student_id,LEFT(l.lesson_date,7) AS month,COUNT(DISTINCT l.lesson_id) AS lesson_count,
       GROUP_CONCAT(DISTINCT l.lesson_id ORDER BY l.lesson_id) AS lesson_ids
FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id
WHERE COALESCE(l.recurrence_group,'')=''
GROUP BY e.student_id,LEFT(l.lesson_date,7)
HAVING COUNT(DISTINCT l.lesson_id)>1;

-- 3. Grouped fee inconsistencies, including possible intentional fee overrides.
-- A missing monthly row can be intentional after Copy Classes.
SELECT e.student_id,LEFT(l.lesson_date,7) AS month,l.recurrence_group,
       COUNT(*) AS occurrences,MIN(e.fee_amount) AS lowest_fee,MAX(e.fee_amount) AS highest_fee,
       mf.fee_id,mf.amount AS billed_amount,mf.status
FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id
LEFT JOIN monthly_fees mf ON mf.student_id=e.student_id AND mf.month=LEFT(l.lesson_date,7)
AND mf.recurrence_group=l.recurrence_group
WHERE COALESCE(l.recurrence_group,'')<>''
GROUP BY e.student_id,LEFT(l.lesson_date,7),l.recurrence_group,mf.fee_id,mf.amount,mf.status
HAVING mf.fee_id IS NULL OR MIN(e.fee_amount)<>MAX(e.fee_amount) OR mf.amount<>MAX(e.fee_amount);

-- 4. Monthly charges without an associated enrollment.
SELECT mf.fee_id,mf.student_id,mf.month,mf.recurrence_group,mf.amount,mf.status,
       CASE WHEN COALESCE(mf.proof_path,'')='' THEN 0 ELSE 1 END AS has_proof
FROM monthly_fees mf
WHERE NOT EXISTS (
 SELECT 1 FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id
 WHERE e.student_id=mf.student_id AND LEFT(l.lesson_date,7)=mf.month
 AND COALESCE(l.recurrence_group,'')=COALESCE(mf.recurrence_group,'')
);
