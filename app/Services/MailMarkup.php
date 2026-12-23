<?php

namespace App\Services;

/** From rendered Markdown to what a mail client can show: inline styles, or plain text. */
class MailMarkup
{
    /** Ground and ink of a label per tone: the status page's own soft and ink colours (partials/tokens). */
    public const LABELS = [
        'ok' => ['#e6f7ef', '#027a48'], 'w' => ['#fef4e6', '#b54708'], 'p' => ['#fdeee2', '#b34b0c'],
        'b' => ['#fee4e2', '#b42318'], 'm' => ['#e8f1fd', '#175cd3'], 'n' => ['#f2f6fb', '#475467'],
    ];

    /**
     * The first paragraph that is nothing but $text becomes a label with a dot, in the tone's colours.
     * Text inside a sentence is left alone, and so is the plain text alternative: the word says it there.
     */
    public static function label(string $html, string $text, string $tone, string $line): string
    {
        $text = htmlspecialchars(trim($text), ENT_COMPAT | ENT_HTML5, 'UTF-8');
        $at = $text === '' || ! isset(self::LABELS[$tone]) ? false : strpos($html, '<p>'.$text.'</p>');
        if ($at === false) {
            return $html;
        }
        [$ground, $ink] = self::LABELS[$tone];

        return substr_replace(
            $html,
            '<p style="margin:0 0 14px"><span style="display:inline-block;background:'.$ground.';color:'.$ink.';font-size:12.5px;font-weight:700;line-height:1;padding:7px 12px 7px 10px;border-radius:999px">'
                .'<span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:'.$line.';margin-right:7px"></span>'.$text.'</span></p>',
            $at,
            strlen('<p>'.$text.'</p>'),
        );
    }

    /**
     * An opening line with a heading right under it is the head of the mail: the coloured panel at the top
     * of the card. Taken from the body, so the words stay the customer's.
     *
     * @return array{head: ?array{line: string, title: string}, body: string} both as HTML
     */
    public static function head(string $html): array
    {
        if (! preg_match('/\A\s*<p>([^<]+)<\/p>\s*<h1>(.*?)<\/h1>\s*/s', $html, $m)) {
            return ['head' => null, 'body' => $html];
        }

        return ['head' => ['line' => $m[1], 'title' => $m[2]], 'body' => substr($html, strlen($m[0]))];
    }

    /** "Affects **Mail, Website**" on a line of its own is a fact beside the message: smaller, and only the names in ink. */
    public static function fact(string $html, string $names): string
    {
        $names = htmlspecialchars($names, ENT_COMPAT | ENT_HTML5, 'UTF-8');

        return $names === '' ? $html : preg_replace(
            '/<p>([^<]*)<strong>'.preg_quote($names, '/').'<\/strong><\/p>/',
            '<p style="margin:0 0 22px;font-size:14px;color:#667085">$1<strong style="font-weight:600;color:#0e1726">'.addcslashes($names, '\\$').'</strong></p>',
            $html,
        );
    }

    /** Mail clients ignore stylesheets, so every tag carries its own style. */
    /** $line colours the quote rule; the status page colours an incident by its state, and the mail follows. */
    public static function style(string $html, string $accent, ?string $line = null): string
    {
        $line ??= $accent;
        // A paragraph that is nothing but a link becomes a button — the one
        // thing Markdown has no word for.
        $html = preg_replace(
            '/<p><a href="([^"]*)">([^<]*)<\/a><\/p>/',
            '<p style="margin:0 0 18px"><a href="$1" class="btn" style="display:inline-block;background:'.$accent.';color:#ffffff;text-decoration:none;font-weight:600;font-size:15px;line-height:1.2;padding:13px 22px;border-radius:10px">$2</a></p>',
            $html,
        );

        $styles = [
            'h1' => 'margin:0 0 14px;font-size:22px;line-height:1.3;font-weight:700;letter-spacing:-.02em',
            'h2' => 'margin:24px 0 8px;font-size:17px;font-weight:700;letter-spacing:-.02em',
            'h3' => 'margin:24px 0 6px;font-size:16px;font-weight:700',
            'p' => 'margin:0 0 14px',
            'ul' => 'margin:0 0 14px;padding-left:22px',
            'ol' => 'margin:0 0 14px;padding-left:22px',
            'blockquote' => 'margin:0 0 14px;padding:14px 16px;border-left:3px solid '.$line.';background:#f2f6fb;border-radius:0 10px 10px 0',
            'a' => 'color:'.$accent,
            'code' => 'font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:13px;background:#f2f6fb;padding:1px 5px;border-radius:5px',
            'hr' => 'border:0;border-top:1px solid #e8edf4;margin:18px 0',
        ];

        foreach ($styles as $tag => $style) {
            // Only bare tags: the button above already carries its own style.
            $html = preg_replace('/<'.$tag.'(?=[\s>\/])(?![^>]*\bstyle=)/', '<'.$tag.' style="'.$style.'"', $html);
        }

        return $html;
    }

    /** The plain-text alternative. Links go out raw: an &amp; here breaks them in a text-only client. */
    public static function text(string $html): string
    {
        $text = preg_replace_callback('/<a\s[^>]*href="([^"]*)"[^>]*>(.*?)<\/a>/is', function ($m) {
            $label = trim(strip_tags($m[2]));

            return $label === '' || $label === $m[1] ? $m[1] : $label.': '.$m[1];
        }, $html);

        $text = preg_replace('/<br\s*\/?>\n?/i', "\n", $text);
        $text = preg_replace('/<hr\s*\/?>\n?/i', "---\n\n", $text);
        $text = preg_replace('/<li[^>]*>/i', '- ', $text);
        $text = preg_replace('/<\/li>\n?/i', "\n", $text);
        $text = preg_replace('/<\/(?:p|h[1-6]|blockquote|ul|ol|pre|div)>\n?/i', "\n\n", $text);

        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+\n/', "\n", $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }
}
