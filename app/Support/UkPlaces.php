<?php

namespace App\Support;

class UkPlaces
{
    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $places = json_decode(
            (string) file_get_contents(resource_path('data/uk-places.json')),
            true,
        );

        return is_array($places) ? array_values($places) : [];
    }
}
