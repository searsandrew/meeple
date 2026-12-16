<?php

namespace App\Http\Controllers;

use App\Models\Group;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GroupCoverController extends Controller
{
    public function __invoke(Group $group): StreamedResponse
    {
        Gate::authorize('view', $group);
        abort_if($group->cover_path === null, 404);
        $disk = Storage::disk(config('groups.image_disk'));
        abort_unless($disk->exists($group->cover_path), 404);

        return $disk->response($group->cover_path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
