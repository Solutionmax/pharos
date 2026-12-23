<?php

return [
    'setup_key' => env('PHAROS_SETUP_KEY'),
    // Set at build time from the git tag; never bumped by hand in two places.
    // The number that ships with the code. An update replaces this file, which is
    // how an install learns its new version — .env is deliberately never replaced,
    // so a value pinned there would survive the upgrade and make the same release
    // be offered for ever. The override exists for Docker, where the host owns the
    // image and the app never updates itself.
    'version' => env('PHAROS_VERSION', '1.5.7'),

    // Ed25519 public key, hex. Signs both licence keys and update manifests,
    // with a different purpose field so one can never be replayed as the other.
    //
    // Shipped as the default on purpose: this is the public half, and a customer
    // who has to paste it into .env before their paid key verifies has a broken
    // install that looks like a broken licence. The env var stays so a fork can
    // sign with its own keypair. `?:` rather than env()'s own default: a bare
    // `PHAROS_LICENSE_PUBLIC_KEY=` line left in .env is "" and "" is a value,
    // so the default would never apply and every paid key would be refused.
    'license_public_key' => env('PHAROS_LICENSE_PUBLIC_KEY')
        ?: '68d158ba363853e3b64efa7c2082015d198db31a4a039f05a24d3bbd93308ff2',

    'update' => [
        // Where the signed manifest lives. Empty switches update checking off.
        'manifest_url' => env('PHAROS_UPDATE_URL', 'https://pharosstatus.app/releases/latest.json'),
        // Settings → General overrides this and the two below once saved (InstallSettings).
        'check_enabled' => env('PHAROS_UPDATE_CHECK', true),
        // Once a day, and only while the update check is on: the version plus how the install was
        // made, its age and its size in broad bands (App\Services\Heartbeat), nothing that tells
        // installs apart. Empty switches it off.
        'heartbeat_url' => env('PHAROS_HEARTBEAT_URL', 'https://pharosstatus.app/webhooks/heartbeat'),
        // How this install was made, for the heartbeat: the installers write installer, the Dokploy
        // template dokploy. Unset, Docker is told by its entrypoint and anything else is a zip.
        'install_type' => env('PHAROS_INSTALL_TYPE'),
        // Written by the Docker entrypoint to mark external ownership; absent on shared
        // hosting, which is how the app knows which world it is in.
        'status_file' => storage_path('app/ota/update-status.json'),
        // Docker with the updater service of compose.yaml (docker/updater.sh). Install
        // writes the release number here, and the updater takes that number and nothing else.
        'request_file' => storage_path('app/ota/update-request.json'),
        // The updater's own volume, mounted read only into the app: its heartbeat
        // (updater.json), the progress of an update and its log. Absent elsewhere.
        'updater_dir' => env('PHAROS_UPDATER_DIR', '/var/lib/pharos-updater'),
        // Where a self-update parks the version it replaces.
        'backups_dir' => storage_path('app/backups'),
        // How many backups to keep; the oldest go when a new one is made. 0 keeps everything.
        'keep_backups' => (int) env('PHAROS_KEEP_BACKUPS', 3),
        // What "Back up now" copies. Null means the application itself; only the
        // test suite points it at a small stand-in tree.
        'backup_source' => null,
        // The file apply() and rollback() lock so only one runs at a time. Null
        // means storage/framework/pharos-update.lock; only the test suite moves it.
        'lock_file' => null,
    ],

    // How long the audit trail keeps a line. Long enough to answer "who
    // changed that, and when" months later; short enough that the table does
    // not grow without end on shared hosting.
    'audit_days' => (int) env('PHAROS_AUDIT_DAYS', 180),

    // How long raw check results are kept. Uptime figures come from the daily
    // roll-up and never read them; only the beat strip does (the last 40 runs).
    // 40 days because the slowest allowed check interval is a day, which makes
    // 40 runs 40 days. The newest result of every component is always kept.
    'check_result_days' => (int) env('PHAROS_CHECK_RESULT_DAYS', 40),

    // "Forgot password" and "subscribe" answer in at least this many milliseconds,
    // whether or not the address is known and a mail went out (App\Support\EqualTime).
    // Long enough to cover sending one mail over SMTP; raise it for a slow mail server.
    'equal_time_ms' => (int) env('PHAROS_EQUAL_TIME_MS', 2000),

    // Never hardcode these in views: moving to a real domain must stay a .env edit.
    // Vendor side only: where the Ed25519 secret lives for pharos:license:sign / release:sign.
    'license_secret_file' => env('PHAROS_LICENSE_SECRET_FILE'),

    'buy_url' => env('PHAROS_BUY_URL', 'https://pharosstatus.app/#pricing'),
    // Portal checkout per plan: {portal_buy_url}/brand-pack, /supported.
    // Prices live in the shop, never in the app.
    'portal_buy_url' => env('PHAROS_PORTAL_BUY_URL', 'https://pharosstatus.app/account/buy'),
    // Ordering from Admin → Branding: {portal_order_url}/quote, /start and /claim. Empty turns it off.
    'portal_order_url' => env('PHAROS_PORTAL_ORDER_URL', 'https://pharosstatus.app/account/order'),
    // Where an administrator can register this install for security updates (App\Services\Registration).
    // Only called after someone pressed Register. Empty takes it out of the admin.
    'register_url' => env('PHAROS_REGISTER_URL', 'https://pharosstatus.app/account/register'),
    // Our own Outside watch, a paid service. The first is where it is ordered, the second where a customer
    // finds the address of a watch. An empty first one takes the offer out of the admin; the address field stays.
    'watch_order_url' => env('PHAROS_WATCH_ORDER_URL', 'https://pharosstatus.app/outside-watch'),
    'watch_url' => env('PHAROS_WATCH_URL', 'https://pharosstatus.app/account/watch'),
    // The commercial licence is quoted individually (see legal.html), not sold at checkout.
    'quote_url' => env('PHAROS_QUOTE_URL', 'mailto:support@solutionmax.net?subject=Pharos%20commercial%20licence'),
    'docs_url' => env('PHAROS_DOCS_URL', 'https://pharosstatus.app/docs'),
    // Every advisory and what it means for Pharos; the Updates screen links here. Empty hides the link.
    'security_url' => env('PHAROS_SECURITY_URL', 'https://pharosstatus.app/security'),

    // The Feedback button in the admin posts here, and Pharos support turns it into a
    // ticket. Sent only when an admin presses Send. Empty hides the button.
    'feedback_url' => env('PHAROS_FEEDBACK_URL', 'https://support.solutionmax.net/sm-pharos/feedback'),
];
