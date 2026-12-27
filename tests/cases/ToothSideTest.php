<?php // tests/cases/ToothSideTest.php — a tooth's name says the same side as its quadrant
require_once __DIR__ . '/../../classes/DentalChart.php';

$tsChart = new DentalChart();
foreach ([false, true] as $tsChild) {
    foreach ($tsChart->getToothList($tsChild) as $tsTooth) {
        $tsQuadrant = $tsChart->getQuadrant($tsTooth);
        $tsName = $tsChart->getToothName($tsTooth);
        $tsSide = ($tsQuadrant[0] === 'U' ? 'سەرەوەی ' : 'خوارەوەی ') . ($tsQuadrant[1] === 'R' ? 'ڕاست' : 'چەپ');
        $t->assertTrue(str_ends_with($tsName, $tsSide), "tooth $tsTooth ($tsQuadrant) is named «{$tsName}»");
    }
}
