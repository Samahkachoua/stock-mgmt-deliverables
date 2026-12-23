<?php

namespace App\Support\Lists;

/**
 * The status tabs above a list's table (x-status-tabs): "All" first, then one
 * tab per status in workflow order, each with its count when known. A list
 * with a single status has nothing to choose: no tabs.
 * The chosen tab is the list's `status` property, kept in the session with
 * its other filters (CLAUDE.md "List state"), never in the URL.
 */
final class StatusTabs
{
    /** Fewest statuses for tabs. */
    public const MIN = 2;

    /**
     * @param  array<string, string>  $labels  code => label, in workflow order
     */
    public static function wanted(array $labels): bool
    {
        return count($labels) >= self::MIN;
    }

    /**
     * @param  array<string, string>  $labels  code => label, in workflow order
     * @param  array<string, string>  $tones  code => status token (config('ui.statuses') key)
     * @param  array<string, int>|null  $counts  code => records matching the other filters; null while unknown
     * @param  array<string, string>  $icons  code => icon, where the tone's own icon doesn't fit
     * @return list<array{key: string, label: string, count: int|null, tone: string, icon?: string}>
     */
    public static function make(array $labels, array $tones, ?array $counts, string $allLabel, array $icons = []): array
    {
        $tabs = [['key' => '', 'label' => $allLabel, 'count' => $counts === null ? null : array_sum($counts), 'tone' => 'all']];

        foreach ($labels as $code => $label) {
            $tabs[] = [
                'key' => (string) $code,
                'label' => $label,
                'count' => $counts === null ? null : ($counts[$code] ?? 0),
                'tone' => $tones[$code] ?? 'cancelled',
                ...(isset($icons[$code]) ? ['icon' => $icons[$code]] : []),
            ];
        }

        return $tabs;
    }
}
