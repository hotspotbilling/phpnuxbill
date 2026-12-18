<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 *  Builds the data for the dashboard bar charts (server-rendered markup,
 *  styled after the Shipbits/Xevrion bar-chart reference): a 190px plot,
 *  nice-number ticks, per-point fraction/height/stagger for the CSS
 *  grow animation, and formatted tick/tooltip labels.
 **/

class NuxChart
{
    const PLOT_H = 190;

    /**
     * @param array    $points         [['label'=>string,'value'=>number], ...]
     * @param callable $format         tick label formatter (also default tooltip)
     * @param callable|null $tooltipFormat  tooltip formatter (defaults to $format)
     * @param float    $minStep        minimum tick step (1 for integer counts)
     */
    public static function build(array $points, callable $format, $tooltipFormat = null, $minStep = 0)
    {
        if ($tooltipFormat === null) {
            $tooltipFormat = $format;
        }

        $values = [];
        $total = 0.0;
        foreach ($points as $p) {
            $v = isset($p['value']) && is_numeric($p['value']) ? (float) $p['value'] : 0.0;
            $values[] = $v;
            $total += $v;
        }
        $maxVal = $values ? max($values) : 0;

        if ($maxVal <= 0) {
            $built = [];
            foreach ($points as $i => $p) {
                $built[] = [
                    'label' => (string) $p['label'],
                    'value' => $values[$i],
                    'frac' => 0,
                    'height' => 0,
                    'delay' => round($i * 0.04, 2),
                    'tooltip' => $tooltipFormat(0),
                ];
            }
            return [
                'points' => $built,
                'ticks' => [
                    ['value' => 0, 'label' => $format(0), 'pos' => 0, 'top' => 100],
                    ['value' => 1, 'label' => $format(1), 'pos' => 100, 'top' => 0],
                ],
                'max' => 1,
                'total' => 0,
                'empty' => true,
            ];
        }

        // Nice-number ticks: 4 intervals, step snapped to 1/2/5 x 10^n.
        $rawStep = max($maxVal / 4, (float) $minStep);
        $mag = pow(10, floor(log10($rawStep)));
        $norm = $rawStep / $mag;
        $nice = $norm <= 1 ? 1 : ($norm <= 2 ? 2 : ($norm <= 5 ? 5 : 10));
        $step = $nice * $mag;
        $scaleMax = $step * 4;

        $ticks = [];
        for ($i = 0; $i <= 4; $i++) {
            $tv = $step * $i;
            $pos = $scaleMax > 0 ? round($tv / $scaleMax * 100, 2) : 0;
            $ticks[] = [
                'value' => $tv,
                'label' => $format($tv),
                'pos' => $pos,
                'top' => round(100 - $pos, 2),
            ];
        }

        $built = [];
        foreach ($points as $i => $p) {
            $frac = $scaleMax > 0 ? $values[$i] / $scaleMax : 0;
            $built[] = [
                'label' => (string) $p['label'],
                'value' => $values[$i],
                'frac' => round($frac, 4),
                'height' => round($frac * self::PLOT_H, 1),
                'delay' => round($i * 0.04, 2),
                'tooltip' => $tooltipFormat($values[$i]),
            ];
        }

        return [
            'points' => $built,
            'ticks' => $ticks,
            'max' => $scaleMax,
            'total' => $total,
            'empty' => false,
        ];
    }
}
