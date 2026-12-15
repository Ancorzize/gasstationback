<?php

namespace App\Modules\Auth\Application\Interfaces;

use App\Models\User;

interface AuthRepositoryInterface
{
    public function findUserByEmail(string $email): ?User;
    public function findUserByQrToken(string $qrToken): ?User;
    public function createToken(User $user, string $tokenName = 'auth_token'): string;
    public function pruneOldTokens(User $user, int $keep = 3): int;
    public function deleteCurrentToken(User $user): void;
}