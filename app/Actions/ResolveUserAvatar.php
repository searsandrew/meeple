<?php

namespace App\Actions;

use App\Models\AvatarSource;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

class ResolveUserAvatar
{
    /** @return array{status: string, path: string|null} */
    public function resolve(User $user, AvatarSource $source, ?string $identifier = null, bool $refresh = false): array
    {
        if ($source === AvatarSource::Upload) {
            return ['status' => $user->avatar_upload_path ? 'ready' : 'missing', 'path' => $user->avatar_upload_path];
        }
        if ($source === AvatarSource::Initials) {
            return ['status' => 'missing', 'path' => null];
        }
        $identity = match ($source) {
            AvatarSource::Auto => strtolower(trim($user->email)),
            AvatarSource::Gravatar => hash('sha256', strtolower(trim($user->email))),
            default => (string) $identifier,
        };
        $key = 'avatar-v2:'.hash_hmac('sha256', $source->value.':'.$identity, (string) config('app.key'));
        $cached = $this->cached($key);
        if (! $refresh && $cached !== null) {
            return $cached;
        }
        if (! config('avatars.enabled')) {
            return ['status' => 'unavailable', 'path' => null];
        }

        $lock = Cache::lock($key.':lock', 15);
        if (! $lock->get()) {
            return ['status' => 'unavailable', 'path' => null];
        }
        try {
            $cached = $this->cached($key);
            if (! $refresh && $cached !== null) {
                return $cached;
            }
            $result = ['status' => 'unavailable', 'path' => null];
            if (Cache::has('unavatar:cooldown') || RateLimiter::tooManyAttempts('unavatar:daily', max(1, (int) config('avatars.daily_limit')))) {
                return ['status' => 'limited', 'path' => null];
            }
            RateLimiter::hit('unavatar:daily', 86400);
            try {
                $request = Http::connectTimeout(2)->timeout(6)->withoutRedirecting()->withOptions(['stream' => true, 'read_timeout' => 6]);
                if (filled(config('avatars.key'))) {
                    $request = $request->withHeaders(['x-api-key' => config('avatars.key')]);
                }
                $provider = $source === AvatarSource::Auto ? 'email' : $source->value;
                $response = $request->get('https://unavatar.io/'.$provider.'/'.rawurlencode($identity), ['fallback' => 'false']);
                if ($response->status() === 429) {
                    $delay = is_numeric($response->header('Retry-After')) ? (int) $response->header('Retry-After') : 3600;
                    Cache::put('unavatar:cooldown', true, max(60, min(86400, $delay)));
                    $result['status'] = 'limited';
                } elseif ($response->status() === 404) {
                    $result['status'] = 'missing';
                } elseif ($response->successful()) {
                    $bytes = $this->readImage($response->toPsrResponse()->getBody());
                    $path = 'avatars/remote/'.substr($key, 10).'.png';
                    app(StoreAvatarImage::class)->store($bytes, $path);
                    $result = ['status' => 'ready', 'path' => $path];
                }
            } catch (ConnectionException|ValidationException $exception) {
                $result = ['status' => 'unavailable', 'path' => null];
            }
            Cache::put($key, $result, match ($result['status']) {
                'ready' => 604800,
                'missing' => 86400,
                default => 900,
            });

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function readImage(StreamInterface $stream): string
    {
        $bytes = '';
        $limit = 2 * 1024 * 1024;
        try {
            while (strlen($bytes) <= $limit) {
                $chunk = $stream->read(min(8192, $limit + 1 - strlen($bytes)));
                $finished = $stream->eof();
                if ($chunk === '' && ! $finished) {
                    throw new RuntimeException('Avatar download stalled before reaching the end.');
                }
                $bytes .= $chunk;
                if ($finished) {
                    break;
                }
            }
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['avatarUpload' => __('The photo download did not finish. Please try again.')]);
        } finally {
            $stream->close();
        }

        return $bytes;
    }

    /** @return array{status: string, path: string|null}|null */
    private function cached(string $key): ?array
    {
        $value = Cache::get($key);
        if (! is_array($value) || ! is_string($value['status'] ?? null) || ! array_key_exists('path', $value) || ($value['path'] !== null && ! is_string($value['path']))) {
            return null;
        }
        if ($value['path'] !== null && ! Storage::disk(config('avatars.disk'))->exists($value['path'])) {
            return null;
        }

        return ['status' => $value['status'], 'path' => $value['path']];
    }
}
