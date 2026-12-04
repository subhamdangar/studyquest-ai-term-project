<?php
require_once(__DIR__ . '/../classes/local/mastery_math.php');
use local_studyquestai\local\mastery_math as M;
function check($ok, $label) { if (!$ok) { throw new RuntimeException($label); } }
$refs = json_decode(file_get_contents(__DIR__ . '/fixtures/mastery_references.json'), true);
foreach ($refs['cases'] as $r) {
    $p = M::posterior($r['correct'], $r['incorrect']);
    foreach (['prior_or_posterior_mean'=>'mean','variance'=>'variance','ci_lower'=>'lower','ci_upper'=>'upper'] as $key=>$ref) {
        check(abs($p[$key] - $r[$ref]) < 2e-9, "$key mismatch for " . json_encode($r));
    }
    check($p === M::posterior($r['correct'], $r['incorrect']), 'not deterministic');
}
check(M::posterior(0,0)['mastery'] === null, 'Prior is not demonstrated mastery');
check(M::percent(null) === 'Not assessed' && M::percent(5/12) === '41.67%', 'format');
$last = 1;
foreach ([1,9,99] as $n) { $p=M::posterior($n,$n); check($p['ci_width'] < $last, 'uncertainty'); $last=$p['ci_width']; }
foreach ([[-1,0],[0,-1],[1.5,0],['1',0],[INF,0],[10000001,0]] as $v) {
    try { M::posterior(...$v); throw new RuntimeException('accepted invalid count'); } catch (InvalidArgumentException $e) {}
}
echo 'PASS: 13 independent SciPy references, variance, deterministic results, unknown state, uncertainty, formatting and invalid inputs' . PHP_EOL;
