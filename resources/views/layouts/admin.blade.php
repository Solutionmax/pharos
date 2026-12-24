@php
$branding = app(\App\Services\Branding::class);
// A signed in person's own choice (Profile, Preferences) wins over the installation default.
$adminTheme = in_array(auth()->user()?->theme, \App\Models\User::THEMES, true) ? auth()->user()->theme : $branding->theme();
// Sidebar or top bar: the saved preference; the quick switch in the page head may override it per browser.
$navLayout = in_array(auth()->user()?->nav_layout, \App\Models\User::NAV_LAYOUTS, true) ? auth()->user()->nav_layout : 'sidebar';
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" @if ($adminTheme !== 'system') data-theme="{{ $adminTheme }}" @endif data-layout="{{ $navLayout }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
@include('partials.theme-early', ['theme' => $adminTheme])
@auth @include('partials.layout-early', ['layout' => $navLayout]) @endauth
<meta name="csrf-token" content="{{ csrf_token() }}">
@if (View::hasSection('unbranded'))
<title>@yield('title', 'Admin')</title>
@unless ($branding->creditHidden())<link rel="icon" href="{{ $branding->builtInAssetUrl('pharos-favicon.svg') }}">@endunless
@else
<title>@yield('title', 'Admin') · {{ $branding->name() }}</title>
<link rel="icon" href="{{ $branding->faviconUrl() }}">
@endif
@if ($branding->name() === 'Pharos' && ! $branding->logoUrl())
<link rel="apple-touch-icon" href="{{ $branding->builtInAssetUrl('apple-touch-icon.png') }}">
@endif
<link rel="stylesheet" href="{{ asset('fonts/fonts.css') }}">
@include('partials.tokens')
@include('partials.messages')
<style>
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font-family:var(--sans);font-size:15px;line-height:1.6;-webkit-font-smoothing:antialiased}
h1,h2,h3,h4{margin:0;font-weight:700;letter-spacing:-.02em}
p{margin:0}a{color:inherit}
button,input,select,textarea{font:inherit}
button{color:inherit;background:none;border:0;cursor:pointer}
:focus-visible{outline:2px solid var(--brand);outline-offset:3px;border-radius:6px}
.mono{font-family:var(--mono)}

