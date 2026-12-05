<?php

namespace App\Services;

use App\Enums\CreditTransactionType;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Support\Nanodollars;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every change to a user's credits is a ledger row plus an update of the cached
 * balance, in the same database transaction. The unique (generation_id, type)
 * index means a generation can be held, released and charged once each, even
 * if our own code tried twice.
 *
 * A generation's lifecycle on the ledger:
 *   hold    -max price     when submitted (so concurrent generations can't overspend)
 *   release +max price     when it reaches succeeded or failed
 *   charge  -actual price  only when it succeeded
 */
class CreditLedger
{
    public function purchase(User $user, int $amount): void
    {
        DB::transaction(fn () => $this->record(
            $user->id,
            null,
            CreditTransactionType::Purchase,
            $amount,
            'Bought ' . Nanodollars::format($amount) . ' of credits',
        ));
    }

    /**
     * Reserve the maximum price. Must run inside the transaction that created
     * the generation, so a failed hold leaves no generation behind.
     *
     * @throws ValidationException when the balance can't cover it.
     */
    public function hold(Generation $generation): void
    {
        $balance = User::query()->whereKey($generation->user_id)->lockForUpdate()->value('credit_balance_nano');

        if ($balance < $generation->max_price_nano) {
            throw ValidationException::withMessages([
                'credits' => sprintf(
                    'This generation can cost up to %s, but you have %s of credit. Buy credits to continue.',
                    Nanodollars::format($generation->max_price_nano),
                    Nanodollars::format($balance),
                ),
            ]);
        }

        $this->record(
            $generation->user_id,
            $generation->id,
            CreditTransactionType::Hold,
            -$generation->max_price_nano,
            'Reserved for generation (maximum price)',
        );
    }

    /**
     * Give the hold back. Called once, when the generation becomes final.
     */
    public function release(Generation $generation): void
    {
        $held = CreditTransaction::query()
            ->where('generation_id', $generation->id)
            ->where('type', CreditTransactionType::Hold)
            ->value('amount_nano');

        if ($held === null) {
            return;
        }

        $this->record(
            $generation->user_id,
            $generation->id,
            CreditTransactionType::Release,
            -$held,
            'Reservation released',
        );
    }

    public function charge(Generation $generation, int $price): void
    {
        $this->record(
            $generation->user_id,
            $generation->id,
            CreditTransactionType::Charge,
            -$price,
            'Generation succeeded',
        );
    }

    private function record(int $userId, ?int $generationId, CreditTransactionType $type, int $amount, string $description): void
    {
        CreditTransaction::query()->create([
            'user_id' => $userId,
            'generation_id' => $generationId,
            'type' => $type,
            'amount_nano' => $amount,
            'description' => $description,
        ]);

        User::query()->whereKey($userId)->increment('credit_balance_nano', $amount);
    }
}
