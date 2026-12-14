{{-- The classic headline: the ring, the sentence and its facts. --}}
@include('partials.hero.ring')
<div>
  <h1>{{ $hero['headline'] }}</h1>
  @include('partials.hero.facts')
</div>
@include('partials.hero.latest')
@include('partials.hero.next')
