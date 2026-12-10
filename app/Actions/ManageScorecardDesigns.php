<?php

namespace App\Actions;

use App\Models\ScorecardComment;
use App\Models\ScorecardTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ManageScorecardDesigns
{
    public function __construct(private ScorecardLayouts $layouts) {}

    /** @param array<string, mixed> $definition */
    public function save(User $author, array $definition, string $description, bool $publish, ?ScorecardTemplate $template = null, ?int $revision = null): ScorecardTemplate
    {
        return DB::transaction(function () use ($author, $definition, $description, $publish, $template, $revision): ScorecardTemplate {
            if ($template !== null) {
                $template = ScorecardTemplate::query()->lockForUpdate()->findOrFail($template->id);
                Gate::forUser($author)->authorize('update', $template);
                if ($revision !== $template->revision) {
                    throw ValidationException::withMessages(['design' => __('This design changed. Reload it before saving your changes.')]);
                }
            }
            $definition = $this->layouts->validate($definition);
            Validator::make(['description' => $description], ['description' => ['nullable', 'string', 'max:3000']])->validate();
            $this->limit($author, 'designs');
            $template ??= new ScorecardTemplate;
            $template->fill(['name' => $definition['name'], 'definition' => $definition, 'description' => trim($description)]);
            $template->author()->associate($author);
            $template->game_name = $definition['gameName'];
            $template->published_at = $publish ? ($template->published_at ?? now()) : null;
            $template->revision = $template->exists ? $template->revision + 1 : 1;
            $template->save();

            return $template;
        }, 5);
    }

    public function copy(ScorecardTemplate $source, User $author): ScorecardTemplate
    {
        return DB::transaction(function () use ($source, $author): ScorecardTemplate {
            $source = ScorecardTemplate::query()->lockForUpdate()->findOrFail($source->id);
            Gate::forUser($author)->authorize('view', $source);
            $this->limit($author, 'designs');
            $copy = new ScorecardTemplate(['name' => mb_substr($source->name, 0, 135).' (copy)', 'definition' => $source->definition, 'description' => $source->description]);
            $definition = $copy->definition;
            $definition['name'] = $copy->name;
            $copy->definition = $definition;
            $copy->author()->associate($author);
            $copy->game_name = $source->game_name;
            $copy->source_id = $source->id;
            $copy->revision = 1;
            $copy->save();

            return $copy;
        }, 5);
    }

    public function rate(ScorecardTemplate $template, User $user, int|string $rating): void
    {
        DB::transaction(function () use ($template, $user, $rating): void {
            $template = ScorecardTemplate::query()->lockForUpdate()->findOrFail($template->id);
            Gate::forUser($user)->authorize('review', $template);
            abort_if($template->user_id === $user->id, 403);
            $data = Validator::make(['rating' => $rating], ['rating' => ['required', 'integer', 'between:1,5']])->validate();
            $this->limit($user, 'reviews');
            $entry = $template->ratings()->firstOrNew(['user_id' => $user->id]);
            $entry->author()->associate($user);
            $entry->fill($data);
            $entry->save();
        }, 5);
    }

    public function comment(ScorecardTemplate $template, User $user, string $body): void
    {
        DB::transaction(function () use ($template, $user, $body): void {
            $template = ScorecardTemplate::query()->lockForUpdate()->findOrFail($template->id);
            Gate::forUser($user)->authorize('review', $template);
            $body = trim($body);
            Validator::make(['body' => $body], ['body' => ['required', 'string', 'max:2000']])->validate();
            $this->limit($user, 'reviews');
            $comment = new ScorecardComment(['body' => $body]);
            $comment->author()->associate($user);
            $template->comments()->save($comment);
        }, 5);
    }

    public function removeComment(ScorecardTemplate $template, User $user, int $commentId): void
    {
        Gate::forUser($user)->authorize('view', $template->fresh());
        $comment = $template->comments()->findOrFail($commentId);
        abort_unless($comment->user_id === $user->id, 403);
        $comment->delete();
    }

    private function limit(User $user, string $kind): void
    {
        $key = 'scorecard-designs:'.$kind.':'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 30)) {
            throw ValidationException::withMessages(['design' => __('Please wait a minute before posting more designs or reviews.')]);
        }
        RateLimiter::hit($key, 60);
    }
}
