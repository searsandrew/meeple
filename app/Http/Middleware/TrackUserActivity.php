<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrackUserActivity
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();
        if (! $user instanceof User || ! $request->isMethod('GET') || ! $response->isSuccessful()
            || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return $response;
        }

        $now = now();
        $cutoff = $now->copy()->subMinutes(5);
        if ($user->last_active_at !== null && $user->last_active_at->gt($cutoff)) {
            return $response;
        }
        User::withoutTimestamps(fn (): int => User::query()->whereKey($user->id)
            ->where(fn (Builder $query) => $query->whereNull('last_active_at')->orWhere('last_active_at', '<=', $cutoff))
            ->update(['last_active_at' => $now]));

        return $response;
    }
}
