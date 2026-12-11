<?php
require_once __DIR__ . '/../includes/classes/StudentRequestSchedule.php';
$now = new DateTimeImmutable('2026-12-11 14:00:00', new DateTimeZone('Asia/Kuala_Lumpur'));
$cases = [
    ['Friday','2026-12-11','15:00',['2026-12-11','2026-12-18','2026-12-25']],
    ['Friday','2026-12-11','13:00',['2026-12-18','2026-12-25']],
    ['Monday','2026-12-30','15:00',['2027-01-04','2027-01-11','2027-01-18','2027-01-25']],
    ['Thursday','2026-12-31','15:00',['2026-12-31']],
    ['Saturday','','15:00',['2026-12-12','2026-12-19','2026-12-26']],
];
foreach ($cases as [$day,$earliest,$start,$expected]) {
    if (StudentRequestSchedule::dates($day,$earliest,$start,$now) !== $expected) throw new RuntimeException("Unexpected recurrence: $day $earliest $start");
}
foreach (['2026-12-10','2027-02-30'] as $invalid) {
    try { StudentRequestSchedule::dates('Monday',$invalid,'15:00',$now); }
    catch (InvalidArgumentException $e) { continue; }
    throw new RuntimeException("Accepted invalid date $invalid");
}
echo "7 recurrence checks passed.\n";
