<?php

namespace App\Services;

use App\Models\Profile;
use App\Support\JpegImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Fotos de perfil de las apps. Se guardan en el disco privado (pueden ser
 * fotos de chicos) y se sirven solo a la cuenta dueña del perfil.
 */
class ProfileAvatarService
{
    public const SIZE = 512;

    private const DISK = 'local';

    public function store(Profile $profile, UploadedFile $image): Profile
    {
        $jpeg = JpegImage::square((string) file_get_contents($image->getRealPath()), self::SIZE);
        $path = sprintf('avatars/%d-%s.jpg', $profile->id, Str::random(20));

        Storage::disk(self::DISK)->put($path, $jpeg);
        $this->deleteFile($profile->avatar);

        $profile->avatar = $path;
        $profile->save();

        return $profile;
    }

    public function remove(Profile $profile): Profile
    {
        $this->deleteFile($profile->avatar);
        $profile->avatar = null;
        $profile->save();

        return $profile;
    }

    public function deleteFile(?string $path): void
    {
        if ($path && str_starts_with($path, 'avatars/')) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    public function exists(?string $path): bool
    {
        return $path !== null && str_starts_with($path, 'avatars/') && Storage::disk(self::DISK)->exists($path);
    }

    public function absolutePath(string $path): string
    {
        return Storage::disk(self::DISK)->path($path);
    }
}
