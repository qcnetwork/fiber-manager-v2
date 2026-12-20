<?php

namespace App\Support;

/**
 * Which layers the network map starts with: the ticks in the layer menu (top right) when the map opens.
 * The map has two modes, each with its own ticks: Infrastruktur (the network itself) and Monitoring
 * (running tickets over a faded network). Each user sets their own in Pengaturan → Peta; anything not set
 * falls back to these defaults.
 */
final class MapLayers
{
    public const BASES = ['peta', 'satelit'];

    /** @var array<string, bool|string|array<string, bool>> */
    public const DEFAULTS = [
        'base' => 'peta',
        'cables' => true,
        'pops' => true,
        'odcs' => true,
        'odps' => true,
        'joints' => true,
        'links' => false,
        'customers' => false,
        'cluster' => true,
        // Monitoring mode: the network stays as a faded backdrop; joints and guide lines are never shown there.
        'monitoring' => [
            'tickets' => true,
            'onus' => true,
            'onus_old' => false,
            'cables' => true,
            'pops' => true,
            'odcs' => false,
            'odps' => true,
            'customers' => false,
        ],
    ];

    /** Keys holding a tick (true/false), in the main list and under `monitoring.`. */
    public static function toggles(): array
    {
        return array_keys(array_filter(self::DEFAULTS, 'is_bool'));
    }

    public static function monitoringToggles(): array
    {
        return array_keys(self::DEFAULTS['monitoring']);
    }

    /**
     * Saved preferences merged over the defaults; unknown keys and wrong types are ignored.
     *
     * @param  array<string, mixed>|null  $saved
     * @return array<string, bool|string|array<string, bool>>
     */
    public static function resolve(?array $saved): array
    {
        $layers = self::DEFAULTS;

        foreach ($saved ?? [] as $key => $value) {
            if ($key === 'base') {
                if (in_array($value, self::BASES, true)) {
                    $layers['base'] = $value;
                }
            } elseif ($key === 'monitoring') {
                foreach (is_array($value) ? $value : [] as $layer => $on) {
                    if (array_key_exists($layer, $layers['monitoring']) && is_bool($on)) {
                        $layers['monitoring'][$layer] = $on;
                    }
                }
            } elseif (in_array($key, self::toggles(), true) && is_bool($value)) {
                $layers[$key] = $value;
            }
        }

        return $layers;
    }
}
