<?php

namespace Tests\Unit;

use App\Services\Branding;
use Tests\TestCase;

/** A brand already called "QA5 Status" is not titled "QA5 Status Status". */
class StatusTitleTest extends TestCase
{
    public function test_status_follows_the_name_once(): void
    {
        $this->assertSame('Acme Status', Branding::withStatus('Acme'));
        $this->assertSame('QA5 Status', Branding::withStatus('QA5 Status'));
        $this->assertSame('acme status', Branding::withStatus('acme status'));
        $this->assertSame('Statusfy Status', Branding::withStatus('Statusfy'));
    }
}