/* ---------- chrome ---------- */
.shell{display:grid;grid-template-columns:248px minmax(0,1fr);min-height:100vh}
.side{overflow-y:auto;background:var(--card);border-right:1px solid var(--line);padding:18px 12px;display:flex;flex-direction:column;gap:2px;position:sticky;top:0;height:100vh}
/* mobile drawer: on wide screens the topbar, toggle and scrim do not exist */
.topbar{display:none}
.navtoggle{display:none}
.scrim{display:none}
@media(max-width:900px){
  /* ponytail: CSS-only drawer (checkbox + :has). No Escape-to-close; a nav tap or the scrim closes it. */
  .shell{display:block}
  .topbar{display:flex;align-items:center;gap:12px;position:sticky;top:0;z-index:40;
    background:var(--card);border-bottom:1px solid var(--line);padding:9px 14px}
  .navtoggle{appearance:none;-webkit-appearance:none;margin:0;width:40px;height:40px;flex:none;
    border:1px solid var(--line);border-radius:10px;display:grid;place-items:center;
    color:var(--ink-2);background:var(--card)}
  .navtoggle::before{content:"\2630";font-size:19px;line-height:1}
  .navtoggle:checked::before{content:"\2715";font-size:17px}
  .side{position:fixed;top:0;left:0;bottom:0;width:min(82vw,282px);height:100dvh;z-index:50;
    transform:translateX(-100%);transition:transform .22s var(--ease);overflow-y:auto;
    border-right:1px solid var(--line);box-shadow:0 0 40px rgba(0,0,0,.25)}
  .shell:has(.navtoggle:checked) .side{transform:none}
  .scrim{position:fixed;inset:0;z-index:45;background:rgba(0,0,0,.42)}
  .shell:has(.navtoggle:checked) .scrim{display:block}
}
@media(max-width:900px) and (prefers-reduced-motion:reduce){.side{transition:none}}
.side .brand{display:flex;align-items:center;gap:9px;font-weight:800;font-size:16px;letter-spacing:-.025em;padding:8px 10px 20px}
.side .lbl{font-family:var(--mono);font-size:9.5px;letter-spacing:.15em;text-transform:uppercase;color:var(--ink-3);padding:16px 12px 7px}
.nav{position:relative;display:flex;align-items:center;gap:11px;padding:9px 12px;border-radius:10px;font-size:14px;font-weight:500;color:var(--ink-2);text-decoration:none;transition:background .14s var(--ease),color .14s var(--ease)}
.nav svg{flex:none;opacity:.75;transition:opacity .14s}
.nav:hover{background:var(--bg-tint);color:var(--ink)}
.nav:hover svg{opacity:1}
.nav[aria-current="page"]{background:var(--brand-soft);color:var(--brand);font-weight:600}
.nav[aria-current="page"] svg{opacity:1}
/* "off" next to Subscribers: the switch is on that screen, so the item stays. */
.nav .navhint{margin-left:auto;font-family:var(--mono);font-size:9.5px;letter-spacing:.12em;text-transform:uppercase;color:var(--ink-3);background:var(--bg-tint);padding:2px 7px;border-radius:999px}
.nav[aria-current="page"]::before{content:"";position:absolute;left:-12px;top:9px;bottom:9px;width:3px;border-radius:0 3px 3px 0;background:var(--brand)}
.page-tag{display:inline-flex;align-items:center;gap:5px;border-radius:999px;padding:3px 9px;font-size:10px;line-height:1.4;font-weight:700;letter-spacing:.025em;white-space:nowrap;background:var(--tag-bg);color:var(--tag-ink)}
.page-tag::before{content:'';width:5px;height:5px;background:currentColor;border-radius:50%;flex:none}
.page-tag--blue{--tag-bg:#e8f0ff;--tag-ink:#1d4ed8}.page-tag--teal{--tag-bg:#dff5ee;--tag-ink:#0f766e}
.page-tag--violet{--tag-bg:#f0eaff;--tag-ink:#6d28d9}.page-tag--amber{--tag-bg:#fff0ce;--tag-ink:#92400e}
.page-tag--rose{--tag-bg:#ffe5ed;--tag-ink:#be123c}.page-tag--slate{--tag-bg:#e9edf2;--tag-ink:#475569}
.page-menu{min-width:0}
.page-switcher{margin:0 4px 10px;border:1px solid var(--line);border-radius:12px;background:var(--bg-tint);box-shadow:0 2px 5px #10182805}
.page-switcher>summary{padding:12px 10px;align-items:flex-start}
.page-switcher>summary .page-name{font-weight:650;font-size:13px;line-height:1.5}
.page-switcher .page-tag{margin-top:6px}
.page-picker-panel{border-top:1px solid var(--line)}
.page-switcher .page-options{padding:5px;max-height:min(280px,40dvh);overflow-y:auto;overscroll-behavior:contain;scrollbar-width:thin}
.page-switcher .page-options .nav[hidden]{display:none}
.page-title{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere}
.page-search{padding:8px 8px 3px}
.page-search input{width:100%;min-width:0;font:inherit;font-size:12px;padding:8px;border:1px solid var(--line);border-radius:8px;background:var(--card);color:var(--ink)}
.page-search-empty{padding:10px 12px}
.page-menu .page-search-empty[hidden]{display:none}
.page-switcher .page-options .nav{padding:9px 8px}
.page-switcher .nav[aria-current="page"]::before{display:none}
.page-context{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;padding:18px 22px;margin-bottom:20px;border:1px solid var(--line);border-radius:12px;background:var(--bg-tint)}
.page-context h2{font-size:18px;margin:6px 0}.page-context p{font-size:13px;color:var(--ink-3)}
.page-menu>summary{list-style:none;cursor:pointer}
.page-menu>summary::-webkit-details-marker{display:none}
.page-menu>summary::after{content:'⌄';margin-left:auto;flex:none}
.page-menu[open]>summary::after{content:'⌃'}
.page-menu .page-options .nav{font-size:12px;align-items:flex-start}
.page-menu .page-name{min-width:0;overflow-wrap:anywhere}
.page-menu .page-note{display:block;font-size:11px;color:var(--ink-3);font-weight:400}
.side .bottom{margin-top:auto;display:flex;flex-direction:column;gap:2px;padding-top:12px;border-top:1px solid var(--line)}
.dot-new{width:7px;height:7px;border-radius:50%;background:currentColor;color:var(--amber);position:relative;margin-left:auto;flex:none}
/* The dot on Updates takes the colour of the level: red required, amber recommended, blue available. */
.dot-new[data-level=required]{color:var(--red)}.dot-new[data-level=available]{color:var(--blue)}
.whorow{display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:9px;
  text-decoration:none;color:inherit;transition:background .12s ease}
.whorow:hover{background:var(--bg-tint);color:var(--ink)}
.whobar{display:flex;align-items:center;gap:2px}
.whobar .whorow{flex:1;min-width:0}
.signout{flex:none;width:36px;height:36px;display:grid;place-items:center;border:0;border-radius:9px;background:transparent;color:var(--ink-3);cursor:pointer}
.signout:hover{background:var(--bg-tint);color:var(--ink)}
.signout:focus-visible{outline:2px solid var(--brand);outline-offset:-2px}
.whorow:focus-visible{outline:2px solid var(--brand);outline-offset:-2px}
.whorow[aria-current=page]{background:var(--brand-soft)}
.whorow[aria-current=page] .whotext strong{color:var(--brand)}
.avatar{width:28px;height:28px;border-radius:50%;background:var(--brand-soft);color:var(--brand);display:grid;place-items:center;font-size:12.5px;font-weight:700;flex:none}
.whotext{display:flex;flex-direction:column;min-width:0;line-height:1.3}
.whotext strong{font-size:13px;font-weight:600}
.whotext span{font-size:11.5px;color:var(--ink-3);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.main{min-width:0;padding:28px 28px 90px}
@media(max-width:900px){.main{padding:22px 18px 70px}}
.head{display:flex;align-items:flex-start;gap:14px;margin-bottom:22px;flex-wrap:wrap}
.head h1{font-size:24px;letter-spacing:-.03em}
.head .sub{font-size:13.5px;color:var(--ink-3)}
.backlink{display:inline-block;font-size:12.5px;font-weight:600;color:var(--ink-3);text-decoration:none;margin-bottom:3px}
.backlink:hover{color:var(--brand)}
.head .act{margin-left:auto;display:flex;flex-wrap:wrap;gap:9px;align-items:center;padding-top:4px}
.theme-toggle{display:grid;place-items:center;width:36px;height:36px;border-radius:10px;border:1px solid var(--line);color:var(--ink-3);flex:none;transition:.15s var(--ease)}
.theme-toggle:hover{color:var(--ink);border-color:var(--ink-3);background:var(--card)}

/* ---------- stat tiles: a number, not a chart ---------- */
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(168px,1fr));gap:12px;margin-bottom:16px}
.tile{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:15px 17px;display:flex;flex-direction:column;gap:3px;box-shadow:var(--shadow-sm)}
.tile .k{font-family:var(--mono);font-size:9.5px;letter-spacing:.14em;text-transform:uppercase;color:var(--ink-3)}
.tile .v{font-size:26px;font-weight:800;letter-spacing:-.035em;font-variant-numeric:tabular-nums;line-height:1.15}
.tile .n{font-size:12px;color:var(--ink-3)}
.tile.good .v{color:var(--green-ink)}
.tile.warn .v{color:var(--amber-ink)}
.tile.bad .v{color:var(--red-ink)}

/* ---------- status: never colour alone ---------- */
.state-cell{display:flex;align-items:center;gap:8px;white-space:nowrap}
.state-dot{width:8px;height:8px;border-radius:50%;flex:none;background:currentColor;position:relative}
.state-dot::after,.dot-new::after{content:'';position:absolute;inset:0;border-radius:50%;background:currentColor;opacity:.55;animation:pulse 2.2s ease-out infinite}
.state-dot.ok{color:var(--green)}.state-dot.w{color:var(--amber)}
.state-dot.p{color:var(--orange)}.state-dot.b{color:var(--red)}
.state-dot.m{color:var(--blue)}
/* The dot is alive: a ring in its own colour breathes out and fades. Off for reduced motion. */
@keyframes pulse{0%{transform:scale(1);opacity:.55}70%,100%{transform:scale(2.8);opacity:0}}
@media (prefers-reduced-motion:reduce){.state-dot::after,.dot-new::after{animation:none;opacity:0}}
.state-cell .txt{font-size:13px;font-weight:600}

/* ---------- 30-day strip, read next to its own number ---------- */
.strip{display:flex;gap:2px;height:20px;align-items:stretch;width:180px}  /* 30 days at ~4px each; a hover names the day */
.strip span{flex:1;border-radius:1.5px;background:var(--green);opacity:.85}
.strip span.w{background:var(--amber)}.strip span.p{background:var(--orange)}
.strip span.b{background:var(--red)}.strip span.m{background:var(--blue)}
.strip span.unknown{background:var(--unknown)}
@media(max-width:900px){.strip{display:none}}

/* ---------- recent checks: one sliver per run, oldest left ---------- */
.beats{display:flex;gap:3px;height:26px;align-items:stretch;max-width:100%}
.beats .beat{flex:1;min-width:3px;border-radius:2px;background:var(--green);opacity:.85}
.beats .beat.w{background:var(--amber)}.beats .beat.b{background:var(--red)}
.beats .beat.unknown{background:var(--unknown);opacity:.6}
.beats .beat:hover,.beats .beat:focus-visible{opacity:1;outline:none;transform:scaleY(1.12)}
.beats-sum{font-size:12.5px;color:var(--ink-3);margin-top:8px}

/* ---------- pieces ---------- */
.btn{background:var(--brand);color:var(--brand-ink);font-weight:600;font-size:13.5px;padding:9px 18px;border-radius:10px;display:inline-block;text-decoration:none;border:1px solid transparent;white-space:nowrap;box-shadow:var(--shadow-sm);transition:.15s var(--ease)}
.btn:hover{filter:brightness(1.07);transform:translateY(-1px)}
.btn:active{transform:none}
@media (prefers-reduced-motion:reduce){.btn:hover{transform:none}}
.btn:disabled,.btn[aria-disabled=true]{opacity:.55;cursor:wait;box-shadow:none}
.btn.ghost{background:none;color:var(--ink-2);border-color:var(--line)}
.btn.ghost:hover{background:var(--bg-tint);color:var(--ink)}
.flash{background:var(--green-soft);color:var(--green-ink);border-radius:12px;padding:12px 16px;margin-bottom:18px;font-size:13.5px;font-weight:600}
.errors{background:var(--red-soft);color:var(--red-ink);border-radius:12px;padding:12px 16px;margin-bottom:18px;font-size:13.5px}
.alarm{background:var(--amber-soft);color:var(--amber-ink);border:1px solid var(--amber);
  border-radius:12px;padding:13px 16px;margin-bottom:18px;font-size:13.5px;line-height:1.65}
.alarm strong{display:block;color:var(--amber-ink);font-size:14px;margin-bottom:2px}
.alarm code{display:block;margin-top:9px;background:var(--card);border:1px solid var(--line);
  border-radius:8px;padding:9px 12px;font-size:12.5px;color:var(--ink-2);overflow-x:auto}
.errors ul{margin:0;padding-left:18px}
/* Not overflow:hidden — a tooltip has to be able to leave the panel. The two
   things that actually needed clipping do it themselves: .scroll rounds its own
   bottom corners, and nothing else here paints to the edge. */
.panel{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);box-shadow:var(--shadow-sm)}
.panel-hd h3::before{content:"";display:inline-block;width:3px;height:13px;border-radius:2px;background:var(--brand);margin-right:9px;vertical-align:-1px}
.panel+.panel{margin-top:16px}
.panel-hd{display:flex;align-items:center;gap:12px;padding:15px 20px;border-bottom:1px solid var(--line);flex-wrap:wrap}
.panel-hd h3{font-size:14.5px}
.panel-hd .hint{margin-left:auto;font-size:12.5px;color:var(--ink-3)}
.panel-bd{padding:20px;display:flex;flex-direction:column;gap:18px}
.scroll{position:relative;overflow-x:auto;border-radius:0 0 var(--radius) var(--radius)}
table{width:100%;border-collapse:collapse;font-size:14px}
th{position:sticky;top:0;z-index:1;background:var(--card);text-align:left;font-family:var(--mono);font-size:9.5px;letter-spacing:.13em;text-transform:uppercase;color:var(--ink-3);font-weight:500;padding:15px 20px 11px;white-space:nowrap;border-bottom:1px solid var(--line)}
td{padding:14px 20px;border-top:1px solid var(--line);vertical-align:middle}
tbody tr:first-child td{border-top:0}
tbody tr{transition:background .12s var(--ease)}
tbody tr:hover{background:var(--bg-tint)}
td .sub{font-size:12px;color:var(--ink-3)}
td.num{font-family:var(--mono);font-variant-numeric:tabular-nums;color:var(--ink-2);font-size:13px}
.pill{font-size:11.5px;font-weight:700;padding:4px 11px;border-radius:999px;white-space:nowrap;display:inline-block}
.pill.ok{color:var(--green-ink);background:var(--green-soft)}
.pill.w{color:var(--amber-ink);background:var(--amber-soft)}
.pill.p{color:var(--orange-ink);background:var(--orange-soft)}
.pill.b{color:var(--red-ink);background:var(--red-soft)}
.pill.m{color:var(--blue-ink);background:var(--blue-soft)}
.src{font-family:var(--mono);font-size:9.5px;letter-spacing:.09em;text-transform:uppercase;color:var(--ink-3);border:1px solid var(--line);border-radius:5px;padding:2px 7px}
.fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:16px}
.field{display:flex;flex-direction:column;gap:7px}
.field.wide{grid-column:1/-1}
.field label{font-size:12.5px;font-weight:600;color:var(--ink-2)}
.field .help{font-size:12px;color:var(--ink-3)}
/* A group heading inside a panel: quieter than the panel's own title. */
.grouphd{font-size:10.5px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--ink-3);margin:20px 0 10px}
.grouphd:first-child{margin-top:0}
.inline-unit{display:flex;align-items:center;gap:8px;font-size:13px;color:var(--ink-2)}
.inline-unit input{width:110px}
input:not([type]),input[type=text],input[type=search],input[type=tel],input[type=email],input[type=password],input[type=url],input[type=color],input[type=number],input[type=date],input[type=month],input[type=time],input[type=datetime-local],input[type=file],select,textarea{
  font:inherit;font-size:14px;padding:10px 13px;border-radius:10px;border:1px solid var(--line);background:var(--bg-tint);color:var(--ink);width:100%}
