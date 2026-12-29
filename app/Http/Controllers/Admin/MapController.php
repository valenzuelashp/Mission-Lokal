<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Concern;
use App\Support\MapHelpers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class MapController extends Controller
{
    public function index(Request $request): Response
    {
        $barangayId = $request->user()->barangay_id;
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'severity' => ['nullable', 'in:low,medium,high,critical'],
            'status' => ['nullable', 'string', 'max:30'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $limit = (int) ($validated['limit'] ?? 500);

        $pinQuery = Concern::query()
            ->where('barangay_id', $barangayId)
            ->whereNotNull('location')
            ->when(isset($validated['from']), fn ($q) => $q->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn ($q) => $q->whereDate('created_at', '<=', $validated['to']))
            ->when(isset($validated['severity']), fn ($q) => $q->where('severity', $validated['severity']))
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']));

        $typeIconSql = MapHelpers::typeIconSqlExpression();
        $aggregateRows = (clone $pinQuery)
            ->selectRaw("CASE WHEN severity IN ('low', 'medium', 'high', 'critical') THEN severity ELSE 'medium' END AS map_severity")
            ->selectRaw("CASE WHEN status = 'active' THEN 'active' WHEN status IN ('resolved', 'closed') THEN 'resolved' ELSE 'pending' END AS map_status")
            ->selectRaw("{$typeIconSql} AS map_type, COUNT(*) AS pin_count")
            ->groupBy('map_severity', 'map_status')
            ->groupByRaw($typeIconSql)
            ->get();
        $counts = [
            'sev_all' => 0,
            'sev_critical' => 0,
            'sev_high' => 0,
            'sev_medium' => 0,
            'sev_low' => 0,
            'status_all' => 0,
            'status_active' => 0,
            'status_pending' => 0,
            'status_resolved' => 0,
            'type_all' => 0,
            'type_fire' => 0,
            'type_flood' => 0,
            'type_drainage' => 0,
            'type_waste' => 0,
            'type_noise' => 0,
            'type_light' => 0,
        ];
        foreach ($aggregateRows as $row) {
            $count = (int) $row->pin_count;
            $counts['sev_all'] += $count;
            $counts['sev_'.$row->map_severity] += $count;
            $counts['status_all'] += $count;
            $counts['status_'.$row->map_status] += $count;
            $counts['type_all'] += $count;
            $counts['type_'.$row->map_type] += $count;
        }

        $activeMissions = DB::table('missions')
            ->select('concern_id', DB::raw('MIN(id) as id'))
            ->where('barangay_id', $barangayId)
            ->whereIn('status', ['assigned', 'acknowledged', 'in_progress'])
            ->groupBy('concern_id');

        $pins = (clone $pinQuery)->with(['media'])
            ->leftJoinSub($activeMissions, 'active_missions', function ($join) {
                $join->on('active_missions.concern_id', '=', 'concerns.id');
            })
            ->select(
                'concerns.*',
                'active_missions.id as active_mission_id',
                DB::raw('ST_X(location) as raw_x, ST_Y(location) as raw_y'),
            )
            ->orderByDesc('concerns.created_at')
            ->orderBy('concerns.id')
            ->limit($limit)
            ->get()
            ->map(function ($concern) {
                $severity = in_array($concern->severity, ['low', 'medium', 'high', 'critical'], true)
                    ? $concern->severity
                    : 'medium';

                $status = $concern->status instanceof \App\Enums\ConcernStatus
                    ? $concern->status->value
                    : $concern->status;
                $status = match ($status) {
                    'active' => 'active',
                    'resolved', 'closed' => 'resolved',
                    default => 'pending',
                };

                // Robust coordinate orientation check
                $x = (float) $concern->raw_x;
                $y = (float) $concern->raw_y;
                if ($x > 90) {
                    $lng = $x;
                    $lat = $y;
                } else {
                    $lat = $x;
                    $lng = $y;
                }

                return [
                    'id' => (string) $concern->id,
                    'report_id' => 'REP-'.strtoupper(substr($concern->id, 0, 4)),
                    'concern_id' => (string) $concern->id,
                    'lat' => $lat,
                    'lng' => $lng,
                    'incident_type' => $concern->title,
                    'location_label' => $concern->locationLabel(),
                    'severity' => $severity,
                    'status' => $status,
                    'type_icon' => MapHelpers::typeIconFromText($concern->title, $concern->address_text),
                    'has_mission' => $concern->active_mission_id !== null,
                    'mission_id' => $concern->active_mission_id ? (string) $concern->active_mission_id : null,
                    'ai_severity' => MapHelpers::scoreFromSeverity($severity),
                    'time_ago' => $concern->created_at ? $concern->created_at->diffForHumans() : 'Just now',
                ];
            });

        $hotspots = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('hotspots')) {
            $hotspots = DB::table('hotspots')
                ->where('barangay_id', $barangayId)
                ->when(isset($validated['severity']), fn ($q) => $q->where('risk_level', $validated['severity']))
                ->orderByDesc('report_count')
                ->orderBy('id')
                ->limit(min($limit, 250))
                ->select(
                    'id',
                    'radius_m',
                    'report_count',
                    'risk_level',
                    'label',
                    'top_categories',
                    DB::raw('ST_X(center) as raw_x'),
                    DB::raw('ST_Y(center) as raw_y')
                )
                ->get()
                ->map(function ($hotspot) {
                    $x = (float) $hotspot->raw_x;
                    $y = (float) $hotspot->raw_y;
                    if ($x > 90) {
                        $lng = $x;
                        $lat = $y;
                    } else {
                        $lat = $x;
                        $lng = $y;
                    }

                    return [
                        'id' => (string) $hotspot->id,
                        'lat' => $lat,
                        'lng' => $lng,
                        'radius_m' => (int) $hotspot->radius_m,
                        'report_count' => (int) $hotspot->report_count,
                        'risk_level' => $hotspot->risk_level ?? 'medium',
                        'label' => $hotspot->label ?? 'Hotspot Zone',
                        'categories' => json_decode($hotspot->top_categories, true) ?? [],
                    ];
                })->toArray();
        }

        return Inertia::render('Admin/Map', [
            'pins' => $pins,
            'hotspots' => $hotspots,
            'counts' => $counts,
            'total_pins' => $counts['sev_all'],
        ]);
    }
}