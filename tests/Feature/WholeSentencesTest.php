<?php

namespace Tests\Feature;

use App\Enums\ComponentStatus;
use App\Enums\UserRole;
use App\Models\Check;
use App\Models\Component;
use App\Models\ComponentGroup;
use App\Models\Incident;
use App\Models\Setting;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Localization;
use App\Services\PageDeletion;
use App\Services\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\Support\GrantsBrandPack;
use Tests\TestCase;

/** Texts that were glued together from loose words, or never went through a translation at all. */
class WholeSentencesTest extends TestCase
{
    use GrantsBrandPack, RefreshDatabase;

    private function admin(string $locale = 'en'): User
    {
        return User::factory()->create(['role' => UserRole::Admin, 'locale' => $locale]);
    }

    public function test_no_template_puts_bare_english_around_a_value_in_a_label_or_question(): void
    {
        $found = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            preg_match_all('/(?:data-confirm(?:-title|-action)?|aria-label|title)="[A-Z][a-z]+ [^"]*\{\{[^"]*"/', $file->getContents(), $hits);
            foreach ($hits[0] as $hit) {
                $found[] = $file->getRelativePathname().': '.$hit;
            }
        }

        $this->assertSame([], $found);
    }

    public function test_the_questions_before_a_delete_follow_the_language_of_the_reader(): void
    {
        $component = Component::create(['name' => 'Webshop', 'status' => ComponentStatus::MajorOutage]);
        $incident = Incident::create(['name' => 'Storing', 'status' => 1, 'impact' => 'critical', 'occurred_at' => now()]);
        $incident->components()->attach($component->id, ['status' => ComponentStatus::MajorOutage->value]);
        $admin = $this->admin('nl');

        $this->actingAs($admin)->get('/admin/incidents')->assertOk()
            ->assertSee('data-confirm-title="Storing verwijderen?"', false)
            ->assertSee('data-confirm-title="Storing oplossen?"', false)
            ->assertSee('Kritieke impact')
            ->assertDontSee('It disappears from the public page')
            ->assertDontSee('Posts a closing update');

        $this->actingAs($admin)->get(route('admin.overview'))->assertOk()
            ->assertSee('Getroffen: Webshop.')
            ->assertSee('0 van 1 componenten werken volledig.')
            ->assertSee('content:"Goed om te weten"', false)
            ->assertDontSee('No data')
            ->assertDontSee('affected');

        $this->actingAs($admin)->get('/admin/components')->assertOk()
            ->assertSee('data-confirm-title="Webshop verwijderen?"', false)
            ->assertDontSee('This cannot be undone');
    }

    public function test_an_empty_service_is_not_said_to_have_a_component(): void
    {
        ComponentGroup::create(['name' => 'Leeg']);

        // French counts zero as one, so a plural sentence alone would be wrong there.
        $this->actingAs($this->admin('fr'))->get('/admin/services')->assertOk()
            ->assertSee('Il ne contient aucun composant')->assertDontSee('Son composant');
    }

    public function test_the_update_dialog_speaks_the_language_of_the_reader(): void
    {
        $this->actingAs($this->admin('de'))->get('/admin/updates')->assertOk()
            ->assertSee('Release herunterladen', false)
            ->assertDontSee('Pharos keeps the newest');
    }

    public function test_the_summary_of_a_page_delete_is_translated(): void
    {
        app()->setLocale('nl');

        $this->assertSame('4 diensten, 12 incidenten en 1 abonnee', PageDeletion::summary(['services' => 4, 'incidents' => 12, 'subscribers' => 1]));
    }

    public function test_the_reset_question_names_the_template_on_screen(): void
    {
        $this->grantBrandPack(); // without it there is nothing to reset

        $this->actingAs($this->admin())->get('/admin/mail-templates?template=incident_opened')->assertOk()
            ->assertSee('data-confirm-title="Reset “Incident opened” to the default?"', false);
    }

    public function test_the_cachet_preview_names_its_rows_like_the_rest_of_the_admin(): void
    {
        $export = json_encode(['groups' => [['id' => 1, 'name' => 'Web', 'visible' => 1]], 'components' => [], 'incidents' => [], 'subscribers' => []]);

        $this->actingAs($this->admin())->post('/admin/integrations/cachet/preview', ['export' => UploadedFile::fake()->createWithContent('cachet.json', (string) $export)])
            ->assertOk()->assertSee('<td>Services</td>', false)->assertSee('<td>Subscribers</td>', false)->assertDontSee('<td>groups</td>', false);
    }

    public function test_a_wrong_sign_in_code_is_explained_in_the_language_of_its_owner(): void
    {
        $user = $this->admin('nl');
        $user->forceFill(['totp_secret' => app(Totp::class)->secret(), 'totp_confirmed_at' => now(), 'password' => bcrypt('correct-horse-battery')])->save();

        $this->post('/admin/login', ['email' => $user->email, 'password' => 'correct-horse-battery']);
        $this->get('/admin/two-factor')->assertOk()->assertSee('lang="nl"', false);
        $this->post('/admin/two-factor', ['code' => '000000'])->assertSessionHasErrors(['code' => 'Die code klopte niet.']);
    }

    public function test_reports_and_preferences_follow_the_order_of_the_status_page(): void
    {
        $second = ComponentGroup::create(['name' => 'Mail', 'position' => 2]);
        $first = ComponentGroup::create(['name' => 'Web', 'position' => 1]);
        Component::create(['name' => 'Mail one', 'component_group_id' => $second->id, 'position' => 0]);
        Component::create(['name' => 'Web two', 'component_group_id' => $first->id, 'position' => 1]);
        Component::create(['name' => 'Web one', 'component_group_id' => $first->id, 'position' => 0]);
        Component::create(['name' => 'Loose', 'position' => 5]);
        $order = ['Loose', 'Web one', 'Web two', 'Mail one'];
        $admin = $this->admin(); // without an account the status page sends you to the installer

        $this->get('/')->assertOk()->assertSeeInOrder($order);
        $this->get('/reports')->assertOk()->assertSeeInOrder($order);
        $this->actingAs($admin)->get('/admin/reports')->assertOk()->assertSeeInOrder($order);

        $subscriber = Subscriber::create(['email' => 'ada@example.com', 'verified_at' => now(), 'token' => Subscriber::freshToken()]);
        $this->get($subscriber->preferencesUrl())->assertOk()->assertSeeInOrder($order);
    }

    public function test_a_component_without_public_uptime_stays_out_of_the_public_report_only(): void
    {
        Component::create(['name' => 'Webshop']);
        $quiet = Component::create(['name' => 'Batch jobs', 'show_uptime' => false]);

        $this->get('/reports')->assertOk()->assertSee('Webshop')->assertDontSee('Batch jobs');
        $this->get('/reports.csv')->assertOk()->assertSee('Webshop')->assertDontSee('Batch jobs');
        $this->actingAs($this->admin())->get('/admin/reports')->assertOk()->assertSee('Batch jobs');

        // Switched back on, the cached file must not keep it out.
        $quiet->update(['show_uptime' => true]);
        $this->get('/reports.csv')->assertOk()->assertSee('Batch jobs');
    }

    public function test_a_badge_is_round_on_both_sides(): void
    {
        $component = Component::create(['name' => 'Webshop']);

        $svg = simplexml_load_string((string) $this->get('/badges/components/'.$component->id.'.svg')->assertOk()->getContent());
        $this->assertSame('4', (string) $svg->a->clipPath->rect['rx']);
        $this->assertSame('url(#r)', (string) $svg->a->g[0]['clip-path']);
    }

    /**
     * A sentence built from loose pieces cannot be translated: each language
     * needs its own word order around the value. The pieces looked like
     * __('Released ').$date, __('Hi').' '.$name, or a value between two keys.
     */
    public function test_no_sentence_is_glued_together_from_loose_pieces(): void
    {
        $patterns = [
            // A key with words that starts or ends halfway a sentence: '. Save', 'Setup ·', 'Released '.
            'edge' => "/(?:__|trans_choice)\\(\\s*'(?=[^']*\\pL)(?:[\\s,.;·)][^']*|[^']*?[\\s(·])'/u",
            // A key glued to a value: __('Released ').$date, $count.__(' down').
            'concat' => "/(?:__|trans_choice)\\('(?:[^'\\\\]|\\\\.)*'(?:,[^()]*(?:\\([^()]*\\)[^()]*)*)?\\)\\s*\\.\\s*(?:'\\s'\\s*\\.\\s*)?\\$|\\$[\\w>\\[\\]'-]+\\s*\\.\\s*(?:'\\s'\\s*\\.\\s*)?__\\(/u",
            // English with a value inside, which no language file can reach: "Component {$name} saved.".
            'interpolated' => '/"(?:(?:\\\\"|[A-Z])(?:[^"\\\\\n]|\\\\.)*\{\$|\{\$[^}"]+\} [a-z])/',
            // English glued to a value: 'Test email failed: '.$e->getMessage().
            'joined' => "/'[A-Z][^'\\n]*'\\s*\\.\\s*[\\$(]/",
            // A value between two keys in Blade: {{ __('Page') }} {{ $n }} {{ __('of') }}.
            'sandwich' => '/__\\(\'[^\']+\'\\)\\s*\\}\\}\\s*\\{\\{(?:(?!__\\()[^}])+\\}\\}\\s*\\{\\{\\s*__\\(/u',
        ];
        // Lists end in a translated " and ": that is a list, not a sentence.
        $lists = "->join(', ', __(' and '))";
        // Machine formats and log lines, not text for a reader.
        $allowed = [
            "app/Http/Controllers/Admin/FeedbackController.php joined 'Pharos/'.$",
            "app/Http/Controllers/Admin/FeedbackController.php joined 'Feedback could not be sent: '.$",
            "app/Http/Controllers/PublicFeatures/SecurityTxtController.php joined 'Contact: '.(",
        ];

        $files = [...File::allFiles(resource_path('views')), ...File::allFiles(app_path('Http')), ...File::allFiles(app_path('Mail'))];
        $found = [];
        foreach ($files as $file) {
            $source = str_replace($lists, '', $file->getContents());
            $path = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
            foreach ($patterns as $name => $pattern) {
                preg_match_all($pattern, $source, $hits);
                foreach ($hits[0] as $hit) {
                    $found[] = $path.' '.$name.' '.$hit;
                }
            }
        }

        $this->assertSame([], array_values(array_diff($found, $allowed)));
    }

    /** Every language has every key, with the same :placeholders, the same tags and the same plural forms. */
    public function test_every_language_has_every_sentence_with_the_same_values(): void
    {
        $values = function (string $text): array {
            preg_match_all('/(?<![\\w:]):[a-z][a-z_]*/', $text, $placeholders);
            preg_match_all('/<\\/?([a-z]+)\\b/i', $text, $tags);
            $found = [array_unique($placeholders[0]), array_unique(array_map('strtolower', $tags[1])), substr_count($text, '|')];
            sort($found[0]);
            sort($found[1]);

            return $found;
        };
        $english = json_decode((string) file_get_contents(lang_path('en.json')), true, flags: JSON_THROW_ON_ERROR);
        $wrong = [];

        foreach (array_diff(array_keys(Localization::LANGUAGES), ['en']) as $locale) {
            $lines = json_decode((string) file_get_contents(lang_path($locale.'.json')), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([], array_keys(array_diff_key($english, $lines)), $locale.' misses keys');
            $this->assertSame([], array_keys(array_diff_key($lines, $english)), $locale.' has keys English does not');
            foreach ($lines as $key => $line) {
                if ($values($key) !== $values($line)) {
                    $wrong[] = $locale.': '.$key;
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_the_stalled_scheduler_is_one_sentence_in_dutch(): void
    {
        $this->freezeTime();
        $component = Component::create(['name' => 'web-01', 'source' => 'check']);
        Check::create(['component_id' => $component->id, 'type' => 'http', 'target' => 'https://example.net/']);
        Setting::put('checks.last_run_at', now()->subMinutes(7)->toIso8601String());
        $status = (string) tempnam(sys_get_temp_dir(), 'pharos-status');
        file_put_contents($status, json_encode(['host' => 'docker', 'version' => '1.5.5']));
        config(['pharos.update.status_file' => $status]);

        try {
            $this->actingAs($this->admin('nl'))->get('/admin/components')->assertOk()
                ->assertSee('De taakplanner draaide voor het laatst 7 minuten geleden. Hij hoort elke minuut te draaien.')
                ->assertSee('Op Docker draaien de controles in de scheduler container.')
                ->assertSee('Gecontroleerd door Pharos · HTTP')
                ->assertSee('1 gecontroleerd door Pharos, 0 extern gemeld')
                ->assertSee('1 component in totaal')
                ->assertDontSee('It should run every minute');
        } finally {
            @unlink($status);
        }
    }
}
