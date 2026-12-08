<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Partner logos: an official file in public/brand/partners is shown unaltered
 * (full colour, no recolouring, as the brand guidelines ask); without one the
 * tile falls back to letters instead of a homemade logo.
 */
class BrandMarkTest extends TestCase
{
    public function test_an_official_partner_file_is_shown_unaltered(): void
    {
        $html = view('partials.brand-mark', ['mark' => 'teams'])->render();

        $this->assertStringContainsString('lg-official', $html);
        $this->assertMatchesRegularExpression('#<img src="[^"]*/brand/partners/teams\.svg\?v=\w+" alt=""#', $html);
    }

    public function test_every_official_partner_file_is_used(): void
    {
        foreach (['slack', 'teams', 'pushover'] as $mark) {
            $html = view('partials.brand-mark', ['mark' => $mark])->render();
            $this->assertStringContainsString("brand/partners/{$mark}.svg", $html, $mark);
            $this->assertStringContainsString('lg-official', $html, $mark);
        }
    }

    /** Pushover asks for its own file, unchanged: no other colours, nothing added, hosted here. */
    public function test_the_pushover_file_is_the_published_round_logo(): void
    {
        $svg = (string) file_get_contents(public_path('brand/partners/pushover.svg'));

        $this->assertStringContainsString('viewBox="0 0 600 600"', $svg);
        $this->assertStringContainsString('rgb(36, 157, 241)', $svg, 'the blue it is published with');
        $this->assertStringNotContainsString('<script', $svg);
    }

    public function test_ntfy_shows_its_glyph_on_its_own_colour(): void
    {
        $html = view('partials.brand-mark', ['mark' => 'ntfy', 'size' => 30])->render();

        $this->assertStringContainsString('class="lg lg-ntfy"', $html);
        $this->assertMatchesRegularExpression('#<svg width="17" height="17" viewBox="0 0 24 24" fill="\#fff"[^>]*><path d="M12\.597 13\.693[^"]+"/></svg>#', $html);
        $this->assertStringNotContainsString('nt<', $html);
        // The tile colour is the one the mark is published with; white on it stays legible.
        $this->assertStringContainsString('.lg-ntfy{background:#317f6f}', (string) file_get_contents(public_path('assets/pharos-ops.css')));
    }

    public function test_a_mark_without_a_glyph_or_a_file_keeps_its_letters(): void
    {
        $html = view('partials.brand-mark', ['mark' => 'generic'])->render();

        $this->assertStringContainsString('class="lg lg-generic"', $html);
        $this->assertStringContainsString('>{ }</span>', $html);
        $this->assertStringNotContainsString('<svg', $html);
    }

    public function test_every_glyph_is_one_path_on_the_24_grid(): void
    {
        foreach (['discord', 'telegram', 'signal', 'ntfy', 'n8n', 'kuma', 'zapier'] as $mark) {
            $html = view('partials.brand-mark', ['mark' => $mark])->render();
            $this->assertSame(1, substr_count($html, '<svg'), $mark);
            $this->assertMatchesRegularExpression('#<path d="[MmLlHhVvCcSsQqTtAaZz0-9 .,-]+"/>#', $html, $mark);
        }
    }
}
