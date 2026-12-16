<?php

namespace App\Actions;

use App\Models\Group;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ManageGroupCover
{
    public function save(Group $group, User $actor, UploadedFile $upload): void
    {
        Gate::forUser($actor)->authorize('update', $group->fresh());
        Validator::make(['coverUpload' => $upload], [
            'coverUpload' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=4096,max_height=4096'],
        ])->validate();
        $bytes = $this->process($upload);
        $path = 'groups/covers/'.Str::uuid().'.jpg';
        $disk = Storage::disk(config('groups.image_disk'));
        if (! $disk->put($path, $bytes, ['visibility' => 'private'])) {
            throw ValidationException::withMessages(['coverUpload' => __('The cover could not be saved. Please try again.')]);
        }
        try {
            $oldPath = DB::transaction(function () use ($group, $actor, $path): ?string {
                $locked = Group::query()->lockForUpdate()->findOrFail($group->id);
                Gate::forUser($actor)->authorize('update', $locked);
                $oldPath = $locked->cover_path;
                $locked->cover_path = $path;
                $locked->save();

                return $oldPath;
            });
        } catch (Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }
        if ($oldPath !== null) {
            $disk->delete($oldPath);
        }
    }

    public function remove(Group $group, User $actor): void
    {
        $path = DB::transaction(function () use ($group, $actor): ?string {
            $locked = Group::query()->lockForUpdate()->findOrFail($group->id);
            Gate::forUser($actor)->authorize('update', $locked);
            $path = $locked->cover_path;
            $locked->cover_path = null;
            $locked->save();

            return $path;
        });
        if ($path !== null) {
            Storage::disk(config('groups.image_disk'))->delete($path);
        }
    }

    private function process(UploadedFile $upload): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw ValidationException::withMessages(['coverUpload' => __('Photo processing is unavailable. Please try again later.')]);
        }
        $source = @imagecreatefromstring((string) $upload->get());
        if ($source === false) {
            throw ValidationException::withMessages(['coverUpload' => __('This image could not be processed. Try another JPG, PNG, or WebP image.')]);
        }
        if ($upload->getMimeType() === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($upload->getRealPath());
            $orientation = (int) ($exif['Orientation'] ?? 1);
            if (in_array($orientation, [2, 5, 7], true)) {
                imageflip($source, IMG_FLIP_HORIZONTAL);
            } elseif ($orientation === 4) {
                imageflip($source, IMG_FLIP_VERTICAL);
            }
            $angle = match ($orientation) {
                3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0
            };
            if ($angle !== 0) {
                $rotated = imagerotate($source, $angle, 0);
                if ($rotated !== false) {
                    $source = $rotated;
                }
            }
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $cropWidth = min($width, $height * 16 / 9);
        $cropHeight = $cropWidth * 9 / 16;
        $targetWidth = max(16, (int) min(1280, $cropWidth));
        $targetHeight = max(9, (int) round($targetWidth * 9 / 16));
        $output = imagecreatetruecolor($targetWidth, $targetHeight);
        $background = imagecolorallocate($output, 251, 248, 242);
        if ($background === false) {
            throw ValidationException::withMessages(['coverUpload' => __('This image could not be processed. Try another image.')]);
        }
        imagefill($output, 0, 0, $background);
        imagecopyresampled($output, $source, 0, 0, (int) (($width - $cropWidth) / 2), (int) (($height - $cropHeight) / 2), $targetWidth, $targetHeight, max(1, (int) $cropWidth), max(1, (int) $cropHeight));
        ob_start();
        imagejpeg($output, null, 88);

        return (string) ob_get_clean();
    }
}
