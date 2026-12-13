<?php

namespace Jvelletti\JvAdvent\ViewHelper;

use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

class PointsDistributionViewHelper extends AbstractViewHelper
{
    public function initializeArguments(): void
    {
        $this->registerArgument('winners', 'mixed', 'Iterable collection of winners', true);
    }

    public function render(): array
    {
        $counts = [];
        $total = 0;
        foreach ($this->arguments['winners'] as $winner) {
            $points = (int)(is_array($winner) ? $winner['points'] : $winner->getPoints());
            $counts[$points] = ($counts[$points] ?? 0) + 1;
            ++$total;
        }

        if ($total === 0) {
            return ['total' => 0, 'groups' => [], 'gradient' => ''];
        }

        ksort($counts, SORT_NUMERIC);
        $minPoints = array_key_first($counts);
        $maxPoints = array_key_last($counts);
        $groups = [];
        $stops = [];
        $processed = 0;
        foreach ($counts as $points => $count) {
            $hue = $minPoints === $maxPoints
                ? 120
                : 120 * ($points - $minPoints) / ($maxPoints - $minPoints);
            $color = 'hsl(' . number_format($hue, 2, '.', '') . ', 75%, 45%)';
            $start = number_format(100 * $processed / $total, 8, '.', '');
            $processed += $count;
            $end = number_format(100 * $processed / $total, 8, '.', '');
            $stops[] = $color . ' ' . $start . '% ' . $end . '%';
            $groups[] = [
                'points' => $points,
                'count' => $count,
                'percentage' => 100 * $count / $total,
                'color' => $color,
            ];
        }

        return [
            'total' => $total,
            'groups' => $groups,
            'gradient' => 'conic-gradient(' . implode(', ', $stops) . ')',
        ];
    }
}
