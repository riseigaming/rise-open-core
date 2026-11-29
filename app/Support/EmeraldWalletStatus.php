<?php

namespace App\Support;

use App\Models\CmsUser;
use App\Services\Wallet\ActiveWalletService;
use App\Services\Wallet\SpendableWalletService;
use Brick\Math\BigDecimal;

final readonly class EmeraldWalletStatus
{
    private function __construct(public string $state, public ?string $balance = null)
    {
    }

    public static function forUser(CmsUser $user): self
    {
        $wallet = app(ActiveWalletService::class)->existingForUser($user);
        if ($wallet === null) {
            return new self('missing');
        }

        $spendable = app(SpendableWalletService::class);
        try {
            $context = $spendable->resolveForWallet($user, $wallet);
            if ($context === null) {
                return new self('unavailable');
            }
            $amount = $spendable->currentDecimalBalance($context);
        } catch (\Brick\Math\Exception\RoundingNecessaryException|\DomainException) {
            return new self('unavailable');
        }

        return new self(
            BigDecimal::of($amount)->isPositive() ? 'available' : 'empty',
            $amount.' '.$context->currency()
        );
    }
}
