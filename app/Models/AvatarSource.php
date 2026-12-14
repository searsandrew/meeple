<?php

namespace App\Models;

use Illuminate\Validation\ValidationException;

enum AvatarSource: string
{
    case Auto = 'auto';
    case Facebook = 'facebook';
    case X = 'x';
    case Github = 'github';
    case Instagram = 'instagram';
    case Gravatar = 'gravatar';
    case Upload = 'upload';
    case Initials = 'initials';

    public function label(): string
    {
        return match ($this) {
            self::Auto => __('Automatic (Unavatar)'),
            self::Facebook => 'Facebook',
            self::X => 'Twitter / X',
            self::Github => 'GitHub',
            self::Instagram => 'Instagram',
            self::Gravatar => 'Gravatar',
            self::Upload => __('Upload a photo'),
            self::Initials => __('Initials only'),
        };
    }

    public function needsIdentifier(): bool
    {
        return in_array($this, [self::Facebook, self::X, self::Github, self::Instagram], true);
    }

    public function normalizeIdentifier(string $identifier): ?string
    {
        if (! $this->needsIdentifier()) {
            return null;
        }
        $identifier = trim($identifier);
        $hosts = match ($this) {
            self::Facebook => ['facebook.com', 'www.facebook.com', 'm.facebook.com'],
            self::X => ['x.com', 'www.x.com', 'twitter.com', 'www.twitter.com'],
            self::Github => ['github.com', 'www.github.com'],
            self::Instagram => ['instagram.com', 'www.instagram.com'],
            default => [],
        };
        if (str_contains($identifier, '/')) {
            $url = parse_url(str_contains($identifier, '://') ? $identifier : 'https://'.$identifier);
            if (! is_array($url) || ! in_array(strtolower($url['host'] ?? ''), $hosts, true) || ! in_array($url['scheme'] ?? '', ['https', 'http'], true)) {
                throw ValidationException::withMessages(['avatarIdentifier' => __('Enter a username or a profile link for the selected source.')]);
            }
            $identifier = trim($url['path'] ?? '', '/');
            if ($this === self::Facebook && $identifier === 'profile.php') {
                parse_str($url['query'] ?? '', $query);
                $identifier = is_string($query['id'] ?? null) ? $query['id'] : '';
            } elseif ($this === self::Facebook && preg_match('~^people/[^/]+/([0-9]+)$~', $identifier, $match)) {
                $identifier = $match[1];
            }
        }
        $identifier = ltrim($identifier, '@');
        $pattern = match ($this) {
            self::X => '/^[A-Za-z0-9_]{1,15}$/',
            self::Github => '/^[A-Za-z0-9][A-Za-z0-9-]{0,38}$/',
            self::Instagram => '/^[A-Za-z0-9_.]{1,30}$/',
            default => '/^[A-Za-z0-9_.-]{1,100}$/',
        };
        if (! preg_match($pattern, $identifier)) {
            throw ValidationException::withMessages(['avatarIdentifier' => __('Enter a valid username or profile link for this source.')]);
        }

        return strtolower($identifier);
    }
}
