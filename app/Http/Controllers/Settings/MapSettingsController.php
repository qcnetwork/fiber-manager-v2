<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\MapLayers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class MapSettingsController extends Controller
{
    /**
     * Show the map defaults: which layers are ticked when the map opens.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/MapDefaults', [
            'layers' => $request->user()->mapLayers(),
            'defaults' => MapLayers::DEFAULTS,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = ['base' => ['required', Rule::in(MapLayers::BASES)], 'monitoring' => ['required', 'array']];
        foreach (MapLayers::toggles() as $key) {
            $rules[$key] = ['required', 'boolean'];
        }
        foreach (MapLayers::monitoringToggles() as $key) {
            $rules["monitoring.$key"] = ['required', 'boolean'];
        }
        $data = $request->validate($rules);

        $ticks = fn (array $values) => array_map(fn ($v) => is_string($v) ? $v : (bool) $v, $values);
        $user = $request->user();
        $user->preferences = [
            ...($user->preferences ?? []),
            'map_layers' => MapLayers::resolve([...$ticks(collect($data)->except('monitoring')->all()), 'monitoring' => $ticks($data['monitoring'])]),
        ];
        $user->save();

        return back();
    }
}
