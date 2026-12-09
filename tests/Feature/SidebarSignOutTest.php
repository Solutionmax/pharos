<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Signing out sits next to the name at the foot of the menu, one row instead of two. */
class SidebarSignOutTest extends TestCase
{
    use RefreshDatabase;

    public function test_sign_out_is_an_icon_next_to_the_name(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Ada']);

        $html = $this->actingAs($admin)->get('/admin/profile')->assertOk()->getContent();
        $side = substr($html, strpos($html, '<aside class="side">'));
        $side = substr($side, 0, strpos($side, '</aside>'));

        $this->assertStringContainsString('<div class="whobar">', $side);
        $this->assertMatchesRegularExpression('#<div class="whobar">\s*<a class="whorow".*?</a>\s*<form method="POST" action="[^"]+/admin/logout">.*?<button class="signout" type="submit" title="Sign out" aria-label="Sign out">#s', $side);
        $this->assertStringNotContainsString('Sign out</button>', $side);
    }
}
