<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Analytics\Tracker;
use App\Http\Controllers\Controller;
use App\Http\Middleware\TrackAppRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Screen views and taps sent by the app (POST /api/v1/analytics/events), a few at a time.
 * Bounded: throttle "app-analytics" (per IP and per install), at most 20 events stored per
 * request in one INSERT, and names must look like a screen or button name.
 */
class AppAnalyticsController extends Controller
{
    public const MAX_STORED = 20;

    /** Screen and tap names the app sends: widget names and short labels ("Tab: Services", "Home"). */
    private const NAME = '/^[\pL\pN][\pL\pN _:.\/&\'()-]{0,79}$/u';

    public function store(Request $request, Tracker $tracker): Response
    {
        // The app sends up to 50 queued views after being offline; more than 20 are accepted but not stored.
        $data = $request->validate([
            'events' => ['required', 'array', 'max:50'],
            'events.*.type' => ['required', 'in:screen,tap'],
            'events.*.name' => ['required', 'string', 'max:120'],
            'events.*.seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
        ]);
        if (! $tracker->enabled()) {
            return response()->noContent();
        }
        $ctx = TrackAppRequest::context($request, $tracker);
        $rows = [];
        foreach (array_slice($data['events'], 0, self::MAX_STORED) as $e) {
            $name = trim(strip_tags($e['name']));
            if (! preg_match(self::NAME, $name)) {
                continue;
            }
            $rows[] = $ctx + ['type' => $e['type'] === 'screen' ? 'app_screen' : 'app_tap', 'label' => $name, 'value' => $e['seconds'] ?? null];
        }
        $tracker->recordMany('app', $rows);

        return response()->noContent();
    }
}
