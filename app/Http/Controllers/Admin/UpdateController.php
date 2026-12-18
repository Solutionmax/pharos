<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use App\Services\HostUpdater;
use App\Services\SelfUpdater;
use App\Services\UpdateNotice;
use App\Services\Updater;
use App\Support\Bytes;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class UpdateController extends Controller
{
    public function __construct(protected Updater $updater, protected SelfUpdater $selfUpdater, protected UpdateNotice $notice, protected HostUpdater $hostUpdater) {}

    public function index(Request $request)
    {
        if ($request->boolean('refresh')) {
            // Redirect so the ?refresh=1 URL cannot be bookmarked or reloaded
            // into a fresh request each time.
            $check = $this->updater->lastCheck(fresh: true);

            return redirect()->route('admin.updates')->with('status', $this->checkedMessage($check));
        }

        $check = $this->updater->lastCheck();
        $image = $this->updater->imageVersion();

        return view('admin.updates', [
            'current' => $this->updater->current(),
            'latest' => $check['manifest'],
            'available' => $this->updater->updateAvailable(),
            // Required, recommended or available, and the security block when it applies to this install.
            'notice' => $this->notice->state(),
            'check' => $check,
            'checkedAt' => $check['checked_at'] ? Carbon::parse($check['checked_at']) : null,
            'nextCheckAt' => $check['checked_at'] ? Carbon::parse($check['checked_at'])->addMinutes(Updater::CHECK_INTERVAL_MINUTES) : null,
            'manifestHost' => $this->updater->manifestHost(),
            'autoCheck' => $this->updater->checksAutomatically(),
            'backups' => $this->selfUpdater->backups(),
            'managed' => $this->updater->managed(),
            'managedStatus' => $this->updater->managedStatus(),
            // Docker: the updater service of compose.yaml, when it is there and says it can update.
            'hostUpdater' => $this->updater->hostUpdaterConnected() ? $this->updater->hostUpdater() : null,
            'hostReady' => $this->updater->hostUpdaterReady(),
            'hostProgress' => $this->updater->managed() ? $this->hostUpdater->progress() : null,
            'writable' => $this->selfUpdater->canWrite(),
            'sqlite' => DB::getDriverName() === 'sqlite',
            'versionPinned' => $this->updater->versionIsPinned(),
            // The app was updated past the container image it runs in.
            'olderImage' => $image !== null && version_compare($image, $this->updater->current(), '<') ? $image : null,
        ]);
    }

    protected function checkedMessage(array $check): string
    {
        $available = $check['state'] === 'ok' && $this->updater->updateAvailable();

        return match ($available ? 'available' : $check['state']) {
            'available' => __('Checked just now: :version is available.', ['version' => $check['manifest']['version']]),
            'ok', 'no_release' => __('Checked just now: nothing new.'),
            'unreachable' => __('Checked just now: the release server could not be reached.'),
            'invalid' => __('Checked just now: the release server answered, but the manifest is not signed by our key.'),
            'stale' => __('Checked just now: the release server offered a manifest older than one this installation already accepted, so it was refused.'),
            default => __('Checked just now: checking is switched off.'),
        };
    }

    public function apply(Request $request)
    {
        if ($this->updater->managed()) {
            // The updater service on the host pulls and restarts; this only asks it to.
            // The screen then polls host() until the new version answers.
            $result = $this->hostUpdater->request();

            if ($request->wantsJson()) {
                return response()->json([...$result, 'host' => true], $result['ok'] ? 202 : 422);
            }

            return $result['ok']
                ? redirect()->route('admin.updates')->with('status', $result['message'])
                : back()->withErrors(['update' => $result['message']]);
        }

        // The screen asks for JSON so it can show the steps as they happen; the
        // plain form post (no JS) still gets the redirect and the flash.
        $result = $this->selfUpdater->apply();

        if ($request->wantsJson()) {
            return response()->json($result, $result['ok'] ? 200 : 422);
        }

        return $result['ok']
            ? redirect()->route('admin.updates')->with('status', $result['message'])
            : back()->withErrors(['update' => $result['message']]);
    }

    /** A backup on demand: before a manual change, or just because it has been a while. */
    public function backup(Request $request)
    {
        if ($refused = $this->refuseInContainer($request)) {
            return $refused;
        }

        // The screen asks for JSON so it can show the progress bar; the plain
        // form post (no JS) still gets the redirect and the flash.
        try {
            $backup = $this->selfUpdater->backupCurrent();
        } catch (\Throwable $e) {
            $message = __('Backup failed: :reason', ['reason' => $e->getMessage()]);

            return $request->wantsJson()
                ? response()->json(['ok' => false, 'message' => $message], 422)
                : back()->withErrors(['backup' => $message]);
        }

        $name = basename($backup);
        $size = Bytes::human($this->selfUpdater->treeSize($backup));
        $pruned = $this->selfUpdater->pruned();
        Audit::record('backup.created', null, array_filter(['name' => $name, 'size' => $size, 'removed' => implode(', ', $pruned)]));

        $message = __('Backup made: :name (:size)', ['name' => $name, 'size' => $size]).($pruned ? ' '.__('Removed the oldest: :names.', ['names' => implode(', ', $pruned)]) : '');

        return $request->wantsJson()
            ? response()->json(['ok' => true, 'name' => $name, 'size' => $size, 'message' => $message])
            : redirect()->route('admin.updates')->with('status', $message);
    }

    /** Polled by the screen while a backup runs. */
    public function progress()
    {
        return response()->json($this->selfUpdater->progress())->header('Cache-Control', 'no-store');
    }

    /** Polled by the screen while the updater service installs a release; answered by whichever version runs. */
    public function host()
    {
        abort_unless($this->updater->managed(), 404);

        return response()->json([...$this->hostUpdater->progress(), 'current' => $this->updater->current()])
            ->header('Cache-Control', 'no-store');
    }

    public function download(string $name)
    {
        abort_if($this->selfUpdater->backupPath($name) === null, 404);

        $zip = $this->selfUpdater->zipBackup($name);
        Audit::record('backup.downloaded', null, ['name' => $name]);

        return response()->download($zip, "{$name}.zip")->deleteFileAfterSend(true);
    }

    /** A kept backup put back over the running install; what it replaces is backed up first. */
    public function rollback(Request $request, string $name)
    {
        if ($refused = $this->refuseInContainer($request)) {
            return $refused;
        }

        abort_if($this->selfUpdater->backupPath($name) === null, 404);

        // Taken before the database is swapped: the account doing this may not
        // exist in the copy being restored, and a user_id that no longer resolves
        // would fail the foreign key — after the rollback already happened.
        $actor = Audit::actor() ?? 'unknown';

        $result = $this->selfUpdater->rollback($name);

        if (! $result['ok']) {
            return $request->wantsJson()
                ? response()->json(['ok' => false, 'message' => $result['message']], 422)
                : back()->withErrors(['rollback' => $result['message']]);
        }

        Audit::recordAs($actor, 'backup.restored', null, ['name' => $name, 'safety' => $result['safety']]);

        // The session store came back with the database, so this session is gone
        // either way. Say it, rather than letting the next click land on a login
        // page with no explanation.
        $message = $result['message'].' You have been signed out because the session store was restored too. Sign in again with the password you had at the time of that backup.';
        // Not Auth::logout(): that fires the logout event, whose audit line carries a
        // user_id that may no longer exist in the restored database.
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Auth::guard()->forgetUser();

        return $request->wantsJson()
            ? response()->json(['ok' => true, 'message' => $message])
            // Not a flash: the session store was just replaced, so a flash would not survive.
            : redirect()->route('admin.login', ['after' => 'rollback']);
    }

    /** In a container the code comes from the image: a copy of it cannot be put back. */
    protected function refuseInContainer(Request $request): mixed
    {
        if (! $this->updater->managed()) {
            return null;
        }

        $message = 'The code of this installation comes from its Docker image, so a copy of it cannot be put back. Keep your data with Remote backups.';

        return $request->wantsJson()
            ? response()->json(['ok' => false, 'message' => $message], 422)
            : back()->withErrors(['backup' => $message]);
    }

    public function destroy(string $name)
    {
        $path = $this->selfUpdater->backupPath($name);
        abort_if($path === null, 404);

        File::deleteDirectory($path);
        Audit::record('backup.deleted', null, ['name' => $name]);

        return redirect()->route('admin.updates')->with('status', __('Backup :name removed.', ['name' => $name]));
    }
}
