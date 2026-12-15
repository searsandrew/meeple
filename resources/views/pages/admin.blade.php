<?php

use App\Actions\ManageSupportRequests;
use App\Actions\RecoverUserOperations;
use App\Models\AdminAuditLog;
use App\Models\BggCollectionStatus;
use App\Models\SupportRequest;
use App\Models\SupportRequestStatus;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Support admin')] class extends Component {
    use WithPagination;

    public string $workspace = 'inbox';
    #[Locked]
    public ?int $selectedRequestId = null;
    public string $statusFilter = 'new';
    public string $statusReason = '';
    public string $searchTerm = '';
    #[Locked]
    public string $searchQuery = '';
    #[Locked]
    public ?int $selectedUserId = null;
    public string $recoveryReason = '';

    public function boot(): void
    {
        Gate::authorize('administer-support');
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage('inboxPage');
        $this->reset('selectedRequestId', 'statusReason');
        unset($this->selectedRequest);
    }

    public function changeStatus(int $requestId, string $status, ManageSupportRequests $support): void
    {
        $support->changeStatus(Auth::user(), $requestId, $status, $this->statusReason);
        $this->reset('statusReason');
        $this->reset('selectedRequestId');
        unset($this->requests, $this->auditLogs, $this->selectedRequest, $this->stats);
        Flux::toast(variant: 'success', text: __('Request status saved.'));
    }

    public function showInbox(string $status): void
    {
        abort_unless(SupportRequestStatus::tryFrom($status) !== null, 422);
        $this->workspace = 'inbox';
        $this->statusFilter = $status;
        $this->updatedStatusFilter();
    }

    public function showImportsToCheck(): void
    {
        $this->workspace = 'users';
        $this->reset('selectedUserId');
        $this->clearSearch();
        unset($this->selectedUser);
    }

    public function clearSearch(): void
    {
        $this->reset('searchTerm', 'searchQuery');
        $this->resetPage('usersPage');
        unset($this->users);
    }

    public function search(): void
    {
        Gate::authorize('administer-support');
        $this->searchTerm = trim($this->searchTerm);
        $this->validate(['searchTerm' => ['required', 'string', 'min:3', 'max:100']]);
        $this->workspace = 'users';
        $this->searchQuery = $this->searchTerm;
        $this->resetPage('usersPage');
        unset($this->users);
    }

    public function selectUser(int $userId): void
    {
        Gate::authorize('administer-support');
        $this->workspace = 'users';
        $this->selectedUserId = User::query()->findOrFail($userId)->id;
        $this->reset('recoveryReason');
        $this->resetValidation();
        unset($this->selectedUser);
    }

    public function recoverImport(string $operation, RecoverUserOperations $recovery): void
    {
        Gate::authorize('administer-support');
        abort_if($this->selectedUserId === null, 404);
        $recovery->recoverImport(Auth::user(), $this->selectedUserId, $operation, $this->recoveryReason);
        $this->reset('recoveryReason');
        unset($this->selectedUser, $this->auditLogs, $this->users, $this->stats);
        Flux::toast(variant: 'success', text: $operation === 'retry' ? __('A fresh import is queued. Check that the queue worker is running.') : __('Import reset. The saved collection is unchanged.'));
    }

    public function selectRequest(int $requestId): void
    {
        Gate::authorize('administer-support');
        $this->selectedRequestId = SupportRequest::query()->where('status', $this->statusFilter)->findOrFail($requestId)->id;
        $this->reset('statusReason');
        $this->resetValidation();
        unset($this->selectedRequest);
        $this->dispatch('support-request-selected');
    }

    #[Computed]
    public function selectedRequest(): ?SupportRequest
    {
        return $this->selectedRequestId === null ? $this->requests->first()
            : SupportRequest::query()->with('user')->where('status', $this->statusFilter)->find($this->selectedRequestId);
    }

    /** @return array{new: int, resolved: int, dismissed: int, attention: int} */
    #[Computed]
    public function stats(): array
    {
        return ['new' => SupportRequest::query()->where('status', 'new')->count(),
            'resolved' => SupportRequest::query()->where('status', 'resolved')->count(),
            'dismissed' => SupportRequest::query()->where('status', 'dismissed')->count(),
            'attention' => $this->needingAttention(User::query())->count()];
    }

    /** @param Builder<User> $query
     * @return Builder<User>
     */
    private function needingAttention(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->where('bgg_collection_status', BggCollectionStatus::Failed)
            ->orWhere(fn (Builder $query) => $query->whereIn('bgg_collection_status', [BggCollectionStatus::Queued, BggCollectionStatus::Processing, BggCollectionStatus::Waiting])
                ->where(fn (Builder $query) => $query->whereNull('bgg_collection_requested_at')->orWhere('bgg_collection_requested_at', '<=', now()->subMinutes(15)))));
    }

    /** @return LengthAwarePaginator<int, SupportRequest> */
    #[Computed]
    public function requests(): LengthAwarePaginator
    {
        return SupportRequest::query()->with('user')->where('status', $this->statusFilter)->orderByDesc('created_at')->orderByDesc('id')->paginate(10, pageName: 'inboxPage');
    }

    /** @return LengthAwarePaginator<int, User> */
    #[Computed]
    public function users(): LengthAwarePaginator
    {
        $search = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $this->searchQuery);

        return User::query()->when($this->searchQuery === '', fn (Builder $query) => $this->needingAttention($query),
            fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('email', $this->searchQuery)
                ->orWhere('player_code', strtoupper(ltrim($this->searchQuery, '#')))
                ->orWhereRaw("name LIKE ? ESCAPE '!'", ['%'.$search.'%'])))
            ->orderBy('name')->orderBy('id')->paginate(10, pageName: 'usersPage');
    }

    #[Computed]
    public function selectedUser(): ?User
    {
        return $this->selectedUserId === null ? null : User::query()->find($this->selectedUserId);
    }

    /** @return LengthAwarePaginator<int, AdminAuditLog> */
    #[Computed]
    public function auditLogs(): LengthAwarePaginator
    {
        return AdminAuditLog::query()->with(['actor', 'user'])->latest('id')->paginate(15, pageName: 'auditPage');
    }
}; ?>

