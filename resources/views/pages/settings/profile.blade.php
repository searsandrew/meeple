<?php

use App\Actions\ResolveUserAvatar;
use App\Actions\StoreAvatarImage;
use App\Models\AvatarSource;
use App\Concerns\ProfileValidationRules;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Profile settings')] class extends Component {
    use ProfileValidationRules, WithFileUploads;

    public string $name = '';
    public string $email = '';
    public bool $shareEmailWithFriends = false;
    public string $avatarSource = 'auto';
    public string $avatarIdentifier = '';
    public ?TemporaryUploadedFile $avatarUpload = null;
    #[Locked]
    public ?string $avatarPreviewUrl = null;
    #[Locked]
    public string $avatarNotice = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
        $this->shareEmailWithFriends = Auth::user()->share_email_with_friends;
        $this->avatarSource = Auth::user()->avatar_source->value;
        $this->avatarIdentifier = Auth::user()->avatar_identifier ?? '';
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        if (config('fortify.lowercase_usernames')) {
            $this->email = Str::lower($this->email);
        }

        $validated = $this->validate($this->profileRules($user->id));

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
            if (in_array($user->avatar_source, [AvatarSource::Auto, AvatarSource::Gravatar], true)) {
                $user->avatar_revision++;
            }
        }

        $user->save();

        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    public function saveEmailPrivacy(): void
    {
        $this->validate(['shareEmailWithFriends' => ['boolean']]);
        $user = Auth::user();
        $user->share_email_with_friends = $this->shareEmailWithFriends;
        $user->save();
        Flux::toast(variant: 'success', text: __('Email privacy updated.'));
    }

    public function updatedAvatarSource(): void
    {
        $this->reset('avatarIdentifier', 'avatarPreviewUrl', 'avatarNotice');
        $this->resetValidation(['avatarSource', 'avatarIdentifier', 'avatarUpload']);
    }

    public function updatedAvatarIdentifier(): void
    {
        $this->reset('avatarPreviewUrl', 'avatarNotice');
    }

    public function updatedAvatarUpload(): void
    {
        $this->reset('avatarPreviewUrl', 'avatarNotice');
    }

    /** @return array{0: AvatarSource, 1: string|null} */
    private function avatarChoice(): array
    {
        $this->validate([
            'avatarSource' => ['required', Rule::enum(AvatarSource::class)],
            'avatarIdentifier' => ['required_if:avatarSource,facebook,x,github,instagram', 'nullable', 'string', 'max:255'],
        ]);
        $source = AvatarSource::from($this->avatarSource);
        if ($source === AvatarSource::Upload && ($this->avatarUpload !== null || Auth::user()->avatar_source !== AvatarSource::Upload || blank(Auth::user()->avatar_upload_path))) {
            $this->validate(['avatarUpload' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048']]);
        }

        return [$source, $source->normalizeIdentifier($this->avatarIdentifier)];
    }

    public function previewAvatar(ResolveUserAvatar $avatars): void
    {
        $this->resetValidation(['avatarSource', 'avatarIdentifier', 'avatarUpload']);
        [$source, $identifier] = $this->avatarChoice();
        $this->avatarPreviewUrl = null;
        $this->avatarNotice = '';
        if ($source === AvatarSource::Upload) {
            $this->avatarPreviewUrl = $this->avatarUpload?->temporaryUrl() ?? Auth::user()->avatarUrl();

            return;
        }
        if ($source === AvatarSource::Initials) {
            $this->avatarNotice = __('Your initials will be shown.');

            return;
        }
        $key = 'avatar-preview-rate:'.Auth::id();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages(['avatarSource' => __('Please wait a minute before checking another photo.')]);
        }
        RateLimiter::hit($key, 60);
        $result = $avatars->resolve(Auth::user(), $source, $identifier);
        if ($result['path'] !== null) {
            $preview = Str::uuid()->toString();
            Cache::put('avatar-preview:'.Auth::id().':'.$preview, $result['path'], 600);
            $this->avatarPreviewUrl = route('avatars.preview', $preview);
            $this->avatarNotice = __('Photo found. Save to use it.');
        } else {
            $this->avatarNotice = $result['status'] === 'missing' ? __('No photo found. Try another source, upload a photo, or use initials.') : __('Photo lookup is temporarily unavailable. Try again later or upload a photo.');
        }
    }

    public function saveAvatar(ResolveUserAvatar $avatars, StoreAvatarImage $images): void
    {
        $this->resetValidation(['avatarSource', 'avatarIdentifier', 'avatarUpload']);
        [$source, $identifier] = $this->avatarChoice();
        $user = Auth::user();
        $oldPath = $user->avatar_upload_path;
        $path = null;
        if ($source === AvatarSource::Upload) {
            $path = $this->avatarUpload !== null ? $images->store($this->avatarUpload->get(), 'avatars/uploads/'.Str::uuid()->toString().'.png') : $oldPath;
        } elseif ($source !== AvatarSource::Initials) {
            $result = $avatars->resolve($user, $source, $identifier);
            if ($source !== AvatarSource::Auto && $result['path'] === null) {
                throw ValidationException::withMessages(['avatarSource' => __('No photo is available from this source right now. Your current photo has not changed.')]);
            }
        }
        $user->avatar_source = $source;
        $user->avatar_identifier = $identifier;
        $user->avatar_upload_path = $path;
        $user->avatar_revision++;
        $user->save();
        if ($oldPath !== null && $oldPath !== $path) {
            Storage::disk(config('avatars.disk'))->delete($oldPath);
        }
        $this->avatarIdentifier = $identifier ?? '';
        $this->avatarUpload = null;
        $this->avatarPreviewUrl = $user->avatarUrl();
        $this->avatarNotice = __('Profile photo saved. Automatic photos use initials if no photo is available.');
        Flux::toast(variant: 'success', text: __('Profile photo updated.'));
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! Auth::user() instanceof MustVerifyEmail
            || (Auth::user() instanceof MustVerifyEmail && Auth::user()->hasVerifiedEmail());
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')" :subheading="__('Update your name and email address')">
        <div class="mt-6 space-y-2 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:input readonly copyable :label="__('Your player code')" :value="auth()->user()->player_code" class="font-mono tracking-widest" />
            <flux:text size="sm">{{ __('Share this code so friends can find you. It stays the same when you update your profile.') }}</flux:text>
        </div>
        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            <flux:input wire:model="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />

            <div>
                <flux:input wire:model="email" :label="__('Email')" type="email" required autocomplete="email" />

                @if ($this->hasUnverifiedEmail)
                    <div>
                        <flux:text class="mt-4">
                            {{ __('Your email address is unverified.') }}

                            <flux:link class="text-sm cursor-pointer" wire:click.prevent="resendVerificationNotification">
                                {{ __('Click here to re-send the verification email.') }}
                            </flux:link>
                        </flux:text>

                        @if (session('status') === 'verification-link-sent')
                            <flux:text class="mt-2 font-medium !dark:text-green-400 !text-green-600">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </flux:text>
                        @endif
                    </div>
                @endif
            </div>

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" class="w-full" data-test="update-profile-button">
                        {{ __('Save') }}
                    </flux:button>
                </div>

            </div>
        </form>

        <flux:separator />
        <form wire:submit="saveEmailPrivacy" class="my-6 space-y-4">
            <div><flux:heading size="lg" level="2">{{ __('Email privacy') }}</flux:heading><flux:text class="mt-2">{{ __('Your email is private by default. You can share it with people who are already your friends.') }}</flux:text></div>
            <flux:checkbox wire:model="shareEmailWithFriends" :label="__('Show my email to accepted friends')" :description="__('Your email never appears in player search or pending friend requests. A new email stays hidden until verified.')" />
            <flux:button type="submit" class="min-h-11">{{ __('Save email privacy') }}</flux:button>
        </form>
        <flux:separator />
        <section class="my-6 space-y-5" aria-labelledby="photo-heading">
            <div><flux:heading id="photo-heading" size="lg" level="2">{{ __('Profile photo') }}</flux:heading><flux:text class="mt-2">{{ __('Automatic uses Unavatar to find a photo from your email. Choose another source if you prefer a different picture, or upload your own.') }}</flux:text></div>
            <div class="flex flex-wrap items-center gap-5"><div class="space-y-2"><flux:text size="sm">{{ __('Current photo') }}</flux:text><x-player-avatar :user="auth()->user()" size="xl" /></div><div class="space-y-2"><flux:text size="sm">{{ __('Preview') }}</flux:text><flux:avatar :src="$avatarPreviewUrl" :initials="auth()->user()->initials()" size="xl" color="teal" /></div></div>
            <form wire:submit="saveAvatar" class="space-y-4">
                <flux:select wire:model.live="avatarSource" :label="__('Photo source')">
                    @foreach (AvatarSource::cases() as $source)<flux:select.option :value="$source->value">{{ $source->label() }}</flux:select.option>@endforeach
                </flux:select>
                @if (in_array($avatarSource, ['facebook', 'x', 'github', 'instagram'], true))
                    <flux:input wire:model.live.debounce.300ms="avatarIdentifier" :label="__('Username or profile link')" :description="__('Use the profile from the selected service. Facebook profile IDs are supported too.')" maxlength="255" />
                @elseif ($avatarSource === 'upload')
                    <flux:input type="file" wire:model="avatarUpload" :label="__('Choose a photo')" accept="image/jpeg,image/png,image/webp" :description="__('JPG, PNG, or WebP. Up to 2 MB and 2048 × 2048 pixels. Photos are cropped to a square.')" />
                    <flux:error name="avatarUpload" />
                @elseif ($avatarSource === 'gravatar')
                    <flux:text size="sm">{{ __('Uses the Gravatar associated with your account email.') }}</flux:text>
                @endif
                @if ($avatarNotice !== '')<flux:callout role="status"><flux:callout.text>{{ $avatarNotice }}</flux:callout.text></flux:callout>@endif
                <div class="flex flex-wrap gap-3"><flux:button type="button" wire:click="previewAvatar" wire:loading.attr="disabled" class="min-h-11">{{ __('Preview photo') }}</flux:button><flux:button type="submit" variant="primary" class="min-h-11">{{ __('Save photo') }}</flux:button></div>
                <flux:text wire:loading wire:target="previewAvatar,saveAvatar,avatarUpload" role="status">{{ __('Checking your photo…') }}</flux:text>
                <flux:text size="sm">{{ __('Email privacy controls sharing with other players. Automatic and Gravatar lookups use your account email; choose Initials only to disable external photo lookups.') }} <a href="https://unavatar.io" target="_blank" rel="noopener" class="underline underline-offset-4">{{ __('Avatars provided by Unavatar') }}</a></flux:text>
            </form>
        </section>

        @if ($this->showDeleteUser)
            <livewire:pages::settings.delete-user-form />
        @endif
    </x-pages::settings.layout>
</section>
