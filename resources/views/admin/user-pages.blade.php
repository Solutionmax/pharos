@extends('layouts.admin')
@section('title', __('Page access'))
@section('content')
@include('partials.pagehead', [
  'title' => __('Page access for :name', ['name' => $member->name]),
  'sub' => $member->email.' · '.__('User'),
  'back' => ['url' => route('admin.users'), 'label' => __('Users')],
])
<div class="panel"><div class="panel-bd">
  <form method="POST" action="{{ route('admin.users.pages.update', $member) }}" style="display:grid;gap:20px">
    @csrf @method('PUT')
    @include('admin.partials.user-page-assignments')
    <p class="help">{{ __('Changes take effect immediately, including access through existing API tokens. Installation settings and account management remain restricted to installation administrators.') }}</p>
    <div class="actions">
      <button class="btn" type="submit">{{ __('Save page access') }}</button>
      <a class="btn ghost" href="{{ route('admin.users') }}">{{ __('Cancel') }}</a>
    </div>
  </form>
</div></div>
@endsection
