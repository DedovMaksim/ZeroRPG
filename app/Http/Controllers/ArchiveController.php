<?php

namespace App\Http\Controllers;

use App\Models\ExpeditionReport;

class ArchiveController extends Controller
{
    public function index()
    {
        $robot = auth()->user()->robot;

        $history = ExpeditionReport::where('robot_id', $robot->id);
        $reports = (clone $history)
            ->latest('finished_at')
            ->orderByDesc('id')
            ->paginate(10);

        $totalReports = $reports->total();
        $totalXp = (clone $history)->sum('xp_gained');

        $totalResources = [];

        foreach ($history->select('id', 'resources')->whereNotNull('resources')->lazyById() as $report) {
            foreach ($report->resources ?? [] as $item) {
                $resourceName = $item['resource'];
                $amount = $item['amount'];

                $totalResources[$resourceName] =
                    ($totalResources[$resourceName] ?? 0) + $amount;
            }
        }

        arsort($totalResources);

        return view('archive.index', compact(
            'robot',
            'reports',
            'totalReports',
            'totalXp',
            'totalResources'
        ));
    }
}
