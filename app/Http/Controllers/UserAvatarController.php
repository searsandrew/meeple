<?php

namespace App\Http\Controllers;

use App\Actions\ResolveUserAvatar;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

class UserAvatarController extends Controller
{
    public function show(Request $request, User $user, ResolveUserAvatar $avatars): Response
    {
        $result = $avatars->resolve($user, $user->avatar_source, $user->avatar_identifier);

        return $this->image($request, $user, $result['path']);
    }

    public function preview(Request $request, string $key): Response
    {
        $path = Cache::get('avatar-preview:'.$request->user()->id.':'.$key);

        return $this->image($request, $request->user(), is_string($path) ? $path : null);
    }

    private function image(Request $request, User $user, ?string $path): Response
    {
        $bytes = null;
        if ($path !== null) {
            try {
                $bytes = Storage::disk(config('avatars.disk'))->get($path);
            } catch (Throwable) {
                $bytes = null;
            }
        }
        $type = 'image/png';
        if ($bytes === null) {
            $initials = htmlspecialchars($user->initials(), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $bytes = '<svg xmlns="http://www.w3.org/2000/svg" width="96" height="96" viewBox="0 0 96 96"><rect width="96" height="96" rx="20" fill="#115e59"/><text x="48" y="51" text-anchor="middle" dominant-baseline="middle" font-family="sans-serif" font-size="34" fill="white">'.$initials.'</text></svg>';
            $type = 'image/svg+xml';
        }
        $response = response($bytes, 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'private, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'",
        ])->setEtag(hash('sha256', $bytes));
        $response->isNotModified($request);

        return $response;
    }
}
