<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BackupDestination;
use App\Models\Setting;
use App\Services\BackupPassphrase;
use App\Services\FallbackCopy;
use App\Services\OutsideWatch;
use App\Services\RemoteBackup;
use App\Services\SafeHttp;
use App\Services\SftpFingerprint;
use Illuminate\Http\Request;

class MonitoringSystemController extends Controller
{
    public function index(OutsideWatch $watch)
    {
        return view('admin.monitoring-system', ['destinations' => BackupDestination::orderBy('name')->get(), 'webEnabled' => Setting::get('cron.web_enabled') === '1', 'cronConfigured' => strlen((string) config('monitoring.web_cron_token')) >= 32, 'passphraseSet' => BackupPassphrase::isSet(), 'fallbackId' => FallbackCopy::destination()?->getKey(), 'watchAddress' => $watch->address(), 'watch' => $watch->status()]);
    }

    /**
     * Where the scheduler checks in after every run; empty turns it off. Validated
     * by hand, like the passphrase: a refused address is never flashed into the session.
     */
    public function outsideWatch(Request $r, OutsideWatch $watch)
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

    /**
     * The passphrase remote archives are encrypted with. Validated by hand, as
     * the destinations are, so a refused value is never flashed into the session.
     */
    public function passphrase(Request $r)
    {
        $validator = validator($r->only(['passphrase', 'passphrase_confirmation']), [
            'passphrase' => ['required', 'string', 'min:'.BackupPassphrase::MIN_LENGTH, 'max:1024', 'confirmed'],
        ], [
            'passphrase.min' => __('Use a backup passphrase of at least :min characters.', ['min' => BackupPassphrase::MIN_LENGTH]),
            'passphrase.confirmed' => __('The two backup passphrases do not match.'),
        ]);
        if ($validator->fails()) {
            return back()->withErrors($validator);
        }
        BackupPassphrase::set((string) $validator->validated()['passphrase']);

        return back()->with('status', __('Backup passphrase saved. Remote archives are encrypted from the next backup on and include .env. Keep the passphrase somewhere else too.'));
    }

    public function removePassphrase()
    {
        BackupPassphrase::set(null);

        return back()->with('status', __('Backup passphrase removed. Remote archives are no longer encrypted and leave .env out.'));
    }

    public function cron(Request $r)
    {
        $r->validate(['enabled' => ['required', 'boolean']]);
        if ($r->boolean('enabled') && strlen((string) config('monitoring.web_cron_token')) < 32) {
            return back()->withErrors(['enabled' => __('Configure a cron credential in the private environment first.')]);
        }Setting::put('cron.web_enabled', $r->boolean('enabled') ? '1' : '0');

        return back()->with('status', __('Web scheduler setting saved.'));
    }

    public function store(Request $r, SafeHttp $safe)
    {
        $input = $r->all();
        $r->replace(collect($input)->except(['password', 'key', 'secret', 'endpoint'])->all());
        $driver = $input['driver'] ?? '';
        $rules = ['name' => 'required|string|max:100', 'driver' => 'required|in:s3,sftp', 'allow_private' => 'sometimes|boolean'];
        if ($driver === 'sftp') {
            $rules += ['host' => 'required|string|max:253|regex:/^[a-zA-Z0-9.:_-]+$/', 'port' => 'nullable|integer|min:1|max:65535', 'username' => 'required|string|max:100', 'password' => 'required|string|max:4096', 'fingerprint' => ['required', 'string', 'max:200', function ($attribute, $value, $fail) {
                if (! SftpFingerprint::valid($value)) {
                    $fail(__('Use a complete SHA256 or SHA512 SSH host fingerprint.'));
                }
            }], 'root' => 'required|string|max:255|starts_with:/'];
        } else {
            $rules += ['endpoint' => ['nullable', 'url:https', 'max:255', function ($attribute, $value, $fail) {
                $parts = parse_url($value);
                if (! is_array($parts) || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []) {
                    $fail(__('Use an HTTPS endpoint without credentials, query strings or fragments.'));
                }
            }], 'region' => 'required|string|max:100|regex:/^[a-z0-9-]+$/', 'bucket' => 'required|string|max:63|regex:/^[a-z0-9][a-z0-9.-]+$/', 'prefix' => 'nullable|string|max:200|regex:/^[a-zA-Z0-9_\/-]*$/', 'key' => 'required|string|max:200', 'secret' => 'required|string|max:4096'];
        }
        $data = validator($input, $rules, ['endpoint.url' => __('Use an HTTPS endpoint, starting with https://.')])->validate();
        try {
            if ($driver === 'sftp') {
                $host = $data['host'];
            } else {
                $host = parse_url($data['endpoint'] ?? 'https://s3.'.$data['region'].'.amazonaws.com', PHP_URL_HOST);
            }($data['allow_private'] ?? false) ? $safe->resolveOwn($host) : $safe->resolve($host);
        } catch (\Throwable $e) {
            return back()->withErrors(['host' => __('That destination is not reachable or allowed.')]);
        }abort_if(BackupDestination::count() >= 10, 422);
        BackupDestination::create(['name' => $data['name'], 'driver' => $driver, 'configuration' => collect($data)->except(['name', 'driver', 'password', 'key', 'secret'])->all(), 'credentials' => collect($data)->only(['password', 'key', 'secret'])->all()]);

        return back()->with('status', __('Backup destination saved.'));
    }

    public function run(BackupDestination $destination, RemoteBackup $backup)
    {
        if (FallbackCopy::holds($destination)) {
            return back()->withErrors(['destination' => __('Used for the fallback copy. Backups do not go here.')]);
        }
        $ok = $backup->run($destination);

        return back()->with('status', $ok ? __('Backup delivered and verified.') : __('Backup failed. Review the destination status.'));
    }

    public function test(BackupDestination $destination, RemoteBackup $backup)
    {
        return back()->with('status', $backup->test($destination)
            ? __('Test passed: Pharos can write to :name.', ['name' => $destination->name])
            : __('Test failed. The reason is on the destination.'));
    }

    public function destroy(BackupDestination $destination)
    {
        $destination->delete();

        return back()->with('status', __('Backup destination removed.'));
    }
}
