<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FontTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_chosen_font_is_set_on_the_page(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create());

        $this->get('/settings/appearance')->assertOk()->assertDontSee('dyslexic-font');
        $this->withUnencryptedCookie('font', 'opendyslexic')
            ->get('/settings/appearance')->assertSee('dyslexic-font');
    }

    public function test_the_chosen_text_size_is_set_on_the_page_and_others_ignored(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create());

        $this->withUnencryptedCookie('text_size', 'larger')
            ->get('/settings/appearance')->assertSee('text-scale-larger');
        $this->withUnencryptedCookie('text_size', 'huge" onload="x')
            ->get('/settings/appearance')->assertDontSee('text-scale-');
    }
}