<section class="space-y-7" x-data x-on:support-request-selected.window="$nextTick(() => { if (window.innerWidth < 1024) document.getElementById('request-detail')?.scrollIntoView({ behavior: 'smooth', block: 'start' }) })">
    <header class="relative overflow-hidden rounded-3xl bg-teal-900 px-6 py-7 text-white sm:px-8 sm:py-8 dark:bg-teal-950">
        <div class="pointer-events-none absolute -right-12 -top-20 size-72 rounded-full border-[40px] border-teal-800/60" aria-hidden="true"></div>
        <div class="relative flex flex-wrap items-center justify-between gap-6">
            <div class="max-w-2xl space-y-3">
                <p class="text-xs font-semibold uppercase tracking-[0.2em] text-teal-200">{{ __('Meeple / Support admin') }}</p>
                <flux:heading level="1" class="text-3xl! font-semibold! tracking-tight text-white! sm:text-4xl!">{{ __('A little help goes a long way.') }}</flux:heading>
                <p class="max-w-xl text-sm leading-relaxed text-teal-100">{{ __('Read a request, help someone get unstuck, and leave a note for next time. Your support corner for Meeple.') }}</p>
            </div>
            <div class="flex items-center gap-2 rounded-full border border-teal-700 bg-teal-800/60 px-4 py-2 text-xs font-medium text-teal-100"><flux:icon.shield-check class="size-4" />{{ __('Private · Admin access only') }}</div>
        </div>
    </header>

    <div class="grid gap-3 sm:grid-cols-3 sm:gap-4">
        <button type="button" wire:click="showInbox('new')" class="flex items-center gap-4 rounded-2xl border border-amber-200 bg-amber-50 p-5 text-left transition hover:border-amber-400 dark:border-amber-900 dark:bg-amber-950/30">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-amber-200/70 text-amber-900 dark:bg-amber-900 dark:text-amber-200"><flux:icon.inbox class="size-5" /></span>
            <span><span class="block text-2xl font-semibold tracking-tight text-amber-950 dark:text-amber-100">{{ $this->stats['new'] }}</span><span class="text-sm text-amber-800 dark:text-amber-200">{{ __('Requests to review') }}</span></span>
        </button>
        <button type="button" wire:click="showImportsToCheck" class="flex items-center gap-4 rounded-2xl border border-orange-200 bg-orange-50 p-5 text-left transition hover:border-orange-400 dark:border-orange-900 dark:bg-orange-950/30">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-orange-200/70 text-orange-900 dark:bg-orange-900 dark:text-orange-200"><flux:icon.arrow-path class="size-5" /></span>
            <span><span class="block text-2xl font-semibold tracking-tight text-orange-950 dark:text-orange-100">{{ $this->stats['attention'] }}</span><span class="text-sm text-orange-800 dark:text-orange-200">{{ __('Imports to check') }}</span></span>
        </button>
        <button type="button" wire:click="showInbox('resolved')" class="flex items-center gap-4 rounded-2xl border border-teal-200 bg-teal-50 p-5 text-left transition hover:border-teal-400 dark:border-teal-900 dark:bg-teal-950/40">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-teal-200/70 text-teal-900 dark:bg-teal-900 dark:text-teal-200"><flux:icon.check-circle class="size-5" /></span>
            <span><span class="block text-2xl font-semibold tracking-tight text-teal-950 dark:text-teal-100">{{ $this->stats['resolved'] }}</span><span class="text-sm text-teal-800 dark:text-teal-200">{{ __('Requests resolved') }}</span></span>
        </button>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 pb-3 dark:border-zinc-700">
        <nav class="flex flex-wrap gap-1" aria-label="{{ __('Support workspace') }}">
            @foreach (['inbox' => __('Inbox'), 'users' => __('People & recovery'), 'activity' => __('Activity')] as $view => $label)
                <flux:button wire:key="workspace-{{ $view }}" wire:click="$set('workspace', '{{ $view }}')" :variant="$workspace === $view ? 'primary' : 'ghost'" :aria-current="$workspace === $view ? 'page' : null">{{ $label }}</flux:button>
            @endforeach
        </nav>
        <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Every change leaves a trail.') }}</span>
    </div>

    @if ($workspace === 'inbox')
        <div class="grid items-start gap-5 lg:grid-cols-5">
            <aside class="min-w-0 space-y-4 lg:col-span-2" aria-label="{{ __('Private inbox') }}">
                <div class="flex items-center justify-between gap-3"><flux:heading size="lg">{{ __('Private inbox') }}</flux:heading><flux:badge size="sm" color="amber">{{ $this->stats['new'] }} {{ __('new') }}</flux:badge></div>
                <flux:select wire:model.live="statusFilter" :label="__('Request status')">
                    @foreach (SupportRequestStatus::cases() as $status)<option wire:key="filter-{{ $status->value }}" value="{{ $status->value }}">{{ $status->label() }} ({{ $this->stats[$status->value] }})</option>@endforeach
                </flux:select>
                <div class="space-y-2">
                    @forelse ($this->requests as $request)
                        <button type="button" wire:key="request-{{ $request->id }}" wire:click="selectRequest({{ $request->id }})" aria-pressed="{{ $this->selectedRequest?->id === $request->id ? 'true' : 'false' }}" class="w-full rounded-2xl border p-4 text-left transition {{ $this->selectedRequest?->id === $request->id ? 'border-teal-500 bg-teal-50 ring-1 ring-teal-500 dark:border-teal-500 dark:bg-teal-950/50' : 'border-zinc-200 bg-white hover:border-teal-300 dark:border-zinc-700 dark:bg-zinc-900 dark:hover:border-teal-700' }}">
                            <div class="mb-2 flex items-center justify-between gap-2"><span class="text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ $request->user?->name ?? __('Deleted account') }}</span><span class="text-xs text-zinc-500">{{ $request->created_at->diffForHumans() }}</span></div>
                            <span class="block break-words text-sm font-semibold text-zinc-900 dark:text-white">{{ $request->subject }}</span>
                            <span class="mt-1 block line-clamp-2 break-words text-sm leading-relaxed text-zinc-500 dark:text-zinc-400">{{ $request->message }}</span>
                        </button>
                    @empty
                        <div class="rounded-2xl border border-dashed border-zinc-300 px-5 py-10 text-center dark:border-zinc-700"><flux:icon.check-circle class="mx-auto mb-3 size-8 text-teal-600" /><flux:heading>{{ __('All clear here.') }}</flux:heading><flux:text class="mt-2">{{ __('No requests with this status.') }}</flux:text></div>
                    @endforelse
                </div>
                <flux:pagination :paginator="$this->requests" />
            </aside>

            <div id="request-detail" class="min-w-0 lg:col-span-3">
                @if ($request = $this->selectedRequest)
                    <flux:card wire:key="request-detail-{{ $request->id }}" class="overflow-hidden rounded-2xl! p-0!">
                        <div class="space-y-4 border-b border-zinc-100 p-5 sm:p-6 dark:border-zinc-700">
                            <div class="flex flex-wrap items-center gap-2"><flux:badge size="sm" :color="match ($request->status) { SupportRequestStatus::New => 'amber', SupportRequestStatus::Resolved => 'teal', default => 'zinc' }">{{ $request->status->label() }}</flux:badge><span class="text-xs text-zinc-500">{{ __('Request') }} #{{ $request->id }}</span></div>
                            <flux:heading level="2" class="break-words text-xl! leading-snug!">{{ $request->subject }}</flux:heading>
                            <div class="flex items-center gap-3"><flux:avatar :initials="$request->user?->initials() ?? '?'" class="bg-teal-100! text-teal-900! dark:bg-teal-900! dark:text-teal-100!" /><div><p class="text-sm font-medium">{{ $request->user?->name ?? __('Deleted account') }}</p><p class="text-xs text-zinc-500">{{ $request->created_at->format('M j, Y · g:i A') }}</p></div></div>
                        </div>
                        <div class="space-y-5 p-5 sm:p-6">
                            <p class="whitespace-pre-wrap break-words text-sm leading-7 text-zinc-700 dark:text-zinc-200">{{ $request->message }}</p>
                            @if ($request->reply_email)<div class="rounded-xl bg-canvas px-4 py-3 dark:bg-zinc-800"><p class="text-xs font-medium uppercase tracking-wider text-zinc-500">{{ __('Reply email') }}</p><p class="mt-1 break-all text-sm">{{ $request->reply_email }}</p></div>@endif
                            @if ($request->diagnostics)
                                <details class="rounded-xl border border-zinc-200 p-4 text-sm dark:border-zinc-700"><summary class="cursor-pointer font-medium">{{ __('Shared diagnostics') }}</summary><dl class="mt-3 space-y-2 text-xs text-zinc-600 dark:text-zinc-300">@foreach ($request->diagnostics as $key => $value)<div wire:key="diagnostic-{{ $request->id }}-{{ $key }}" class="flex flex-wrap justify-between gap-2"><dt>{{ match ($key) { 'player_code' => __('Player code'), 'collection_status' => __('Import status'), 'collection_requested_at' => __('Import requested'), default => $key } }}</dt><dd class="break-all font-mono">{{ $value ?? __('Not available') }}</dd></div>@endforeach</dl></details>
                            @endif
                            @if ($request->user_id)<flux:button wire:click="selectUser({{ $request->user_id }})" icon="user-circle" icon-trailing="arrow-right" class="w-full">{{ __('Open user & recovery tools') }}</flux:button>@endif
                        </div>
                        <div class="space-y-4 border-t border-zinc-100 bg-zinc-50 p-5 sm:p-6 dark:border-zinc-700 dark:bg-zinc-800/50">
                            <flux:textarea wire:model="statusReason" :label="__('Leave an internal note')" :description="__('Required for a status change. Only admins can see this note.')" rows="2" maxlength="500" placeholder="What did you check or fix?" />
                            <flux:error name="status" /><flux:error name="reason" />
                            <div class="flex flex-wrap gap-2">
                                @foreach (SupportRequestStatus::cases() as $status)
                                    @if ($request->status !== $status)<flux:button wire:key="change-{{ $request->id }}-{{ $status->value }}" wire:click="changeStatus({{ $request->id }}, '{{ $status->value }}')" :variant="$status === SupportRequestStatus::Resolved ? 'primary' : 'filled'" wire:loading.attr="disabled">{{ match ($status) { SupportRequestStatus::New => __('Reopen request'), SupportRequestStatus::Resolved => __('Mark resolved'), SupportRequestStatus::Dismissed => __('Dismiss request') } }}</flux:button>@endif
                                @endforeach
                            </div>
                        </div>
                    </flux:card>
                @else
                    <div class="flex min-h-80 flex-col items-center justify-center rounded-2xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-700"><span class="mb-5 flex size-16 items-center justify-center rounded-2xl bg-teal-50 text-teal-700 dark:bg-teal-950 dark:text-teal-300"><flux:icon.chat-bubble-left-right class="size-8" /></span><flux:heading size="lg">{{ __('Room to lend a hand.') }}</flux:heading><flux:text class="mt-2 max-w-sm">{{ __('Choose a request to read the details, find the person, and decide what needs to happen next.') }}</flux:text></div>
                @endif
            </div>
        </div>
    @elseif ($workspace === 'users')
        <div class="grid items-start gap-5 lg:grid-cols-5">
            <aside class="min-w-0 space-y-4 lg:col-span-2">
                <div><flux:heading size="lg">{{ __('Find a person') }}</flux:heading><flux:text class="mt-1" size="sm">{{ __('Search by name, exact email, or player code.') }}</flux:text></div>
                <form wire:submit="search" class="space-y-3"><flux:input wire:model="searchTerm" :label="__('Find a user')" icon="magnifying-glass" placeholder="Name, email, or player code" minlength="3" maxlength="100" /><flux:button type="submit" class="w-full">{{ __('Find user') }}</flux:button></form>
                <div class="flex items-center justify-between"><p class="text-xs font-semibold uppercase tracking-wider text-zinc-500">{{ $searchQuery === '' ? __('Imports to check') : __('Search results') }}</p>@if ($searchQuery !== '')<flux:button size="sm" variant="ghost" wire:click="clearSearch">{{ __('Clear') }}</flux:button>@endif</div>
                @forelse ($this->users as $user)
                    <button type="button" wire:key="user-{{ $user->id }}" wire:click="selectUser({{ $user->id }})" class="flex w-full items-center gap-3 rounded-2xl border p-4 text-left transition {{ $selectedUserId === $user->id ? 'border-teal-500 bg-teal-50 dark:bg-teal-950/50' : 'border-zinc-200 bg-white hover:border-teal-300 dark:border-zinc-700 dark:bg-zinc-900' }}"><flux:avatar :initials="$user->initials()" /><span class="min-w-0"><span class="block truncate text-sm font-semibold">{{ $user->name }}</span><span class="block truncate text-xs text-zinc-500">{{ $user->email }}</span><span class="mt-1 inline-block text-xs font-medium {{ $user->bgg_collection_status === BggCollectionStatus::Failed ? 'text-red-700 dark:text-red-300' : 'text-amber-700 dark:text-amber-300' }}">{{ $user->bgg_collection_status->value }}</span></span></button>
                @empty
                    <div class="rounded-2xl bg-white p-6 text-center dark:bg-zinc-900"><flux:icon.check-circle class="mx-auto mb-3 size-7 text-teal-600" /><flux:text>{{ $searchQuery === '' ? __('No imports need attention right now.') : __('No users found.') }}</flux:text></div>
                @endforelse
                <flux:pagination :paginator="$this->users" />
            </aside>
            <div class="min-w-0 lg:col-span-3">
                @if ($user = $this->selectedUser)
                    <flux:card class="overflow-hidden rounded-2xl! p-0!">
                        <div class="flex items-center gap-4 border-b border-zinc-100 p-6 dark:border-zinc-700"><flux:avatar size="lg" :initials="$user->initials()" /><div class="min-w-0"><flux:heading size="lg">{{ $user->name }}</flux:heading><p class="break-all text-sm text-zinc-500">{{ $user->email }}</p><span class="text-xs font-mono text-teal-700 dark:text-teal-300">{{ $user->player_code }}</span></div></div>
                        <div class="space-y-6 p-5 sm:p-6">
                            <div class="flex flex-wrap gap-2"><flux:badge size="sm" :color="$user->hasVerifiedEmail() ? 'teal' : 'amber'">{{ $user->hasVerifiedEmail() ? __('Email verified') : __('Email not verified') }}</flux:badge><flux:badge size="sm" :color="match ($user->bgg_collection_status) { BggCollectionStatus::Ready => 'teal', BggCollectionStatus::Failed => 'red', BggCollectionStatus::NotImported => 'zinc', default => 'amber' }">{{ __('Collection import:') }} {{ $user->bgg_collection_status->value }}</flux:badge></div>
                            <dl class="grid gap-5 sm:grid-cols-2"><div><dt class="text-xs text-zinc-500">{{ __('BGG username') }}</dt><dd class="mt-1 break-words text-sm font-medium">{{ $user->bgg_username ?? __('Not set') }}</dd></div><div><dt class="text-xs text-zinc-500">{{ __('Last successful import') }}</dt><dd class="mt-1 text-sm font-medium">{{ $user->bgg_collection_synced_at?->diffForHumans() ?? __('Never') }}</dd></div><div class="sm:col-span-2"><dt class="text-xs text-zinc-500">{{ __('Import requested') }}</dt><dd class="mt-1 text-sm font-medium">{{ $user->bgg_collection_requested_at?->format('M j, Y · g:i A') ?? __('Never') }}</dd></div></dl>
                            @if ($user->bgg_collection_error)<flux:callout variant="warning" icon="exclamation-triangle">{{ $user->bgg_collection_error }}</flux:callout>@endif
                            <div class="rounded-2xl border border-teal-100 bg-teal-50/70 p-4 dark:border-teal-900 dark:bg-teal-950/40"><flux:heading>{{ __('Keep their collection. Clear the roadblock.') }}</flux:heading><flux:text class="mt-2" size="sm">{{ __('Reset clears an unfinished import and invalidates its old jobs. Retry starts a fresh import. Saved games stay in place until an import succeeds.') }}</flux:text></div>
                            <flux:textarea wire:model="recoveryReason" :label="__('Why are you making this change?')" rows="2" maxlength="500" placeholder="For example: import stalled after a worker restart." />
                            <flux:error name="reason" /><flux:error name="recovery" /><flux:error name="collection" /><flux:error name="bggUsername" /><flux:error name="operation" />
                            <div class="flex flex-wrap gap-3"><flux:button wire:click="recoverImport('reset')" wire:confirm="{{ __('Reset this user’s unfinished import? Existing jobs will be invalidated; their saved collection will be preserved.') }}" wire:loading.attr="disabled">{{ __('Reset unfinished import') }}</flux:button><flux:button variant="primary" icon="arrow-path" wire:click="recoverImport('retry')" wire:confirm="{{ __('Replace this user’s current import with a fresh queued import?') }}" wire:loading.attr="disabled">{{ __('Retry collection import') }}</flux:button></div>
                            <p class="text-xs text-zinc-500">{{ __('Retries need a running queue worker and configured BGG access. Changes and your reason are recorded in Activity.') }}</p>
                        </div>
                    </flux:card>
                @else
                    <div class="flex min-h-96 flex-col items-center justify-center rounded-2xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-700"><span class="mb-5 flex size-16 items-center justify-center rounded-2xl bg-orange-50 text-orange-700 dark:bg-orange-950 dark:text-orange-300"><flux:icon.user-circle class="size-8" /></span><flux:heading size="lg">{{ __('Help someone get back to playing.') }}</flux:heading><flux:text class="mt-2 max-w-sm">{{ __('Choose a person to inspect their import. Failed imports and requests waiting more than 15 minutes appear on the left.') }}</flux:text></div>
                @endif
            </div>
        </div>
    @elseif ($workspace === 'activity')
        <div class="space-y-5">
            <div><flux:heading size="lg">{{ __('Admin audit history') }}</flux:heading><flux:text class="mt-1">{{ __('Who changed what, and why. Internal notes stay here.') }}</flux:text></div>
            <flux:card class="rounded-2xl! p-0!">
                @forelse ($this->auditLogs as $log)
                    <div wire:key="activity-{{ $log->id }}" class="flex gap-4 border-b border-zinc-100 p-5 last:border-0 sm:p-6 dark:border-zinc-700"><span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-teal-50 text-teal-700 dark:bg-teal-950 dark:text-teal-300"><flux:icon :name="str_starts_with($log->action, 'import_') ? 'arrow-path' : 'document-text'" class="size-5" /></span><div class="min-w-0 flex-1 space-y-2"><div class="flex flex-wrap items-center justify-between gap-2"><flux:heading>{{ $log->label() }}</flux:heading><span class="text-xs text-zinc-500">{{ $log->created_at->diffForHumans() }}</span></div><p class="text-sm text-zinc-500">{{ $log->actor?->name ?? __('Artisan / deleted admin') }} <span aria-hidden="true">→</span> {{ $log->user?->name ?? __('Deleted account') }}@if ($log->support_request_id) · {{ __('Request') }} #{{ $log->support_request_id }}@endif</p><p class="break-words rounded-xl bg-canvas px-3 py-2 text-sm leading-relaxed dark:bg-zinc-800">{{ $log->reason }}</p>@if ($log->details)<details class="text-xs text-zinc-500"><summary class="cursor-pointer">{{ __('Change details') }}</summary><pre class="mt-2 overflow-x-auto whitespace-pre-wrap break-all">{{ json_encode($log->details, JSON_PRETTY_PRINT) }}</pre></details>@endif</div></div>
                @empty
                    <div class="p-12 text-center"><flux:icon.clock class="mx-auto mb-4 size-8 text-teal-600" /><flux:heading>{{ __('A fresh start.') }}</flux:heading><flux:text class="mt-2">{{ __('Status changes and recovery actions will appear here.') }}</flux:text></div>
                @endforelse
            </flux:card>
            <flux:pagination :paginator="$this->auditLogs" />
        </div>
    @endif
</section>
