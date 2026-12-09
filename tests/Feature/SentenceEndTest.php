<?php

namespace Tests\Feature;

use App\Services\Localization;
use App\Services\StatusTimeline;
use Tests\TestCase;

/** "bisher 1 Min.." and "Gemessen seit 1 Dez..": an abbreviation dot ends the sentence on its own. */
class SentenceEndTest extends TestCase
{
    public function test_an_abbreviation_at_the_end_of_a_sentence_keeps_one_dot(): void
    {
        $this->assertSame('bisher 1 Min.', Localization::run('de', fn () => StatusTimeline::sentence(__(':duration so far.', ['duration' => StatusTimeline::duration(1)]))));
        $this->assertSame('Gemessen seit 1 Dez.', Localization::run('de', fn () => StatusTimeline::sentence(__('Measured since :date.', ['date' => '1 Dez.']))));
        $this->assertSame('1 min so far.', StatusTimeline::sentence(__(':duration so far.', ['duration' => StatusTimeline::duration(1)])));
        $this->assertSame('Wait...', StatusTimeline::sentence('Wait...'));
    }
}
