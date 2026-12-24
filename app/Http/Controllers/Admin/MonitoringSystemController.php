<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BackupDestination;
use App\Models\Setting;
use App\Services\BackupOverview;
use App\Services\BackupPassphrase;
use App\Services\BackupRetention;
use App\Services\FallbackCopy;
use App\Services\OutsideWatch;
use App\Services\RemoteBackup;
use App\Services\SafeHttp;
use App\Services\SftpFingerprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class MonitoringSystemController extends Controller
{
    public function index(OutsideWatch $watch)
    {
        $destinations = BackupDestination::orderBy('name')->get();

        return view('admin.monitoring-system', ['destinations' => $destinations, 'overviews' => $destinations->mapWithKeys(fn (BackupDestination $d) => [$d->getKey() => BackupOverview::of($d)]), 'webEnabled' => Setting::get('cron.web_enabled') === '1', 'cronConfigured' => strlen((string) config('monitoring.web_cron_token')) >= 32, 'passphraseSet' => BackupPassphrase::isSet(), 'fallbackId' => FallbackCopy::destination()?->getKey(), 'watch' => $watch->status()['state']]);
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
        $rules = ['name' => 'required|string|max:100', 'driver' => 'required|in:s3,sftp', 'allow_private' => 'sometimes|boolean', 'keep_days' => ['sometimes', 'integer', Rule::in(BackupRetention::DAYS)]];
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
        BackupDestination::create(['name' => $data['name'], 'driver' => $driver, 'configuration' => collect($data)->except(['name', 'driver', 'password', 'key', 'secret', 'keep_days'])->all(), 'credentials' => collect($data)->only(['password', 'key', 'secret'])->all()] + self::term((int) ($data['keep_days'] ?? 0)));

        return back()->with('status', __('Backup destination saved.'));
    }

    /** How long backups stay at a destination. Nothing goes now: that waits for the next backup that arrives. */
    public function keep(Request $r, BackupDestination $destination)
    {
        $data = $r->validate(['keep_days' => ['required', 'integer', Rule::in(BackupRetention::DAYS)], 'older' => ['sometimes', 'boolean']]);
        $days = (int) $data['keep_days'];
        $older = $days > 0 && $r->boolean('older');
        // Another term does not start over: backups made since the first choice stay ours to remove, and files
        // another Pharos put there since then stay out of it. Only ticking the box moves the line to now.
        $destination->update($days > 0 && $destination->keep_days && (! $older || $destination->keep_older)
            ? ['keep_days' => $days, 'keep_older' => $older]
            : self::term($days, $older));

        return back()->withFragment('bk-'.$destination->getKey())->with('status', $days === 0
            ? __('Saved. Pharos keeps every backup.')
            : __('Saved. Backups older than :days days go after the next backup.', ['days' => $days]));
    }

    /** @return array{keep_days: int|null, keep_since: Carbon|null, keep_older: bool} */
    private static function term(int $days, bool $older = false): array
    {
        return ['keep_days' => $days ?: null, 'keep_since' => $days > 0 ? now() : null, 'keep_older' => $older];
    }

    /** With the script the screen follows the backup and gets the new card as the answer; without it, as ever, a redirect. */
    public function run(Request $r, BackupDestination $destination, RemoteBackup $backup)
    {
        if (FallbackCopy::holds($destination)) {
            return back()->withErrors(['destination' => __('Used for the fallback copy. Backups do not go here.')]);
        }

        // The backup goes on when the reader leaves the page or a proxy stops waiting. Some hosts disable these two.
        foreach (['ignore_user_abort' => true, 'set_time_limit' => 0] as $function => $value) {
            if (function_exists($function)) {
                $function($value);
            }
        }
        $delivered = $backup->run($destination);
        if ($r->expectsJson()) {
            return $this->card($destination);
        }

        return $delivered
            ? back()->with('status', __('Backup delivered and verified.'))
            : back()->withErrors(['destination' => __('Backup failed. Review the destination status.')]);
    }

    /** Where a running backup is, or the finished card once it is done. */
    public function progress(BackupDestination $destination)
    {
        $run = $destination->runs()->running()->latest('id')->first();

        return $run ? response()->json(['running' => true] + $run->progress()) : $this->card($destination);
    }

    private function card(BackupDestination $destination)
    {
        return response()->json(['html' => view('admin.partials.backup-destination', ['destination' => $destination->refresh(), 'o' => BackupOverview::of($destination, fresh: true), 'isFallback' => FallbackCopy::holds($destination), 'passphraseSet' => BackupPassphrase::isSet()])->render()]);
    }

    public function test(BackupDestination $destination, RemoteBackup $backup)
    {
        return $backup->test($destination)
            ? back()->with('status', __('Test passed: Pharos can write to :name.', ['name' => $destination->name]))
            : back()->withErrors(['destination' => __('Test failed. The reason is on the destination.')]);
    }

    public function destroy(BackupDestination $destination)
    {
        $destination->delete();

        return back()->with('status', __('Backup destination removed.'));
    }
}
