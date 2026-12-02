-- Read-only: review existing charges below today's course minimum.
SELECT mf.fee_id,mf.student_id,mf.month,mf.recurrence_group,mf.amount,mf.status,MAX(c.minimum_fee) AS minimum_fee
FROM monthly_fees mf JOIN lessons l ON l.recurrence_group=mf.recurrence_group AND LEFT(l.lesson_date,7)=mf.month
JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id AND e.student_id=mf.student_id
JOIN courses c ON c.course_id=l.course_id
GROUP BY mf.fee_id,mf.student_id,mf.month,mf.recurrence_group,mf.amount,mf.status
HAVING mf.amount<MAX(c.minimum_fee);
