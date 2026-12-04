<?php
/** Deterministic Beta-Bernoulli estimator. No Moodle or network dependencies. */
namespace local_studyquestai\local;

final class mastery_math {
    public const MODEL = 'beta_bernoulli_v1';
    public const POLICY = 'first_exposure_v1';

    public static function posterior($correct, $incorrect, array $thresholds = [5, 10, 20]): array {
        foreach ([$correct, $incorrect] as $n) {
            if (!is_int($n) || $n < 0 || $n > 10000000) {
                throw new \InvalidArgumentException('Observation counts must be integers in [0,10000000].');
            }
        }
        if (count($thresholds) !== 3 || $thresholds[0] < 2 || $thresholds[1] <= $thresholds[0]
                || $thresholds[2] <= $thresholds[1]) {
            throw new \InvalidArgumentException('Evidence thresholds must be increasing.');
        }
        $n = $correct + $incorrect;
        $a = 1 + $correct; $b = 1 + $incorrect; $sum = $a + $b;
        $mean = $a / $sum;
        $variance = ($a / $sum) * ($b / $sum) / ($sum + 1);
        $lo = self::quantile(0.025, $a, $b); $hi = self::quantile(0.975, $a, $b);
        $status = $n === 0 ? 'not_assessed' : ($n < $thresholds[0] ? 'limited' :
            ($n < $thresholds[1] ? 'developing' : ($n < $thresholds[2] ? 'moderate' : 'greater')));
        return ['correct' => $correct, 'incorrect' => $incorrect, 'observations' => $n,
            'prior_alpha' => 1, 'prior_beta' => 1, 'alpha' => $a, 'beta' => $b,
            'prior_or_posterior_mean' => $mean, 'mastery' => $n ? $mean : null,
            'raw_accuracy' => $n ? $correct / $n : null, 'variance' => $variance, 'sd' => sqrt($variance),
            'ci_lower' => $lo, 'ci_upper' => $hi, 'ci_width' => $hi - $lo, 'evidence_status' => $status];
    }

    public static function percent(?float $value): string {
        return $value === null ? 'Not assessed' : number_format($value * 100, 2) . '%';
    }

    /** Lanczos log-gamma (g=7); arguments here are positive integral posterior parameters. */
    private static function loggamma(float $z): float {
        $p = [676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059,
            12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7];
        $z--; $x = 0.99999999999980993;
        foreach ($p as $i => $v) { $x += $v / ($z + $i + 1); }
        $t = $z + 7.5;
        return 0.9189385332046727 + ($z + 0.5) * log($t) - $t + log($x);
    }

    /** Incomplete beta continued fraction evaluated by modified Lentz iteration. */
    private static function fraction(float $a, float $b, float $x): float {
        $tiny = 1e-300;
        $c = 1.0; $d = 1 - ($a + $b) * $x / ($a + 1);
        if (abs($d) < $tiny) { $d = $tiny; }
        $d = 1 / $d; $h = $d;
        for ($m = 1; $m <= 10000; $m++) {
            $m2 = 2 * $m;
            foreach ([$m * ($b - $m) * $x / (($a + $m2 - 1) * ($a + $m2)),
                -($a + $m) * ($a + $b + $m) * $x / (($a + $m2) * ($a + $m2 + 1))] as $aa) {
                $d = 1 + $aa * $d; if (abs($d) < $tiny) { $d = $tiny; }
                $c = 1 + $aa / $c; if (abs($c) < $tiny) { $c = $tiny; }
                $d = 1 / $d; $delta = $d * $c; $h *= $delta;
            }
            if (abs($delta - 1) < 3e-14) { return $h; }
        }
        throw new \RuntimeException('Incomplete beta did not converge.');
    }

    public static function cdf(float $x, float $a, float $b): float {
        if (!is_finite($x) || !is_finite($a) || !is_finite($b) || $a < 1 || $b < 1 || $x < 0 || $x > 1) {
            throw new \InvalidArgumentException('Invalid beta arguments.');
        }
        if ($x === 0.0 || $x === 1.0) { return $x; }
        if ($a === 1.0) { return -expm1($b * log1p(-$x)); }
        if ($b === 1.0) { return exp($a * log($x)); }
        $bt = exp(self::loggamma($a + $b) - self::loggamma($a) - self::loggamma($b)
            + $a * log($x) + $b * log1p(-$x));
        $v = $x < ($a + 1) / ($a + $b + 2) ? $bt * self::fraction($a, $b, $x) / $a :
            1 - $bt * self::fraction($b, $a, 1 - $x) / $b;
        return max(0.0, min(1.0, $v));
    }

    public static function quantile(float $p, float $a, float $b): float {
        if (!is_finite($p) || $p < 0 || $p > 1 || !is_finite($a) || !is_finite($b) || $a < 1 || $b < 1) {
            throw new \InvalidArgumentException('Invalid beta quantile arguments.');
        }
        if ($p === 0.0 || $p === 1.0) { return $p; }
        if ($a === 1.0) { return -expm1(log1p(-$p) / $b); }
        if ($b === 1.0) { return exp(log($p) / $a); }
        $lo = 0.0; $hi = 1.0;
        for ($i = 0; $i < 60; $i++) {
            $mid = ($lo + $hi) / 2;
            if (self::cdf($mid, $a, $b) < $p) { $lo = $mid; } else { $hi = $mid; }
        }
        return ($lo + $hi) / 2;
    }
}
