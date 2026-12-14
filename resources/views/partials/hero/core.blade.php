{{-- Core: every service on its own line from the status (Hero\CoreScene). The lines are drawn by
     pharos-status.js from where the dots land; without it the list reads on its own. --}}
@php $core = $heroScene; @endphp
<div class="g-lines" aria-hidden="true"></div>
<div class="g-text">
  @include('partials.hero.ring')
  <h1>{{ $hero['headline'] }}</h1>
  @include('partials.hero.facts')
  @include('partials.hero.latest')
</div>
<ul class="g-nodes">
  @foreach ($core['nodes'] as $node)
    <li class="node is-{{ $node['tone'] }}{{ $node['tone'] === 'ok' ? '' : ' hit' }}"><i class="dot"></i><div><b>{{ $node['name'] }}</b>@if ($node['sub'])<small>{{ $node['sub'] }}</small>@endif</div><span class="st">{{ $node['status'] }}</span></li>
  @endforeach
  @if ($core['more'] > 0)
    <li class="node rest"><i class="dot"></i><div><small>@if ($modules['page.show_services'])<a href="#h-days">{{ __(':n more services below', ['n' => $core['more']]) }}</a>@else{{ __(':n more services', ['n' => $core['more']]) }}@endif</small></div></li>
  @endif
  @if ($core['next'])
    <li class="node soon is-m"><i class="dot"></i><div><b><a href="#maintenance-{{ $core['next']['id'] }}">{{ $core['next']['title'] }}</a></b><small>{{ $core['next']['span'] }}</small></div><span class="st"><svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 17v5M9 3h6l-1 6 3 3v2H7v-2l3-3-1-6Z"/></svg><span class="when">{{ $core['next']['when'] }}</span></span></li>
  @endif
</ul>
