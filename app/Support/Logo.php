<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class Logo
{
    /**
     * @return array<int, string>
     */
    public static function rules(): array
    {
        return ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:2048'];
    }

    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return '/storage/'.ltrim($path, '/');
    }

    public static function store(Request $request, string $directory): ?string
    {
        if (! $request->hasFile('logo')) {
            return null;
        }

        return $request->file('logo')->store($directory, 'public');
    }

    public static function replace(Request $request, string $directory, ?string $current): ?string
    {
        if (! $request->hasFile('logo')) {
            return $current;
        }

        $path = $request->file('logo')->store($directory, 'public');

        if ($current) {
            Storage::disk('public')->delete($current);
        }

        return $path;
    }
}
