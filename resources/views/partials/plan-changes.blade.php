{{-- What changes between the plan an installation has and the one it asks for; $rows from LicencePlan::changes(). --}}
<dl>
  @foreach ($rows as $row)
    <div>
      <dt class="lbl">{{ __($row['label']) }}</dt>
      <dd class="{{ $row['from'] === $row['to'] ? 'same' : '' }}"><s>{{ __($row['from']) }}</s><i aria-hidden="true">→</i><b>{{ __($row['to']) }}</b></dd>
    </div>
  @endforeach
</dl>
