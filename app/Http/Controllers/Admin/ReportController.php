<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Reports\ProfitReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function __invoke(Request $request, ProfitReport $report): Response
    {
        $input = $request->validate([
            'start' => ['nullable', 'date_format:Y-m-d'],
            'end' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $end = CarbonImmutable::parse($input['end'] ?? now('UTC')->toDateString(), 'UTC');
        $start = CarbonImmutable::parse($input['start'] ?? $end->subDays(13)->toDateString(), 'UTC');

        if ($start > $end || $start->diffInDays($end) >= ProfitReport::MAX_DAYS) {
            throw ValidationException::withMessages([
                'start' => 'Choose a start date on or before the end date, at most ' . ProfitReport::MAX_DAYS . ' days apart.',
            ]);
        }

        return Inertia::render('admin/Report', [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            ...$report->build($start, $end),
        ]);
    }
}
