<?php

namespace App\Reports;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use App\Support\Nanodollars;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Credit spend, provider cost and profit per UTC day and per user.
 *
 * A generation counts on the UTC day it completed, which is the day Pixelforge
 * bills it on, so our provider cost per day can be checked against
 * GET /v1/usage line by line. Failed generations cost nothing and are left out
 * of the money columns.
 */
class ProfitReport
{
    public const MAX_DAYS = 92;

    public function __construct(private readonly PixelforgeClient $client)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $generations = Generation::query()
            ->with('user:id,name,email')
            ->where('status', GenerationStatus::Succeeded)
            ->where('completed_at', '>=', $start->startOfDay())
            ->where('completed_at', '<', $end->addDay()->startOfDay())
            ->get(['id', 'user_id', 'completed_at', 'provider_cost_nano', 'price_nano']);

        [$usage, $usageError] = $this->providerUsage($start, $end);

        $days = [];
        $totals = $this->emptyTotals();

        for ($day = $end; $day >= $start; $day = $day->subDay()) {
            $date = $day->toDateString();
            $ofDay = $generations->filter(fn (Generation $g) => $g->completed_at->utc()->toDateString() === $date);

            $users = $ofDay->groupBy('user_id')->map(function ($rows) {
                $user = $rows->first()->user;

                return ['user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email], ...$this->sum($rows)];
            })->sortByDesc('spend_nano')->values();

            $ours = $this->sum($ofDay);
            $theirs = $usage[$date] ?? null;

            $days[] = [
                'date' => $date,
                ...$this->present($ours),
                'users' => $users->map(fn ($row) => ['user' => $row['user'], ...$this->present($row)])->all(),
                'pixelforge' => $theirs === null ? null : [
                    'generations' => $theirs['generations'],
                    'cost' => Nanodollars::format($theirs['cost_nano']),
                    'matches' => $theirs['cost_nano'] === $ours['cost_nano'] && $theirs['generations'] === $ours['generations'],
                    'difference' => Nanodollars::format($ours['cost_nano'] - $theirs['cost_nano']),
                ],
            ];

            foreach (['generations', 'spend_nano', 'cost_nano'] as $key) {
                $totals[$key] += $ours[$key];
            }
        }

        $totals['profit_nano'] = $totals['spend_nano'] - $totals['cost_nano'];
        $pixelforgeTotal = $usage === null ? null : array_sum(array_column($usage, 'cost_nano'));

        return [
            'days' => $days,
            'totals' => [
                ...$this->present($totals),
                'pixelforge_cost' => $pixelforgeTotal === null ? null : Nanodollars::format($pixelforgeTotal),
                'matches' => $pixelforgeTotal === null ? null : $pixelforgeTotal === $totals['cost_nano'],
            ],
            'usage_error' => $usageError,
        ];
    }

    /**
     * @return array{0: array<string, array{generations: int, cost_nano: int}>|null, 1: string|null}
     */
    private function providerUsage(CarbonImmutable $start, CarbonImmutable $end): array
    {
        try {
            $response = $this->client->usage($start->toDateString(), $end->toDateString());
        } catch (Throwable $e) {
            report($e);

            return [null, 'Could not load GET /v1/usage from Pixelforge: ' . $e->getMessage()];
        }

        $byDay = [];
        foreach ($response['data'] as $row) {
            $byDay[$row['date']] = [
                'generations' => (int) $row['generations'],
                'cost_nano' => Nanodollars::fromDecimal($row['cost_usd']),
            ];
        }

        return [$byDay, null];
    }

    /**
     * @param  iterable<Generation>  $rows
     * @return array{generations: int, spend_nano: int, cost_nano: int, profit_nano: int}
     */
    private function sum(iterable $rows): array
    {
        $totals = $this->emptyTotals();

        foreach ($rows as $row) {
            $totals['generations']++;
            $totals['spend_nano'] += $row->price_nano;
            $totals['cost_nano'] += $row->provider_cost_nano;
        }

        $totals['profit_nano'] = $totals['spend_nano'] - $totals['cost_nano'];

        return $totals;
    }

    /**
     * @return array{generations: int, spend_nano: int, cost_nano: int, profit_nano: int}
     */
    private function emptyTotals(): array
    {
        return ['generations' => 0, 'spend_nano' => 0, 'cost_nano' => 0, 'profit_nano' => 0];
    }

    /**
     * @param  array{generations: int, spend_nano: int, cost_nano: int, profit_nano: int}  $totals
     * @return array<string, mixed>
     */
    private function present(array $totals): array
    {
        return [
            'generations' => $totals['generations'],
            'spend' => Nanodollars::format($totals['spend_nano']),
            'cost' => Nanodollars::format($totals['cost_nano']),
            'profit' => Nanodollars::format($totals['profit_nano']),
            'cost_exact' => Nanodollars::toDecimal($totals['cost_nano']),
        ];
    }
}
