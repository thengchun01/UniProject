<?php
// Same grade boundaries as the rhythm judge. Mini-game grades use accuracy.
function studio_game_grade($value): string {
    if ($value===null || !is_numeric($value)) return '—';
    $n=max(0,min(100,(int)round((float)$value)));
    foreach ([95=>'A+',90=>'A',85=>'A-',80=>'B+',75=>'B',70=>'B-',65=>'C+',60=>'C',55=>'C-',50=>'D+',45=>'D',40=>'D-',0=>'F'] as $min=>$grade) {
        if ($n >= $min) return $grade;
    }
    return '—';
}
function studio_game_difficulty($value): ?string {
    return is_string($value) && in_array($value,['easy','medium','hard'],true) ? $value : null;
}
