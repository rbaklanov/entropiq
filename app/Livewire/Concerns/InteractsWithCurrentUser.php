<?php

namespace App\Livewire\Concerns;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;

trait InteractsWithCurrentUser
{
    protected function currentUser(): User
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }
}
