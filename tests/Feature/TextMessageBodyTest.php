<?php

namespace Tests\Feature;

use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Setting;
use App\Services\Localization;
use App\Services\TextBody;
use App\Support\Gsm;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** One text is one segment: GSM 7 bit characters, at most 160 of them, with the link whole. */
class TextMessageBodyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://status.example.net']);
        Setting::put('brand.name', 'Northwind Hosting');
    }

    protected function incident(string $name, int $minutes = 134): Incident
    {
        return Incident::create(['name' => $name, 'status' => IncidentStatus::Resolved, 'visibility' => 'public',
            'occurred_at' => now()->subMinutes($minutes), 'resolved_at' => now()]);
    }

    public function test_the_three_texts_read_as_in_the_design(): void
    {
        $incident = $this->incident('Outbound email delayed');
        $body = app(TextBody::class);

        $this->assertSame('Northwind Hosting: you now get a text when an incident is reported, and when it is resolved. Reply STOP to stop.', $body->welcome());
        $this->assertSame("Northwind Hosting: Outbound email delayed. status.example.net/incidents/{$incident->id}", $body->reported($incident));
        $this->assertSame("Northwind Hosting: Resolved after 2 h 14 min: Outbound email delayed. status.example.net/incidents/{$incident->id}", $body->resolved($incident));
        $this->assertStringContainsString('123456', $body->code('123456'));
    }

    public function test_a_long_title_is_shortened_and_the_link_stays_whole(): void
    {
        $incident = $this->incident(str_repeat('Outbound email from every server in the north rack is delayed ', 4));

        foreach (['reported', 'resolved'] as $kind) {
            $text = app(TextBody::class)->{$kind}($incident);
            $this->assertLessThanOrEqual(160, Gsm::length($text));
            $this->assertStringEndsWith("... status.example.net/incidents/{$incident->id}", $text);
            $this->assertStringContainsString('Outbound email from every server', $text);
        }
    }

    public function test_a_long_page_name_leaves_room_for_the_title(): void
    {
        Setting::put('brand.name', str_repeat('Very Long Company Name ', 10));
        $incident = $this->incident('Outbound email delayed');

        foreach (Localization::LANGUAGES as $locale => $label) {
            Setting::put('page.locale', $locale);
            foreach ([app(TextBody::class)->welcome(), app(TextBody::class)->reported($incident), app(TextBody::class)->resolved($incident), app(TextBody::class)->code('123456')] as $text) {
                $this->assertLessThanOrEqual(160, Gsm::length($text), $locale);
            }
            $this->assertStringContainsString('Outbound email', app(TextBody::class)->resolved($incident));
            $this->assertStringContainsString('STOP', app(TextBody::class)->welcome());
        }
    }

    public function test_a_link_that_leaves_no_room_is_left_out_rather_than_cut(): void
    {
        config(['app.url' => 'https://status.example.net/'.str_repeat('a', 170)]);
        $incident = $this->incident('Outbound email delayed');

        $this->assertSame('Northwind Hosting: Outbound email delayed.', app(TextBody::class)->reported($incident));
    }

    #[DataProvider('characters')]
    public function test_only_gsm_characters_go_out(string $typed, string $sent): void
    {
        $this->assertSame($sent, Gsm::clean($typed));
    }

    public static function characters(): array
    {
        return [
            'in the alphabet' => ['Größe à è é ñ @ £ Ø', 'Größe à è é ñ @ £ Ø'],
            'not in it, with a plain neighbour' => ['ça coûte João', 'ca coute Joao'],
            'typographic quotes and dashes' => ["\u{2018}web\u{2019} \u{201C}x\u{201D} a\u{2013}b\u{2026}", '\'web\' "x" a-b...'],
            'a picture is dropped' => ["Down \u{1F525} now", 'Down now'],
            'a line break is a space' => ["one\r\ntwo", 'one two'],
        ];
    }

    public function test_the_extension_table_counts_double(): void
    {
        $this->assertSame(1, Gsm::length('a'));
        $this->assertSame(2, Gsm::length('€'));
        $this->assertSame(4, Gsm::length('[]'));
    }

    #[DataProvider('numbers')]
    public function test_a_number_needs_its_country_code(string $typed, ?string $number): void
    {
        $this->assertSame($number, PhoneNumber::normalize($typed));
    }

    public static function numbers(): array
    {
        return [
            'the 0 of dialling at home' => ['+31 06 1234 5678', '+31612345678'],
            'and written twice' => ['+4900 151 23456789', '+4915123456789'],
            'a 0 that belongs to the number' => ['+225 01 02 03 04 05', '+2250102030405'],
            ['+31 6 12345678', '+31612345678'],
            ['0031 6-1234.5678', '+31612345678'],
            ['+44 (0) 7700 900123', '+447700900123'],
            ['06 12345678', null],
            ['+0612345678', null],
            ['+31 6 123', null],
            ['+31 6 12345678901234', null],
            ['+31 6 12345678 or mail me', null],
            ['', null],
        ];
    }

    public function test_the_country_code_of_a_number(): void
    {
        foreach (['+31612345678' => '+31', '+15551234567' => '+1', '+351912345678' => '+351', '+74951234567' => '+7', '+971501234567' => '+971'] as $number => $code) {
            $this->assertSame($code, PhoneNumber::callingCode($number));
        }
    }

    public function test_only_the_last_four_digits_are_readable(): void
    {
        $columns = PhoneNumber::columns('+31612345678');

        $this->assertSame('5678', $columns['last4']);
        $this->assertSame(64, strlen($columns['phone_key']));
        $this->assertStringNotContainsString('12345678', $columns['phone_key']);
        $this->assertSame('•••• 5678', PhoneNumber::mask('+31612345678'));
    }
}
