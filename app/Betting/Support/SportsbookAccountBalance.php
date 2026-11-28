<?php

namespace App\Betting\Support;

use App\Models\CmsUser;
use App\Services\Wallet\SpendableWalletService;
use App\Services\Wallet\WalletPlayabilityService;
use RuntimeException;

final class SportsbookAccountBalance
{
    public function __construct(
        private readonly SpendableWalletService $wallets,
        private readonly WalletPlayabilityService $playability,
    ) {}

    public function forUser(CmsUser $user): array
    {
        $wallet = $this->playability->assertForUser('sportsbook', $user);
        $context = $this->wallets->resolveForWallet($user, $wallet, false);
        if (!$context) {
            throw new RuntimeException('Sportsbook wallet unavailable.');
        }

        return [$this->wallets->currentDecimalBalance($context), $context->currency()];
    }
}