input[type=color]{height:40px;padding:3px;cursor:pointer}
input[type=file]{padding:8px 10px;font-size:13px}
textarea{resize:vertical;line-height:1.6}
/* ---- dialog -------------------------------------------------------------
   Native <dialog>: the browser already owns the backdrop, the focus trap and
   Escape, so none of that is written here. --------------------------------- */
dialog.modal{border:0;padding:0;background:transparent;color:var(--ink);
  max-width:430px;width:calc(100% - 32px)}
dialog.modal::backdrop{background:#0a1729;opacity:.5}
dialog.modal .panel{margin:0}
.modal-act{display:flex;gap:9px;align-items:center;margin-top:2px}
.modal-act .btn{flex:none}
.modal-say{font-size:13.5px;line-height:1.6;color:var(--ink-2)}
.modal-say strong{color:var(--ink)}
.btn.danger{background:var(--danger);color:var(--danger-ink);border-color:transparent}
.btn.danger:hover{filter:brightness(1.08)}
.modal-err{font-size:12.5px;color:var(--red-ink);font-weight:500;display:none}

/* A text button that reads as a link but is not one. */
.linkbtn{font-size:12.5px;font-weight:600;color:var(--brand);padding:0;
  text-align:left;align-self:flex-start;border-radius:4px}
.linkbtn:hover{text-decoration:underline}

/* ---- chips ---------------------------------------------------------------
   A chip is two buttons in one pill: the label picks it, the × removes the
   thing itself. Nested buttons are invalid HTML, hence the wrapper. --------- */
.chips{display:flex;flex-wrap:wrap;gap:6px;align-items:center}
.chip{display:inline-flex;align-items:stretch;border-radius:999px;overflow:hidden;
  border:1px solid var(--line);background:var(--bg-tint);
  transition:border-color .15s var(--ease),background .15s var(--ease)}
.chip .pick{font-size:12px;padding:4px 10px;color:var(--ink-2);transition:.15s var(--ease)}
.chip .drop{font-size:13px;line-height:1;padding:4px 8px 5px;color:var(--ink-3);
  border-left:1px solid var(--line)}
.chip:hover{border-color:var(--brand)}
.chip:hover .pick{color:var(--brand)}
.chip .drop:hover{background:var(--danger);color:var(--danger-ink)}
.chip[data-on=true]{border-color:var(--brand);background:var(--brand)}
.chip[data-on=true] .pick{color:var(--brand-ink);font-weight:600}
.chip[data-on=true] .drop{color:#ffffffb3;border-left-color:#ffffff40}
.chips .add{font-size:12px;padding:4px 10px;border-radius:999px;font-weight:600;
  border:1px dashed var(--line);color:var(--brand)}
.chips .add:hover{border-color:var(--brand);background:var(--brand-soft)}

/* ---- label + (i) --------------------------------------------------------
   The bubble anchors to the icon's left edge rather than its centre: these
   sit at the start of a field, and a centred bubble runs off the panel. --- */
.lblrow{display:flex;align-items:center;gap:6px}
.tip{position:relative;display:inline-flex;align-items:center;justify-content:center;
  flex:none;width:15px;height:15px;border-radius:50%;padding:0;cursor:help;
  border:1px solid var(--line);background:var(--bg-tint);color:var(--ink-3);
  font-family:var(--mono);font-size:9.5px;font-weight:500;line-height:1;
  transition:.15s var(--ease)}
.tip:hover,.tip:focus{border-color:var(--brand);background:var(--brand-soft);color:var(--brand)}
.tip-bubble{
  display:none;
  position:absolute;bottom:calc(100% + 10px);left:-7px;
  width:max-content;max-width:250px;
  padding:9px 12px;border-radius:10px;
  background:var(--tip);color:var(--tip-ink);box-shadow:var(--shadow-md);
  font-family:var(--sans);font-size:12.5px;font-weight:400;line-height:1.55;
  letter-spacing:0;text-align:left;text-transform:none;white-space:normal;
  opacity:0;visibility:hidden;pointer-events:none;z-index:30;
  transform:translateY(4px);
  transition:opacity .16s var(--ease),transform .16s var(--ease),visibility .16s}
.tip-bubble::after{content:"";position:absolute;top:100%;left:12px;
  border:5px solid transparent;border-top-color:var(--tip)}
.tip:hover .tip-bubble,.tip:focus .tip-bubble{display:block;opacity:1;visibility:visible;transform:translateY(0)}
@media(max-width:650px){
  .lblrow{position:relative}
  .lblrow .tip{position:static}
  .lblrow .tip-bubble{left:0;max-width:min(250px,100%)}
  .lblrow .tip-bubble::after{display:none}
}
@media (prefers-reduced-motion:reduce){.tip-bubble{transition:none}}

.check{display:flex;align-items:center;gap:10px;font-size:13.5px}
.check input{width:16px;height:16px;accent-color:var(--brand);flex:none}
.switchrow{display:flex;align-items:center;gap:12px;padding:12px 14px;border:1px solid var(--line);border-radius:10px;background:var(--bg-tint);flex-wrap:wrap}
.switchrow .t{display:flex;flex-direction:column;min-width:0}
.switchrow strong{font-size:13.5px}
.switchrow .s{font-size:12.5px;color:var(--ink-3)}
.switchrow .check{margin-left:auto}
.modules{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:10px}
.locked{border:1px dashed var(--line);background:var(--bg-tint);border-radius:12px;padding:16px;display:flex;flex-direction:column;gap:12px}
.pro{font-family:var(--mono);font-size:9.5px;letter-spacing:.1em;text-transform:uppercase;color:var(--brand);border:1px solid var(--brand);border-radius:6px;padding:2px 8px;white-space:nowrap}
.callout{position:relative;border-left:3px solid var(--brand);background:var(--brand-soft);margin-top:22px;padding:14px 18px 12px;border-radius:0 12px 12px 0;font-size:13px;line-height:1.6;color:var(--ink-2);max-width:68ch}
.callout::before{content:{!! json_encode(__('Good to know'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!};display:block;font:600 10.5px/1 var(--mono);letter-spacing:.12em;text-transform:uppercase;color:var(--brand);margin-bottom:8px}
.callout.warn::before{content:'Careful';color:var(--amber)}
.callout p{margin:0 0 8px}.callout p:last-child{margin-bottom:0}
/* Brand previews: the padding sits on the frame, never on the image — an <img> with padding under
   border-box squeezes its own content and stretches a wide logo. The image keeps its ratio. */
.brand-preview{display:inline-flex;align-items:center;justify-content:center;height:64px;min-width:120px;max-width:260px;padding:8px 12px;background:var(--bg-tint);border:1px solid var(--line);border-radius:10px;margin:2px 0 8px}
.brand-preview img{display:block;max-height:100%;max-width:100%;width:auto;height:auto;object-fit:contain}
.brand-preview.dark{background:#0b1b33;border-color:#0b1b33}
.brand-preview.icon{height:48px;min-width:48px;width:48px;padding:6px}

.notes-hidden{display:grid;gap:12px;margin:10px 0 14px}
.notes-page b{font-size:13px}.notes-page b a{color:var(--brand);text-decoration:none}.notes-page b a:hover{text-decoration:underline}
.notes-page ul{list-style:none;margin:4px 0 0;padding:0}
.notes-page li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:6px 0;border-top:1px solid var(--line);font-size:13px;color:var(--ink-2)}
.notes-page li form{margin:0}.notes-page li button{font:inherit;font-size:12px;color:var(--brand);background:none;border:1px solid var(--line);border-radius:7px;padding:3px 9px;cursor:pointer}
.notes-page li button:hover{background:var(--bg-tint)}

.pager{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;font-size:13px;color:var(--ink-2)}
.pager .sub{color:var(--ink-3)}.pager-links{display:flex;gap:8px}.pager [aria-disabled=true]{opacity:.45;pointer-events:none}
.callout b{color:var(--ink)}
.callout.warn{border-left-color:var(--amber);background:color-mix(in oklab,var(--amber) 12%,transparent)}
/* "Got it": the cross sits in the callout's own padding, clear of the eyebrow. */
.callout:has(.callout-x){padding-right:52px}
.callout-x{position:absolute;top:7px;right:8px;width:26px;height:26px;border-radius:50%;display:grid;place-items:center;font-size:18px;line-height:1;color:var(--ink-3);text-decoration:none;transition:.15s var(--ease)}
.callout-x:hover{color:var(--ink);background:var(--bg-tint)}
.callout-x:focus-visible{border-radius:50%;outline-offset:1px}
.callout.gone,.upd.gone,.ov-ready.gone{opacity:0;transform:translateY(-4px);transition:opacity .18s var(--ease),transform .18s var(--ease)}
/* The update banner, one for three levels. Built from what a note already has: the left bar, the soft
   tint, the mono label and the round cross. Red (required) is the default and has no cross. */
.upd{--c:var(--red);--c-soft:var(--red-soft);--c-ink:var(--red-ink);display:flex;align-items:center;gap:16px;
  background:var(--c-soft);border-left:3px solid var(--c);border-radius:0 12px 12px 0;padding:15px 16px 15px 18px;margin-bottom:22px}
.upd.amber{--c:var(--amber);--c-soft:var(--amber-soft);--c-ink:var(--amber-ink)}
.upd.blue{--c:var(--blue);--c-soft:var(--blue-soft);--c-ink:var(--blue-ink)}
.upd-ic{flex:none;width:36px;height:36px;border-radius:50%;display:grid;place-items:center;background:var(--card);color:var(--c-ink);box-shadow:var(--shadow-sm)}
.upd-b{flex:1;min-width:0}
.upd-k{display:block;font:600 10.5px/1 var(--mono);letter-spacing:.12em;text-transform:uppercase;color:var(--c-ink);margin-bottom:7px}
.upd-t{display:block;font-size:14.5px;font-weight:700;letter-spacing:-.01em;color:var(--ink)}
.upd-s{margin:2px 0 0;font-size:13px;line-height:1.55;color:var(--ink-2);overflow-wrap:anywhere}
.upd .btn{flex:none}
.upd .callout-x,.ov-ready header .callout-x{position:static;flex:none}
@media (max-width:640px){.upd{flex-wrap:wrap}.upd-b{flex-basis:calc(100% - 52px)}}
/* A body whose only content was a hidden note must not stay behind as padding. */
.panel-bd:not(:has(*)){display:none}
/* A callout of more than one thought reads as a wall unless the thoughts are split. */
.callout p{margin:0 0 10px}
.callout p:last-child{margin-bottom:0}
.filters{display:flex;gap:10px;padding:14px 20px;border-bottom:1px solid var(--line);background:var(--bg-tint);flex-wrap:wrap;align-items:center}
.filters input[type=text]{flex:1;min-width:200px;background:var(--card)}
.seg{display:flex;border:1px solid var(--line);border-radius:10px;overflow:hidden;background:var(--card)}
.seg a{padding:8px 14px;font-size:12.5px;font-weight:600;color:var(--ink-3);text-decoration:none;border-right:1px solid var(--line)}
.seg a:last-child{border-right:0}
.seg a[aria-current="page"]{background:var(--brand-soft);color:var(--brand)}
/* A .seg used as the page's tabs (Mail templates, Settings). The hint is the
   tab's state in a word — "log", "On" — so you know before you open it. */
.tabs{margin-bottom:16px;flex-wrap:wrap}
.tabs a{display:inline-flex;align-items:center;gap:8px}
.tabhint{font-family:var(--mono);font-size:10px;font-weight:500;letter-spacing:.04em;color:var(--ink-3);
  background:var(--bg-tint);border-radius:999px;padding:1px 7px;max-width:22ch;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tabs a[aria-current="page"] .tabhint{background:var(--card);color:var(--brand)}
.empty{padding:52px 24px;display:flex;flex-direction:column;align-items:center;gap:9px;color:var(--ink-3);font-size:13.5px;text-align:center}
.empty svg{color:var(--ink-3);opacity:.5;margin-bottom:2px}
.empty b{color:var(--ink);font-weight:600;font-size:14.5px}
.empty .btn{margin-top:8px}
.actions{display:flex;gap:9px;flex-wrap:wrap}
.rowacts{display:flex;gap:7px;justify-content:flex-end}
.rowacts a,.rowacts button{font-size:12.5px;font-weight:600;color:var(--ink-2);border:1px solid var(--line);border-radius:8px;padding:5px 11px;text-decoration:none;transition:.13s var(--ease);white-space:nowrap}
.rowacts a:hover{background:var(--bg-tint);color:var(--ink)}
.rowacts button:hover{color:var(--red-ink);border-color:var(--red)}
.copy{display:flex;gap:8px;align-items:center}
.copy code{flex:1;font-family:var(--mono);font-size:12px;background:var(--bg-tint);border:1px solid var(--line);border-radius:8px;padding:9px 12px;overflow-x:auto;white-space:nowrap;color:var(--ink-2)}
pre{margin:0;background:var(--bg-tint);border:1px solid var(--line);border-radius:12px;padding:16px 18px;overflow-x:auto;font-family:var(--mono);font-size:12.5px;line-height:1.7;color:var(--ink-2)}
pre .k{color:var(--brand)}

    /* Markdown: a formatting bar over a plain textarea, and what it produces. */
    .mdbar{display:flex;gap:4px;align-items:center;margin-bottom:6px;flex-wrap:wrap}
    .mdbar button{font:inherit;font-size:12px;line-height:1;padding:5px 9px;border:1px solid var(--line);
      background:var(--bg);color:var(--ink-2);border-radius:6px;cursor:pointer}
    .mdbar button:hover{border-color:var(--brand);color:var(--ink)}
    .mdbar button:focus-visible{outline:2px solid var(--brand);outline-offset:1px}
    .mdbar-hint{font-size:11px;color:var(--ink-3);margin-left:2px}
    .md > :first-child{margin-top:0}
    .md > :last-child{margin-bottom:0}
    .md p{margin:0 0 8px}
    .md ul,.md ol{margin:0 0 8px;padding-left:20px}
    .md li{margin:2px 0}
    .md a{color:var(--brand)}
    .md code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:.92em;
      background:var(--bg-2,rgba(127,127,127,.12));padding:1px 5px;border-radius:4px}
</style>
@stack('head')
@stack('head-assets')
<link rel="stylesheet" href="{{ asset('assets/pharos-v06.css') }}?v={{ @filemtime(public_path('assets/pharos-v06.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/pharos-ui.css') }}?v={{ @filemtime(public_path('assets/pharos-ui.css')) }}">
@if (is_file(public_path('assets/pharos-ops.css')))
<link rel="stylesheet" href="{{ asset('assets/pharos-ops.css') }}?v={{ @filemtime(public_path('assets/pharos-ops.css')) }}">
@endif
{{-- The calm admin (Nov 2026): hairlines instead of cards, the top bar layout. Loads last so it wins. --}}
<link rel="stylesheet" href="{{ asset('assets/pharos-calm.css') }}?v={{ @filemtime(public_path('assets/pharos-calm.css')) }}">
</head>
<body>
{{-- A page that declares itself standalone (the 404) owns the whole canvas, signed in or not. --}}
@php $signedInShell = auth()->check() && ! View::hasSection('standalone'); @endphp
@if ($signedInShell)
@php
  $selectorUser = auth()->user();
  $selectorPages = $selectorUser->isAdmin()
      ? \App\Models\StatusPage::query()->whereNull('archived_at')->orderBy('name')->get()
      : $selectorUser->statusPages()->whereNull('archived_at')->orderBy('name')->get();
  $selectedPageId = app(\App\Services\PageContext::class)->id();
  $selectedPage = $selectorPages->firstWhere('id', $selectedPageId);
  $pageStates = \App\Services\PageStatus::worstByPage();
  $adminMenu = \App\Support\AdminMenu::build(auth()->user(), request());
@endphp
<div class="shell">
  <div class="topbar">
    <input type="checkbox" id="navtoggle" class="navtoggle" aria-label="{{ __('Menu') }}">
    <span class="brand" style="padding:0;font-size:15px">@include('partials.logo', ['size' => 22])</span>
    <button type="button" class="topsearch" data-search-open aria-haspopup="dialog" aria-controls="pharos-search" aria-label="{{ __('Search') }}">@include('partials.icon', ['name' => 'search', 'size' => 18])</button>
  </div>
  <label class="scrim" for="navtoggle" aria-hidden="true"></label>
  @include('partials.nav.topbar')
  <aside class="side">
    <span class="brand">@include('partials.logo', ['size' => 26])</span>

    @include('partials.nav.menu')

    <span class="bottom">
      @include('partials.page-selector', ['viewPages' => true])

      @if (auth()->user()->isAdmin() && config('pharos.feedback_url'))
        <button class="nav" type="button" data-feedback-open aria-haspopup="dialog" aria-controls="feedback-dialog" style="width:100%">@include('partials.icon', ['name' => 'feedback']) {{ __('Feedback') }}</button>
      @endif
      <div class="whobar">
        <a class="whorow" href="{{ route('admin.profile') }}" title="{{ __('Your profile') }}"
           @if(request()->routeIs('admin.profile', 'page.admin.profile')) aria-current="page" @endif>
          <span class="avatar" aria-hidden="true">{{ mb_substr(auth()->user()->name, 0, 1) }}</span>
          <span class="whotext">
            <strong>{{ auth()->user()->name }}</strong>
            <span>{{ auth()->user()->email }}</span>
          </span>
        </a>
        <form method="POST" action="{{ route('admin.logout') }}">@csrf
          <button class="signout" type="submit" title="{{ __('Sign out') }}" aria-label="{{ __('Sign out') }}">@include('partials.icon', ['name' => 'signout'])</button>
        </form>
      </div>
    </span>
  </aside>

  <main class="main">
    @include('partials.update-banner')
    @include('partials.scheduler-warning')
    @if (session('status'))<div class="flash">{{ __(session('status')) }}</div>@endif
    {{-- Pages that show every error inline (Settings) opt out of the global list to avoid saying it twice. --}}
    @if ($errors->any() && ! View::hasSection('own-errors'))<div class="errors"><ul>@foreach ($errors->all() as $error)<li>{{ __($error) }}</li>@endforeach</ul></div>@endif
    @yield('content')
  </main>
</div>
@include('partials.confirm')
@if (auth()->user()->isAdmin() && config('pharos.feedback_url'))
  @include('partials.feedback-dialog')
@endif
@include('partials.daytip')
@include('partials.search-dialog')
{{-- Where a note's dismiss form actually lives; see components/note.blade.php. --}}
@stack('deferred-forms')
<script @nonce>
// Each picker filters only its own already-authorized choices.
document.addEventListener('input', function (event) {
  if (!event.target.matches('[data-page-filter]')) return;
  var menu = event.target.closest('.page-menu');
  var term = event.target.value.trim().toLocaleLowerCase();
  var matches = 0;
  menu.querySelectorAll('[data-page-choice]').forEach(function (link) {
    link.hidden = !link.dataset.pageSearch.toLocaleLowerCase().includes(term);
    if (!link.hidden) matches++;
  });
  menu.querySelector('[data-page-empty]').hidden = matches !== 0;
  menu.querySelector('.page-options').scrollTop = 0;
});

// Sidebar or top bar: flip the attribute the stylesheet reads and remember it for this browser.
document.addEventListener('click', function (event) {
  if (!event.target.closest('[data-layout-toggle]')) return;
  var next = document.documentElement.getAttribute('data-layout') === 'topbar' ? 'sidebar' : 'topbar';
  document.documentElement.setAttribute('data-layout', next);
  try { localStorage.setItem('pharos-layout', next); } catch (e) {}
});

// "Got it" on a note, or the cross on the update banner: tell the server over fetch and take the box away at once.
// Without JavaScript the form around the button posts and the page comes back without it.
document.addEventListener('click', function (event) {
  var btn = event.target.closest('.callout-x');
  if (!btn || !window.fetch) return;
  event.preventDefault();
  var form = btn.form, box = btn.closest('.callout, .upd, .ov-ready');
  fetch(form.action, {method: 'POST', credentials: 'same-origin', headers: {Accept: 'application/json', 'X-CSRF-TOKEN': form.querySelector('[name=_token]').value}}).catch(function () {});
  var atOnce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  box.classList.add('gone');
  setTimeout(function () { box.remove(); }, atOnce ? 0 : 180);
});
</script>
@else
{{-- No wrapper: a signed-out page owns its own canvas, because setup is a
     full-bleed split and a centred column would fight it. --}}
@yield('content')
@endif
@if (session('theme_saved'))
{{-- A saved preference replaces whatever the quick toggles remembered in this browser. --}}
<script @nonce>try { localStorage.removeItem('pharos-theme'); localStorage.removeItem('pharos-layout'); } catch (e) {}
// The early script may have painted the browser's old quick choice; the saved preference wins from here.
document.documentElement.setAttribute('data-layout', @json($navLayout));</script>
@endif
@include('partials.theme-script', ['theme' => $adminTheme])
<script @nonce defer src="{{ asset('assets/pharos-v06.js') }}?v={{ @filemtime(public_path('assets/pharos-v06.js')) }}"></script>
@if ($signedInShell)<script @nonce defer src="{{ asset('assets/pharos-ui.js') }}?v={{ @filemtime(public_path('assets/pharos-ui.js')) }}"></script>
<script @nonce defer src="{{ asset('assets/pharos-search.js') }}?v={{ @filemtime(public_path('assets/pharos-search.js')) }}"></script>@endif
</body>
</html>
