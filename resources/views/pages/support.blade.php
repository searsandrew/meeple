<?php

use App\Actions\ManageSupportRequests;
use App\Models\SupportRequest;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Private support')] class extends Component {
    use WithPagination;

    public string $subject = '';
    public string $message = '';
    public string $replyEmail = '';
    public bool $includeDiagnostics = false;

    public function submit(ManageSupportRequests $support): void
    {
        abort_unless(Auth::check(), 403);
        $support->submit(Auth::user(), $this->subject, $this->message, $this->replyEmail, $this->includeDiagnostics);
        $this->reset('subject', 'message', 'replyEmail', 'includeDiagnostics');
        $this->resetPage();
        unset($this->requests);
        Flux::toast(variant: 'success', text: __('Your private request has been saved. Responses are provided as time permits.'));
    }

    /** @return LengthAwarePaginator<int, SupportRequest> */
    #[Computed]
    public function requests(): LengthAwarePaginator
    {
        abort_unless(Auth::check(), 403);

        return SupportRequest::query()->where('user_id', Auth::id())->latest('id')->paginate(10);
    }
}; ?>

<div class="mx-auto w-full max-w-4xl space-y-8 px-4 py-8 sm:px-6">
    <div class="space-y-2">
        <flux:heading size="xl">{{ __('Report a problem') }}</flux:heading>
        <flux:text>{{ __('Send a private note to the maintainer. Meeple is free and independently maintained; responses and fixes are provided as time permits.') }}</flux:text>
    </div>

    <flux:card>
        <form wire:submit="submit" class="space-y-5">
            <flux:input wire:model="subject" :label="__('Subject')" maxlength="150" required />
            <flux:textarea wire:model="message" :label="__('What happened?')" :description="__('Include steps to reproduce and what you expected. Do not include passwords, access tokens, or other people’s private information.')" rows="6" minlength="10" maxlength="5000" required />
            <flux:input wire:model="replyEmail" type="email" :label="__('Reply email (optional)')" :description="__('Leave blank if you do not want an email response. This address is visible only to support admins.')" maxlength="254" />
            <flux:error name="reply_email" />
            <flux:checkbox wire:model="includeDiagnostics" :label="__('Include basic diagnostic details')" :description="__('Shares your player code, collection import status, and import request time. No passwords, tokens, browser history, or private group details are attached.')" />
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="submit">{{ __('Send private request') }}</flux:button>
        </form>
    </flux:card>

    <section class="space-y-4" aria-labelledby="request-history-heading">
        <flux:heading id="request-history-heading" size="lg">{{ __('Your requests') }}</flux:heading>
        <flux:text>{{ __('Requests are visible to you and support admins. Resolved and dismissed requests remain in your history. There is no guaranteed response time.') }}</flux:text>
        @forelse ($this->requests as $request)
            <flux:card wire:key="support-request-{{ $request->id }}" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <flux:heading>{{ $request->subject }}</flux:heading>
                    <flux:badge>{{ $request->status->label() }}</flux:badge>
                </div>
                <flux:text>{{ $request->created_at->utc()->format('M j, Y g:i A T') }}</flux:text>
                <p class="whitespace-pre-wrap break-words text-sm text-zinc-700 dark:text-zinc-200">{{ $request->message }}</p>
            </flux:card>
        @empty
            <flux:text>{{ __('You have not sent any requests yet.') }}</flux:text>
        @endforelse
        <flux:pagination :paginator="$this->requests" />
    </section>
</div>
