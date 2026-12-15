<?php

namespace App\Modules\Auth\Infrastructure\Repositories;

use App\Models\User;
use App\Modules\Auth\Application\Interfaces\AuthRepositoryInterface;

class AuthRepository implements AuthRepositoryInterface
{
    public function findUserByEmail(string $email): ?User
    {
        return User::where('email', $email)->first();
    }

    public function findUserByQrToken(string $qrToken): ?User
    {
        return User::where('qr_login_token', $qrToken)->first();
    }

    public function createToken(User $user, string $tokenName = 'auth_token'): string
    {
        return $user->createToken($tokenName)->plainTextToken;
    }

    public function pruneOldTokens(User $user, int $keep = 3): int
    {
        $keepIds = $user->tokens()
            ->orderByDesc('id')
            ->limit(max(1, $keep))
            ->pluck('id')
            ->toArray();

        if (empty($keepIds)) {
            return 0;
        }

        return (int) $user->tokens()
            ->whereNotIn('id', $keepIds)
            ->delete();
    }

    public function deleteCurrentToken(User $user): void
    {
        $user->tokens()->delete();
    }
}