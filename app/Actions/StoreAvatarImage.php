<?php

namespace App\Actions;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class StoreAvatarImage
{
    public function store(string $bytes, string $path): string
    {
        $info = @getimagesizefromstring($bytes);
        if (strlen($bytes) > 2 * 1024 * 1024 || $info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] < 1 || $info[1] < 1 || $info[0] > 2048 || $info[1] > 2048) {
            throw ValidationException::withMessages(['avatarUpload' => __('Choose a JPG, PNG, or WebP photo up to 2 MB and 2048 × 2048 pixels.')]);
        }
        if (! function_exists('imagecreatefromstring')) {
            throw ValidationException::withMessages(['avatarUpload' => __('Photo processing is unavailable. Please try again later.')]);
        }
        if ($info[2] === IMAGETYPE_JPEG && ! str_ends_with(rtrim($bytes, "\0\r\n\t "), "\xff\xd9")) {
            throw ValidationException::withMessages(['avatarUpload' => __('This photo could not be processed. Try another image.')]);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages(['avatarUpload' => __('This photo could not be processed. Try another image.')]);
        }
        $size = min(256, $info[0], $info[1]);
        $output = imagecreatetruecolor($size, $size);
        imagealphablending($output, false);
        imagesavealpha($output, true);
        $side = min($info[0], $info[1]);
        imagecopyresampled($output, $image, 0, 0, (int) (($info[0] - $side) / 2), (int) (($info[1] - $side) / 2), $size, $size, $side, $side);
        ob_start();
        imagepng($output);
        $png = (string) ob_get_clean();
        if (! Storage::disk(config('avatars.disk'))->put($path, $png)) {
            throw ValidationException::withMessages(['avatarUpload' => __('The photo could not be saved. Please try again.')]);
        }

        return $path;
    }
}
