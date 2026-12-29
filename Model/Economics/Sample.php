<?php
declare(strict_types=1);

namespace KramKit\AbandonedCartRecovery\Model\Economics;

class Sample
{
    private int $count = 0;
    private int $missing = 0;
    private float $mean = 0.0;
    private float $sumSquaredDifferences = 0.0;

    public function add(?float $contribution): void
    {
        if ($contribution === null) {
            ++$this->missing;
            return;
        }
        ++$this->count;
        $difference = $contribution - $this->mean;
        $this->mean += $difference / $this->count;
        $this->sumSquaredDifferences += $difference * ($contribution - $this->mean);
    }

    public function compare(self $baseline, float $target): array
    {
        if ($this->missing || $baseline->missing) {
            return ['state' => 'cost'];
        }
        if ($this->count < 30 || $baseline->count < 30) {
            return ['state' => 'sample'];
        }
        if ($target <= 0) {
            return ['state' => 'target'];
        }
        $a = $this->sumSquaredDifferences / ($this->count - 1) / $this->count;
        $b = $baseline->sumSquaredDifferences / ($baseline->count - 1) / $baseline->count;
        if ($a + $b <= 0) {
            return ['state' => 'variation'];
        }
        $error = sqrt($a + $b);
        $df = ($a + $b) ** 2 / ($a ** 2 / ($this->count - 1) + $b ** 2 / ($baseline->count - 1));
        // Two-term expansion of the two-sided 95% Student t critical value (df >= 29).
        $critical = 1.959964 + 2.372272 / $df + 2.8225 / ($df ** 2);
        $detectable = ($critical + 0.841621) * $error;
        if ($detectable > $target) {
            return ['state' => 'power', 'detectable' => $detectable];
        }
        $difference = $this->mean - $baseline->mean;
        return ['state' => 'ready', 'difference' => $difference, 'lower' => $difference - $critical * $error,
            'upper' => $difference + $critical * $error, 'detectable' => $detectable];
    }
}
