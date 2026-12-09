# Notifications

Pharos publishes an outage on the status page. Telling your team about it is a
separate step, and this is that step. Destinations live per status page under
**Integrations & API → Send out**: Slack, Microsoft Teams, Discord, Telegram,
Signal (through your own bridge), Pushover, ntfy and Generic JSON (n8n, Zapier,
your own receiver). Subscribers get email instead; see [subscribers](subscribers.md).

This page covers Slack first, because that is where most teams already look.
For Telegram, go directly to [Telegram notifications](#telegram-notifications);
for a push message on a phone, to [Pushover](#pushover-notifications) or
[ntfy](#ntfy-notifications).
The [website documentation](https://pharos.solutionmax.net/docs/notifications/)
has every destination side by side.

The chain has three links, and each one is worth proving on its own before the
next is added:

```
a check fails  →  Pharos opens an incident  →  Slack message
```

A fourth link exists when another monitor is the one that noticed:

```
Zabbix trigger →  POST /api/v1/incidents  →  Pharos incident  →  Slack message
```

---

## Step 1: Create the Slack app

One app carries both credentials. Slack has two different ways to post, and the
two systems in this chain each want a different one:

| System | Wants | Why |
|--------|-------|-----|
| Pharos | An **Incoming Webhook URL** | A URL is the whole credential: nothing to store, nothing to refresh. Fits a product that must run on a plain PHP host. |
| Zabbix | A **bot token** (`xoxb-…`) | Zabbix's Slack media type resolves channel names and edits messages on recovery, which a webhook URL cannot do. |

Both come out of the same app, so create it once.

1. Go to <https://api.slack.com/apps> and choose **Create New App → From scratch**.
2. Name it after the estate it watches, not after Pharos: `SolutionMAX Alerts`,
   for example. The name appears on every message.
3. Pick the workspace and confirm.

### Create the channels first

Do this in Slack before wiring anything, because both credentials are bound to a
channel at the moment you create them.

| Channel | Who posts | What lands there |
|---------|-----------|------------------|
| `#status` | Pharos | Incidents that are on the public status page. Low volume, every message matters. |
| `#infra-alerts` | Zabbix | Raw monitoring: disk, swap, packages, agents. High volume, mostly informational. |

Keeping them apart is not tidiness. A status page has perhaps one message a
month; Zabbix has fifty. Put them in one channel and the outage scrolls away.

### Get the Incoming Webhook URL (for Pharos)

1. In the app, open **Features → Incoming Webhooks** and turn **Activate
   Incoming Webhooks** on.
2. Click **Add New Webhook to Workspace**.
3. Choose `#status` and **Allow**.
4. Copy the URL. It looks like
   `https://hooks.slack.com/services/T…/B…/…`.

⚠️ **That URL is a password.** Anyone holding it can post in that channel as the
app. It never expires and Slack will not show you a second copy of it in plain
sight. Store it where you store passwords, not in a chat message.

The webhook is pinned to `#status` forever. Posting to a second channel means a
second webhook, not a changed one.

### Get the bot token (for Zabbix)

1. Open **Features → OAuth & Permissions**.
2. Under **Scopes → Bot Token Scopes**, add **`chat:write`**. That is the only
   scope needed to post. Add `chat:write.public` as well if you would rather not
   invite the bot to every channel by hand.
3. Scroll up and click **Install to Workspace**, then **Allow**.
4. Copy the **Bot User OAuth Token**; it starts with `xoxb-`.
5. In Slack, open `#infra-alerts` and run `/invite @SolutionMAX Alerts`. Without
   `chat:write.public`, a bot can only post in channels it is a member of, and
   the failure is a quiet `not_in_channel` in the Zabbix log rather than a
   visible error.

⚠️ Reinstalling the app issues a new token and invalidates the old one. If
alerts stop after an app change, that is the first thing to check.

### Where the two credentials live

| Credential | Belongs in |
|------------|-----------|
| Incoming Webhook URL | Pharos admin → **Integrations & API → Send out**. Stored encrypted in the database, shown masked afterwards. |
| Bot token | The Zabbix media type, and a copy in your password store. |

Neither belongs in a repository, and neither belongs in `.env` for Pharos: the
webhook URL is configuration a non-technical operator changes from the admin,
which is why it is a database row and not an environment variable.

---

## Step 2: Point Pharos at Slack

### Set the brand name first

The Slack message carries the brand name in its context line, next to the impact
and the affected components. Whatever is in **Name on the page** under
**Appearance → Branding** is what your colleagues will read. Correct it before sending a test, or the first
message anyone ever sees from the status page has the wrong name on it.

### Add the destination

Open **Integrations & API → Send out**. Under **Add a destination**:

| Step | Value |
|------|-------|
| **Where should updates go?** | Pick **Slack**. |
| **Name in Pharos** | Only for you, so the list stays readable once there is more than one. `#status in Slack`. |
| **Slack incoming webhook URL** | The Incoming Webhook URL from step 1. |
| **Which moments?** | Incident opened, Update posted and Resolved are ticked for a new destination. Add Maintenance and Certificate expiring if the channel should hear about those too. |

Plain `http://` is fine. An installation administrator may also use the rest of
the LAN; an n8n next door is the common case. A page editor's destination has to
be on the public internet unless **Settings → General → Let page editors check
private network addresses** is on (see [Private network targets](monitoring.md#private-network-targets)).
Addresses on the Pharos machine itself (`127.0.0.1`, `::1`) and
link-local ranges (`169.254.0.0/16`, `fe80::/10`) are refused for everyone, both when the
endpoint is saved and again on every delivery, including IPv4 hidden inside
IPv6 (`::ffff:…`, NAT64, 6to4). Redirects are not followed.

The tile you pick under **Where should updates go?** is the one that matters.
Slack and Teams each demand their own JSON, and a raw payload sent to a Slack
webhook is answered with `400 invalid_payload` and shows nothing at all. Generic
JSON is for anything else (n8n, Zapier, your own receiver), and only Generic
deliveries are signed with `X-Pharos-Signature`. Slack, Teams and the chat apps
ignore unknown headers, so for those the URL is the credential and there is
nothing to verify.

Press **Save and send test**, or **Save destination** to test later. An address
or token cannot be edited afterwards: remove the destination and add it again.
The moments can be changed at any time with **Change moments**.

### Verify a Generic JSON delivery

Every Generic JSON request carries three headers, all made with the page's
**signing secret** (**Integrations & API → Send out**, the **Signing secret** card):

| Header | Value |
|--------|-------|
| `X-Pharos-Signature` | HMAC SHA256 of the raw body, hex. Unchanged, so existing receivers keep working. |
| `X-Pharos-Timestamp` | When this attempt was sent, Unix seconds. A retry gets a new one. |
| `X-Pharos-Signature-V2` | HMAC SHA256 of the timestamp, a dot and the raw body (`"1763208000.{…}"`), hex. Since 1.2.0. |

Check `X-Pharos-Signature-V2` and refuse a timestamp more than five minutes away
from your own clock: then a request somebody captured and sends again later is
refused too, which the body-only signature cannot do. Compare in constant time,
over the raw body as received (not re-encoded JSON):

```php
$timestamp = $_SERVER['HTTP_X_PHAROS_TIMESTAMP'] ?? '';
$expected = hash_hmac('sha256', $timestamp.'.'.file_get_contents('php://input'), $secret);
$fresh = ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300;
if (! $fresh || ! hash_equals($expected, $_SERVER['HTTP_X_PHAROS_SIGNATURE_V2'] ?? '')) {
    http_response_code(401);
    exit;
}
```

```js
// Node, with the raw body as a Buffer
const ts = req.headers['x-pharos-timestamp'] ?? '';
const expected = crypto.createHmac('sha256', secret).update(ts + '.').update(rawBody).digest('hex');
const given = Buffer.from(req.headers['x-pharos-signature-v2'] ?? '');
const ok = /^\d+$/.test(ts) && Math.abs(Date.now() / 1000 - Number(ts)) <= 300
  && given.length === expected.length && crypto.timingSafeEqual(given, Buffer.from(expected));
```

The secret is stored encrypted with the installation's `APP_KEY` and shown
masked; **Reveal secret** shows it once, and every reveal is in the audit log.
Only page admins and installation administrators see the card. **Rotate secret** makes a new one at once:
paste it into the receiver straight after, because deliveries are signed with the
new secret from the next event on.

### Prove it

Press **Send test** on the destination. Pharos builds a fake incident called
*Test notification from Pharos* and delivers it once. Within a second or two:

- Slack shows the message in the channel the webhook was bound to.
- The screen says *Test sent to "#status in Slack" and accepted (HTTP 200).*
  The destination shows **Working** and the time of its last attempt.

If it failed, the screen says so with the status code, the destination shows
**Failing**, and a hint in words sits next to it with a link to the **Delivery
log**. The two you are likely to meet:

| What you see | What it means |
|--------------|---------------|
| `HTTP 404` | The webhook was revoked, or the app was reinstalled. Issue a new one and replace the destination. |
| `HTTP 400` | Generic JSON was picked while the URL is a Slack one. |

Only the status is kept; the receiver's response body is never stored.

### What is sent, and when

Each destination receives the moments ticked for it: **Incident opened**,
**Update posted**, **Resolved**, **Maintenance** (announced, started, completed
or cancelled) and **Certificate expiring**. A destination saved before moments
could be chosen receives all of them. Internal incidents are sent too: this goes
to your team, not to the public. A page that is not published sends nothing.
Resolved messages carry a green check instead of the red light, so a channel
reads as a timeline rather than a pile of alarms.

A destination can also tick **Certificate expiring**. When an HTTP check sees
that its certificate expires within 14 days, the destination hears about it
once, and once more within 3 days. Each step goes out once per expiry date,
so a renewed certificate starts over. The message names the component, the
host (never the full check address), the expiry date and the days left; the
Generic JSON destination gets `"event": "certificate.expiring"` and signs it
like every other Generic JSON delivery.

Messages are queued in the database and delivered by the scheduler, which must
run every minute. Each run sends in batches of ten for up to 45 seconds (with
web cron, half of PHP's `max_execution_time`, so 15 seconds at the usual 30),
messages not tried yet before retries.
Each request has a five second timeout. A failed delivery is tried again after
2, 4, 8, 16 and 32 minutes, six attempts in all. When the receiver asks for a
pause (`Retry-After`, or Telegram's retry delay), Pharos waits that long
instead, at least a minute and at most a day. Other HTTP 4xx responses stop
the retries at once; HTTP 408 and 429 can retry (except a 429 from Pushover,
which means the month is used up). **Send test** makes one
immediate attempt and does not use the retry queue. **Integrations & API →
Delivery log** shows every message with its attempts and result, with counters
for delivered, retrying and failed; delivered and failed records are removed
after 30 days.

---

## Related: the audit log

Notifications tell people about outages. The **audit log** (under
**Installation**, for installation administrators only) answers a different
question: who changed the configuration. Adding a
notification endpoint, rotating the signing secret and issuing an API token all
land there, along with who did it and from which address.

Two things it deliberately does not record. The **check runner writes nothing**,
because cron is not an actor and a row a minute would bury everything a person
did. And **no secret value is stored**: a rotated signing secret shows as
changed, not as its new value.


## Telegram notifications

### Create the bot and choose a destination

Create a bot through [@BotFather](https://t.me/BotFather) and copy its bot token.
For personal notifications, start a conversation with the bot first. For a
group or channel, add the bot with permission to send messages; in a channel,
give it administrator permission to post messages.

Use the destination's numeric chat ID, including the minus sign for a group or
supergroup, or the @username of a public channel. A personal Telegram username
is not a substitute for the numeric chat ID.

### Configure Pharos

Open **Integrations & API → Send out** and, under **Add a destination**:

| Step | Value |
|------|-------|
| **Where should updates go?** | Pick **Telegram**. |
| **Name in Pharos** | A label such as Telegram operations. |
| **Telegram bot token** | The token supplied by BotFather. |
| **Chat ID or public channel @username** | For example, `-1001234567890` or `@your_status_channel`. Replace these examples with your destination. |
| **Which moments?** | Tick what this chat should receive. |

There is no address field for Telegram; Pharos builds the API address itself.
Press **Save and send test** and confirm receipt in Telegram.
A successful test proves immediate delivery; keep the scheduler running every
minute for actual incident notifications.

Messages contain the incident status, title and status-page link as plain text.
Every moment uses the same delivery queue and retry rules described above.
Pharos stores the token encrypted, masks it in the list of destinations and
excludes it from validation input retained in the session. To replace a token
or chat, remove the destination and add it again.

### If nothing arrives

| What you see | What to check |
|-------------|---------------|
| `HTTP 400` | Check the chat ID, including its minus sign, and the bot's membership of the destination. |
| `HTTP 401` or `HTTP 404` | Check the bot token and replace the destination if the token was revoked. |
| `HTTP 403` | Start the personal chat, unblock the bot, or check its permission to post in the group or channel. |
| `HTTP 429` | Telegram rate-limited delivery. Queued messages wait for its retry delay; an immediate test is not queued. |
| Test succeeds, incident messages do not arrive | Check the minute scheduler, the moments ticked for the destination and the **Delivery log**. |
| Connection failure | Check outbound HTTPS, DNS and TLS access to api.telegram.org. |

Pharos uses Telegram's [sendMessage API](https://core.telegram.org/bots/api#sendmessage).

## Pushover notifications

Since 1.4.0. A push message on the phones of your team, and for a new outage one that keeps sounding until someone acknowledges it. This is for your own people: a visitor of the status page cannot subscribe through Pushover.

### Get the two keys

At [pushover.net](https://pushover.net) create an application for Pharos and copy its **API token**. Then copy your **user key**, or create a delivery group and copy the **group key** to reach several people with one destination. Both are 30 letters and digits.

### Configure Pharos

Open **Integrations & API → Send out** and, under **Add a destination**:

| Step | Value |
|------|-------|
| **Where should updates go?** | Pick **Pushover**. |
| **Name in Pharos** | A label such as On call phones. |
| **Application token** | The API token of the application you created. |
| **User or group key** | Your user key, or the key of a delivery group. |
| **When an outage opens** | Emergency, High or Normal. |
| **Repeat an emergency** | Every 5 minutes for up to 3 hours, or every minute for up to 50 minutes. |
| **Which moments?** | Tick what these phones should receive. |

There is no address field; Pharos sends to the Pushover API itself. Press **Save and send test** and check your phone. The test always arrives as a normal message.

### What is loud and what is not

Only a **new incident with a partial or major outage** uses the priority you chose. Everything else arrives as a normal message: updates, resolutions, an incident that only degrades a service, maintenance and certificate warnings. An incident opened by a [slow limit](monitoring.md#slow-limit) is never loud, also when that limit is set to show a partial outage: slow is not an alarm. A phone that rings for every update gets muted, and then it is silent for the outage too.

| Choice | On the phone |
|---|---|
| Emergency | Sounds again and again until someone taps Acknowledge, or until the time is up. Bypasses quiet hours. |
| High | Sounds once and bypasses quiet hours. |
| Normal | An ordinary notification that follows the phone's own settings. |

Pushover stops an emergency after 50 repeats whatever is asked, which is why "every minute" lasts 50 minutes and not an hour. Pharos does not show who acknowledged it; the Pushover app does.

### Limits and failures

| What you see | What to check |
|-------------|---------------|
| `HTTP 400` | The application token or the user or group key is wrong, or the user has no active device. |
| `HTTP 429` | The month's messages of the Pushover account are used up (10,000 a month, counted per person reached). Pharos does not try that message again: asking again does not lift the limit, and Pushover blocks an address that keeps getting refused. |
| `HTTP 5xx` or a connection failure | Pushover or the route to it had a problem. Pharos retries with growing pauses, as for every destination. |
| Test succeeds, incident messages do not arrive | Check the minute scheduler, the moments ticked for the destination and the **Delivery log**. |

The token and the key are stored encrypted, never shown again and kept out of the validation input in the session. To replace them, remove the destination and add it again. Pharos uses Pushover's [Message API](https://pushover.net/api).

## ntfy notifications

Since 1.4.0. A push message through [ntfy](https://ntfy.sh), which is open source and can run on your own server. Also for your own team, not for visitors.

### Configure Pharos

Follow the topic in the ntfy app on your phone first. Then open **Integrations & API → Send out** and, under **Add a destination**:

| Step | Value |
|------|-------|
| **Where should updates go?** | Pick **ntfy**. |
| **Name in Pharos** | A label such as Ops topic on ntfy. |
| **ntfy server** | The address of the server itself, without the topic: `https://ntfy.example.net`, or `https://ntfy.sh`. |
| **Topic** | The topic name: letters, digits, `-` and `_`, at most 64 characters. |
| **Access token (optional)** | A token that may write to the topic, when the server asks for a login. |
| **When an outage opens** | Urgent, High or Default. |
| **Which moments?** | Tick what this topic should receive. |

Press **Save and send test** and check your phone. As with Pushover, only a new incident with a partial or major outage uses the chosen priority; everything else arrives with the default priority. A message carries the incident name, the affected components and a link to tap.

### The topic name is the lock

On a server without logins, and on the public ntfy.sh, anyone who knows the topic name can read the topic and post to it. That means a stranger could read your incidents, or post a fake one to your team. So:

- Prefer your own ntfy server with an access token that may write to the topic.
- Otherwise use a long random topic name and treat it as a password.

For the same reason Pharos stores the topic encrypted and shows only its first three characters in the list of destinations.

A server on your own network works when the installation allows private destinations (see [monitoring](monitoring.md#private-network-targets)).

### If nothing arrives

| What you see | What to check |
|-------------|---------------|
| `HTTP 401` or `HTTP 403` | The server wants a login, or the token may not write to this topic. |
| `HTTP 404` | The address is not the root of an ntfy server. Leave the topic out of the address. |
| `HTTP 429` | The server is rate limiting. Queued messages wait and are tried again. |
| The test arrives, an outage is not loud | The phone's own notification settings for the ntfy app decide what an urgent message may do. |

Pharos publishes [as JSON](https://docs.ntfy.sh/publish/#publish-as-json) to the server's root address.
