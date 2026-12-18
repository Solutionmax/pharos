@php
    // The one cron line is the whole scheduler, and forgetting it is silent:
    // every component keeps the status it was given, the page says all is well,
    // and nothing has been looked at. Only worth saying once a check exists.
    $watching = \App\Models\Check::where('enabled', true)
        ->whereHas('component', fn ($q) => $q->where('enabled', true))
        ->exists();

    $stamp = \App\Models\Setting::get('checks.last_run_at');
    $lastRun = $stamp ? \Illuminate\Support\Carbon::parse($stamp) : null;

    // Five minutes: the scheduler is meant to fire every minute, whether or not
    // any check is due, so anything older than this is a real gap.
    $stalled = $watching && (! $lastRun || $lastRun->lt(now()->subMinutes(5)));
@endphp

@if ($stalled)
  <div class="alarm" role="alert">
    <strong>{{ __('Nothing is being checked.') }}</strong>
    @if ($lastRun)
      {{ __('The scheduler last ran :time. It should run every minute.', ['time' => $lastRun->diffForHumans()]) }}
    @else
      {{ __('The scheduler has never run, so every status on this page is whatever someone typed.') }}
    @endif
    @if (auth()->user()?->isAdmin())
      {{-- On Docker a scheduler container runs schedule:work; cron advice is for shared hosting and zip installs. --}}
      @if (app(\App\Services\Updater::class)->managed())
        {{ __('On Docker the checks run in the scheduler container.') }}
        <span>{!! __('Run :command on the Docker host: the scheduler service should be Up and healthy.', ['command' => '<code>docker compose ps</code>']) !!}
          {!! __('If it is not, start it with :command.', ['command' => '<code>docker compose up -d</code>']) !!}</span>
      @elseif (app(\App\Services\CronSetup::class)->php())
        {{ __('Add this one line to cron:') }}
        <code class="mono">* * * * * {{ app(\App\Services\CronSetup::class)->command() }}</code>
      @else
        <span>{!! __('Ask your host for the versioned CLI PHP path, then run :command with that PHP: it shows the line to add to cron. The web PHP selector does not configure cron.', ['command' => '<code>php artisan pharos:cron</code>']) !!}</span>
      @endif
      @if (\App\Models\Setting::get('checks.last_error'))
        <span>{{ \App\Models\Setting::get('checks.last_error') }}</span>
      @endif
    @else
      <span>{{ __('Ask an installation administrator to restore automatic checks.') }}</span>
    @endif
  </div>
@endif
