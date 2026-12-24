<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\LatencyChart;
use App\Services\LatencyHistory;
use App\Services\License;
use App\Services\OutsideWatch;
use App\Support\LicencePlan;
use Illuminate\Http\Request;

class OutsideWatchController extends Controller
{
    public function index(OutsideWatch $watch, License $license)
    {
        $seen = $watch->seen();

        return view('admin.outside-watch', [
            'address' => $watch->address(),
            'watch' => $watch->status(),
            'ours' => $watch->isOurs(),
            'plan' => LicencePlan::read($license),
            'response' => $seen === null ? null : LatencyChart::draw(LatencyHistory::ofPoints($seen['points']), LatencyChart::BARS, $seen['page'],
                $seen['page'].' · '.__('opened every minute from :place', ['place' => $seen['location']]), 60),
        ]);
    }

    /**
     * Where the scheduler checks in after every run; empty turns it off. Validated
     * by hand, like the passphrase: a refused address is never flashed into the session.
     */
    public function save(Request $r, OutsideWatch $watch)
    {
        $validator = validator($r->only('address'), [
            'address' => ['bail', 'nullable', 'string', 'max:2000', 'url:https', function (string $attribute, mixed $value, \Closure $fail) use ($watch) {
                $parts = parse_url($value) ?: [];
                if (isset($parts['user']) || isset($parts['pass'])) {
                    $fail(__('Use an address without a user name or password in it.'));
                } elseif ($parts === [] || ! $watch->mayReach($value)) {
                    $fail(__('The address does not resolve or is not on the public internet.'));
                }
            }],
        ], ['address.url' => __('Use an HTTPS address, starting with https://.')]);
        if ($validator->fails()) {
            return back()->withErrors($validator);
        }
        $watch->save($validator->validated()['address'] ?? null);

        return back()->with('status', $watch->isSet()
            ? __('Outside watch saved. The scheduler checks in after its next run.')
            : __('Outside watch is off. Nothing checks in from here.'));
    }

    public function checkIn(OutsideWatch $watch)
    {
        if (! $watch->isSet()) {
            return back()->withErrors(['address' => __('Save a check in address first.')]);
        }

        // Not a status: that shows as a green "Saved".
        return $watch->checkIn()
            ? back()->with('status', __('Checked in.'))
            : back()->withErrors(['check_in' => __('Check in failed. The reason is under Outside watch.')]);
    }
}
