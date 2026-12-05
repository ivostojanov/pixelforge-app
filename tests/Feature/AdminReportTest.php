<?php

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Http;

function usageDay(string $date, int $generations, string $cost): array
{
    return ['date' => $date, 'generations' => $generations, 'input_text_tokens' => 0, 'input_image_tokens' => 0,
        'output_tokens' => 0, 'reasoning_tokens' => 0, 'cost_usd' => $cost];
}

function finishedGeneration(User $user, string $completedAt, int $cost, string $status = 'succeeded'): Generation
{
    return Generation::factory()->queued('gen_'.uniqid())->for($user)->create([
        'status' => $status,
        'completed_at' => $completedAt,
        'provider_cost_nano' => $status === 'succeeded' ? $cost : 0,
        'price_nano' => $status === 'succeeded' ? app(App\Pricing\CostCalculator::class)->userPrice($cost) : 0,
    ]);
}

it('is only for admins', function () {
    $this->actingAs(User::factory()->create())->get('/admin/report')->assertForbidden();
});

it('reports spend, cost and profit per UTC completion day and user, reconciled with GET /v1/usage', function () {
    $alice = User::factory()->create(['name' => 'Alice']);
    $bob = User::factory()->create(['name' => 'Bob']);

    // Created on the 1st, completed just after midnight UTC: billed on the 2nd.
    finishedGeneration($alice, '2026-11-02 00:00:05', 59_480_000)->update(['created_at' => '2026-11-01 23:59:50']);
    finishedGeneration($alice, '2026-11-02 13:00:00', 305_510_000);
    finishedGeneration($bob, '2026-11-02 23:59:59', 169_080_000);
    finishedGeneration($bob, '2026-11-02 10:00:00', 0, 'failed');
    finishedGeneration($bob, '2026-11-01 08:00:00', 1);

    Http::fake(['pixelforge.test/v1/usage*' => Http::response(['object' => 'usage', 'data' => [
        usageDay('2026-11-01', 1, '0.000000001'),
        usageDay('2026-11-02', 3, '0.534070000'),
    ]])]);

    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->get('/admin/report?start=2026-11-01&end=2026-11-02')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/Report')
            ->where('days.0.date', '2026-11-02')
            ->where('days.0.generations', 3)
            ->where('days.0.cost', '$0.53407')
            ->where('days.0.spend', '$0.6675875')
            ->where('days.0.profit', '$0.1335175')
            ->where('days.0.pixelforge.matches', true)
            ->where('days.0.users.0.user.name', 'Alice')
            ->where('days.0.users.0.cost', '$0.36499')
            ->where('days.0.users.1.user.name', 'Bob')
            ->where('days.0.users.1.cost', '$0.16908')
            ->where('days.1.date', '2026-11-01')
            ->where('days.1.cost', '$0.000000001')
            ->where('days.1.spend', '$0.000000001') // 1.25 nanodollars rounds to 1
            ->where('days.1.pixelforge.matches', true)
            ->where('totals.matches', true));

    Http::assertSent(fn ($request) => str_contains($request->url(), 'start_date=2026-11-01')
        && str_contains($request->url(), 'end_date=2026-11-02'));
});

it('flags days that do not match Pixelforge', function () {
    finishedGeneration(User::factory()->create(), '2026-11-02 12:00:00', 59_480_000);
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(['object' => 'usage', 'data' => [
        usageDay('2026-11-02', 2, '0.118960000'),
    ]])]);

    $this->actingAs(User::factory()->create(['is_admin' => true]))
        ->get('/admin/report?start=2026-11-02&end=2026-11-02')
        ->assertInertia(fn ($page) => $page
            ->where('days.0.pixelforge.matches', false)
            ->where('days.0.pixelforge.difference', '-$0.05948'));
});
