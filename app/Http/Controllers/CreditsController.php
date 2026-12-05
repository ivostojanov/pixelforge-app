<?php

namespace App\Http\Controllers;

use App\Services\CreditLedger;
use App\Support\Nanodollars;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CreditsController extends Controller
{
    /** Fake purchase packs, in whole dollars. */
    public const PACKS = [1, 5, 20];

    public function index(Request $request): Response
    {
        $transactions = $request->user()->creditTransactions()
            ->with('generation:id,uuid,prompt')
            ->latest('id')
            ->paginate(25);

        return Inertia::render('credits/Index', [
            'packs' => array_map(fn (int $dollars) => [
                'dollars' => $dollars,
                'label' => Nanodollars::format(Nanodollars::fromDollars($dollars)),
            ], self::PACKS),
            'transactions' => $transactions->through(fn ($t) => [
                'id' => $t->id,
                'type' => $t->type->value,
                'description' => $t->description,
                'amount' => Nanodollars::format($t->amount_nano),
                'amount_nano' => $t->amount_nano,
                'prompt' => $t->generation?->prompt,
                'created_at' => $t->created_at->toIso8601String(),
            ]),
        ]);
    }

    public function store(Request $request, CreditLedger $ledger): RedirectResponse
    {
        $input = $request->validate([
            'dollars' => ['required', 'integer', Rule::in(self::PACKS)],
        ]);

        $amount = Nanodollars::fromDollars($input['dollars']);
        $ledger->purchase($request->user(), $amount);

        return back()->with('status', 'Added ' . Nanodollars::format($amount) . ' of credits.');
    }
}
