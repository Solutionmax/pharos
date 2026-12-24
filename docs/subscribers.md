# Subscribers

Visitors can ask to be e-mailed about incidents. This page covers what happens
between the "Get notified" button and the mail landing, what the install needs
for it, and how to honour a "forget me" request. Since 1.5.0 a visitor's own
system can subscribe too, by webhook: see [Webhook subscribers](#webhook-subscribers). Since
1.6.0 there are texts as well: see [text messages](text-messages.md).

---

## How it works

```
"Get notified"  →  confirmation mail  →  click  →  active subscriber
incident update →  one outbox row per active subscriber  →  pharos:notify  →  mail
```

1. A visitor enters an address on the status page. The reply is always the same
   sentence (*If that address is new, a confirmation is on its way*) whether the
   address is new, pending or already confirmed, so the form cannot be used to
   find out who subscribed. Five sign ups per ten minutes per IP; a hidden field
   catches bots. Since 1.2.0 an address gets at most one confirmation mail in ten
   minutes and three a day, and a page sends at most 100 an hour, so the form
   cannot be used to flood someone's inbox.
2. The confirmation mail carries a **signed link, good for 24 hours**. Asking again
   sends a fresh link and voids the old one, and a link from before an unsubscribe does
   not sign the address up again. An address that never clicks is
   **forgotten after 7 days**.
3. Every update on a **public** incident (posted by hand, through the API, or by a
   check that opened or resolved one) queues one row per active subscriber in
   `subscriber_notifications`. The request that posts the update never talks to
   a mail server.
4. `pharos:notify`, run every minute by the scheduler, sends **up to 50 mails per
   run** from that outbox. A failure is stored on the row with the error text and
   retried on later runs, **three attempts** at most.

Internal and authenticated incidents never reach subscribers.

## What the install needs

**The cron line.** The same single entry that runs the checks also sends the mail
(use the folder Pharos is installed in; see [the one cron line](../README.md#the-one-cron-line)):

```
* * * * * cd ~/pharos-app && php artisan schedule:run >/dev/null 2>&1
```

Without it, sign-ups still work and the outbox fills, but nothing goes out.

**Mail settings**, on **Settings → Central mail** in the admin (or per page under
**Email → Delivery**): mailer (SMTP, sendmail,
or "write to the log" while testing), host, port, encryption, username, password,
and the From address and name. The password is stored encrypted and never shown
again; leaving the box empty keeps it. Anything left empty falls back to the
`MAIL_*` lines in `.env`, so an install configured by file keeps working:

```
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.net
MAIL_PORT=587
MAIL_USERNAME=status@example.net
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS="status@example.net"
MAIL_FROM_NAME=
```

587 + TLS (STARTTLS) works for most providers; a few want 465 + SSL. A blank From
name signs mail with the brand name from **Appearance → Branding**. Set it only if
the sender should read differently. The "Effective" line under the form shows what
a mail would go out with right now, database and `.env` combined. Prove it with
**Send test email**: it mails the signed in administrator and shows the
transport's own error text when it fails.

**Channels.** The **Subscribers** screen has a **Channels** card: every way the
page sends news, each with its own switch, per status page. There are three
rows:

| Channel | Default | What a visitor gets |
|---|---|---|
| Email | on, as before | a mail for every public incident update and maintenance announcement |
| Webhook | off | a signed post to an https address of their own system (see [Webhook subscribers](#webhook-subscribers)) |
| Text message | off | a text when an incident is reported and one when it is resolved, through your own Twilio account. By default only for people you add yourself, and then visitors see nothing of it (see [text messages](text-messages.md)) |

For email and webhook, off means no tab for that channel under "Get notified", its sign up (and for
email the confirmation link) answers 404, and nothing new is queued for its
subscribers, but anything queued before the flip still goes out on the next
`pharos:notify`, unsubscribe links keep working, and every subscriber is kept.
It is a pause, not a purge: switch it on again and the same subscribers hear the
next update. With every channel off there is no "Get notified" button at all,
and the sidebar shows a small "off" next to Subscribers.

"Get notified" shows a tab per channel that is on. With only email on there are
no tabs and the form is exactly the one from before 1.5.0, so an install changes
nothing until someone switches the webhook on. Email also needs a working mail
transport; webhook does not. The [fallback copy](monitoring.md#fallback-copy-of-the-public-pages) never has
the form, whatever is switched on: a static file cannot sign anyone up.

`APP_URL` must be the public address. The links in the mails are built from it,
because a cron run has no request to read the host from.

## The mail

By default (see **Templates** below) the subject is `[Brand] Incident name: Status`. The mail
opens with a coloured head that says where things stand ("We are investigating", "We found the
cause", "We are watching the recovery", "Resolved after 15 min") and how long it has lasted.
Under it: the course of the incident as a line, the update text (Markdown rendered with the
same escaping as the status page: anything that looks like a tag is shown, never run), the
affected components, a button to the incident and up to five earlier messages. Below the card
it says why this mail came and which time zone its times are in, with links to the preferences
and to unsubscribe. A plain-text alternative goes with it.

The head takes the colour of the state: blue while monitoring, green when resolved, and before
that red or orange by impact. A mail only tells what was known when it was sent.

## Templates

**Email → Templates**, per status page. Six templates:

| Template | Sent when | Tags |
|---|---|---|
| Subscribe confirmation | someone signs up | `{brand}` `{link}` `{hours}` `{name}` |
| Incident opened | the first update of an incident | `{brand}` `{headline}` `{incident}` `{status}` `{timeline}` `{message}` `{components}` `{link}` `{earlier}` `{unsubscribe}` `{preferences}` `{when}` `{name}` |
| Incident updated | any later update that is not Resolved | same as above |
| Incident resolved | an update with status Resolved | same as above |
| Postmortem | a published postmortem is mailed, once per incident and only when the operator ticks it | `{brand}` `{incident}` `{message}` `{components}` `{link}` `{unsubscribe}` `{preferences}` `{when}` `{name}` |
| Maintenance scheduled | a maintenance window is announced | `{brand}` `{headline}` `{maintenance}` `{timeline}` `{message}` `{components}` `{starts}` `{ends}` `{link}` `{unsubscribe}` `{preferences}` `{name}` |

Tag meanings: `{brand}` the name from Branding · `{link}` the confirmation link on the
confirmation mail, the incident on the incident mails, the window on the maintenance mails · `{hours}` how long the
confirmation link is good for · `{name}` the part of the subscriber's address before
the `@` · `{incident}` the incident's name · `{status}` Investigating, Identified,
Monitoring or Resolved · `{headline}` the sentence for the head, written by Pharos ·
`{timeline}` the course as a line · `{earlier}` the messages before this one · `{message}` the update text · `{components}` the affected
components, comma separated · `{unsubscribe}` the subscriber's signed unsubscribe link ·
`{preferences}` the link to the subscriber's service preferences · `{when}` the update's
time in the install's time zone · `{maintenance}`, `{starts}` and `{ends}` the title and
the window of planned work. On the Postmortem template `{message}` is the whole
postmortem (what happened, the root cause and what changes), `{link}` goes to the
postmortem on the incident page and `{when}` is when the incident started.

**Subject and body are Markdown** (`**bold**`, `*italic*`, `# heading`, `- list`,
`> quote`, `[text](url)`). A link on a line of its own becomes a button. Tag values
are printed exactly as typed (a `*` in an incident name stays a `*`), with one
exception: `{message}` is the operator's own Markdown and is rendered as such, with
the same escaping as the status page, so anything that looks like an HTML tag is
shown, never run. `> {message}` quotes the whole message, not just its first line.
A line whose only tag is empty is left out, so `Affects {components}` disappears
when no component is affected. A tag that does not exist stays as typed.

**The coloured head** is made from the body: an opening line with a `# heading` right under it.
The default starts with `{headline}` and `# {incident}`; any words of your own work the same.
`{timeline}` and `{earlier}` are drawn by Pharos and need a line of their own; inside a sentence
or in a subject they are left out. A template saved before 1.6 keeps its own words and gets the
new frame around them; reset it to get the new default.

**Body, not frame.** The logo, the date, the accent colour, the link to the status page and
(on every subscriber mail) the reason, the preferences and the unsubscribe link sit in the frame around the body and
are always there. A template therefore cannot lose the unsubscribe link, and
`{unsubscribe}` in the body is optional. The plain-text part is derived from the
same Markdown with the links written out raw.

The screen shows a live preview with a sample incident, rendered from the unsaved
wording on the left. **Send test to me** mails that rendering to the signed in
admin through the configured mailer. Templates are stored as
`mail.template.<key>.subject` and `.body` in the settings table; a missing row
means the default. Saving and resetting are logged as `mail_template.saved` and
`mail_template.reset`.

**Brand pack.** Every install sees the screen, the defaults and the preview; saving,
resetting and sending a test need the Brand pack licence (checked on the server,
not just in the form). Subjects are limited to 200 characters, bodies to 20 000,
and neither may contain `<script`.

## Unsubscribing

Two roads, both signed and both without expiry:

- The **link in the footer** of every mail (`GET /unsubscribe/{id}?token=…&signature=…`).
- **One-click** (RFC 8058): every mail carries `List-Unsubscribe` and
  `List-Unsubscribe-Post` headers, so Gmail, Apple Mail and others show their own
  unsubscribe button. That is a `POST` to the same signed URL with no session
  and no CSRF token; the signature is the credential.

Both are idempotent: a mail scanner opening the link, or a second click, changes
nothing further. Someone who unsubscribed can come back through "Get notified"
and a fresh confirmation.

A webhook subscriber gets the same signed link in every call, as
`subscription.unsubscribe_url`. The receiver unsubscribes by sending a `POST` to
it, without a body, a session or a token; opening it in a browser shows the same
question and button as for an address.

## Webhook subscribers

With the **Webhook** channel on, a visitor can subscribe their own system the way
a person subscribes by email: they enter an `https://` address under "Get
notified" and Pharos posts every public incident update, every maintenance
announcement and every postmortem you send to it. This is for the visitor's system (a ticket tool, an n8n or
Zapier flow, their own monitoring), not for your own team: for that, use a
destination under **Integrations & API → Send out** ([notifications](notifications.md)).

```
"Get notified" (https address)  →  signed test call with a code  →  answer with the code  →  active
incident update  →  one outbox row per active subscriber  →  pharos:notify  →  signed POST
```

### Signing up

The address must start with `https://` and be at most 500 characters. The answer
on the page is always the same sentence, whether the address is new, pending,
already confirmed or over a limit, and it takes the same time: the request that
signs up makes no call at all. The limits: one test call per address in ten
minutes and three a day, 100 per page an hour, and three webhook sign ups per IP
an hour, on top of the five sign ups per ten minutes per IP that the form has
for every channel.

The address has to point to a public IP address. A host that resolves to a
private, loopback or link local range (`10.x`, `192.168.x`, `127.0.0.1`, an
internal name) is refused with "The address is not a public one", and there is
no setting to allow one: a subscriber is a stranger, and an internal address
would let them make your server call into your own network. The list of
**Internal provider hosts** under single sign on and the setting for
[private network targets](monitoring.md#private-network-targets) do not apply
here. For your own internal tools, use a destination under **Integrations & API
→ Send out** instead: that one may reach your network when private targets are
allowed. To try webhook subscribers in a lab, give the receiver a public
address.

In the list, a webhook shows its host and its number (`#12`): the rest of the
address can carry the receiver's token and is never shown. Search finds a
webhook by its host.

### The test call

At the next `pharos:notify` run (within a minute) Pharos posts to the address:

```json
{
  "event": "subscription.confirm",
  "code": "3f0c9a1d5e7b2c48a6d0f1e9b3c7a512",
  "secret": "kR7pX2vQ9mL4tW8zN1bY6cH3jF5gD0sA",
  "page": {"name": "Northwind Hosting", "url": "https://status.example.net"},
  "subscription": {
    "unsubscribe_url": "https://status.example.net/unsubscribe/42?token=…&signature=…",
    "preferences_url": "https://status.example.net/subscribe/preferences/42?token=…&signature=…"
  }
}
```

Answer with a `2xx` and the code, either as the whole body (`3f0c9a1d…`) or as
JSON (`{"code": "3f0c9a1d…"}`). Only then is the subscription active: that
proves the address belongs to whoever subscribed it. A bare `200` proves nothing
and is not enough. A call that fails is tried again on the next two runs, three
calls in all; after that the subscriber stays pending until someone signs up the
address again, or an admin presses **New test call**, and is forgotten after 7
days like an unconfirmed email address.

**The secret is in the test call, and only there.** It is the HMAC key every
later call is signed with. Store it when you answer; it is never shown in the
admin, on the page or anywhere else, and it is stored encrypted. Whoever filled
in the form does not see it either, so a stranger who subscribes your address
cannot sign calls to it. Lost it? Unsubscribe and subscribe again: every new
test call carries a new code and a new secret, and voids the old ones.

### What is posted

Every call is a `POST` with `Content-Type: application/json`, in the format of
the Generic JSON destination, plus the update that was posted and the
subscriber's own links. A new incident arrives as `incident.created`, every later
update (the resolution too) as `incident.updated`:

```json
{
  "event": "incident.created",
  "incident": {
    "id": 118,
    "name": "Outbound email delayed",
    "status": "Investigating",
    "impact": "major",
    "occurred_at": "2026-12-08T18:28:00+01:00",
    "resolved_at": null,
    "components": ["Outbound queue"]
  },
  "update": {
    "id": 301,
    "status": "Investigating",
    "message": "The queue is draining, 1,240 messages left.",
    "created_at": "2026-12-08T18:31:00+01:00"
  },
  "subscription": {"unsubscribe_url": "https://…", "preferences_url": "https://…"}
}
```

`incident` is the incident as it is when the call goes out, `update` the update
the call is about; a status is one of Investigating, Identified, Monitoring or
Resolved.

A maintenance announcement arrives as `maintenance.scheduled` with a
`maintenance` object (`id`, `title`, `message`, `starts_at`, `ends_at`,
`components`) and the same `subscription` links. Only services the public page
shows are named; the subscriber's service preferences apply as they do for email.
A published postmortem that the operator sends arrives as `incident.postmortem`,
with the `incident` object and a `postmortem` object (`published_at`,
`what_happened`, `root_cause`, `what_we_change` as a list, and `url`, the
postmortem on the incident page), plus the `subscription` links.
Times are in the install's time zone.

### Checking the signature

Each call carries the same three headers as a Generic JSON destination, made
with the subscriber's own secret from the test call:

| Header | Value |
|--------|-------|
| `X-Pharos-Signature` | HMAC SHA256 of the raw body, hex. |
| `X-Pharos-Timestamp` | When this call was sent, Unix seconds. |
| `X-Pharos-Signature-V2` | HMAC SHA256 of the timestamp, a dot and the raw body, hex. |

Check the V2 signature over the raw body as received and refuse a timestamp more
than five minutes off. The test call is signed with the secret it brings, so for
that one event the key comes from the body:

```php
$body = file_get_contents('php://input');
$call = json_decode($body, true);
$confirming = ($call['event'] ?? '') === 'subscription.confirm';
// Only while you are subscribing: otherwise anyone who knows this address could hand it a secret.
if ($confirming && ! $expectingTestCall) {
    http_response_code(403);
    exit;
}
$key = $confirming ? $call['secret'] : $storedSecret;
$timestamp = $_SERVER['HTTP_X_PHAROS_TIMESTAMP'] ?? '';
$expected = hash_hmac('sha256', $timestamp.'.'.$body, $key);
$fresh = ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300;
if (! $fresh || ! hash_equals($expected, $_SERVER['HTTP_X_PHAROS_SIGNATURE_V2'] ?? '')) {
    http_response_code(401);
    exit;
}
if ($confirming) {
    storeSecret($call['secret']);
    echo $call['code'];
    exit;
}
// incident.created, incident.updated, incident.postmortem or maintenance.scheduled: handle $call.
```

On the test call the signature only shows the body arrived whole; it is the code
that proves the subscription, and the secret is trusted because the receiver was
expecting it. Accept a test call only right after subscribing (or after
subscribing again): a receiver that answers every test call can be handed a new
secret by anyone who knows its address.

### Delivery and the pause rule

Calls go out from the same outbox as the mail, sent by `pharos:notify`, and
retried on the next runs, three attempts per update. Each call:

- goes only to a **public** address: this server, private networks and link
  local addresses are refused, checked again at every call (a name can be
  pointed elsewhere in between), and the address that was checked is the one
  connected to;
- does **not follow redirects** (a `3xx` is a failure);
- may take **5 seconds**, connecting included, and an answer may be at most
  64 KB; anything longer is a failure.

Any answer other than `2xx` is a failure. After **10 failed calls in a row** the
address is **paused**: it gets nothing, and new updates are not queued for it.
The Subscribers screen shows it as Paused with the last answer (for example
`HTTP 503`); **Resume** lets it receive again, or **Delete** removes it. A
successful call sets the count back to nought. The receiver can also come back
by itself: subscribe the address again and answer the new test call.

What a receiver typed in the address (a path, a query with a token) is stored
encrypted and the admin list shows only the host.

## GDPR: export and delete

Under **Subscribers** in the admin of the page:

- **Export CSV**: active addresses with their confirmation date. Recorded in the
  audit log as `subscribers.exported`.
- **Delete** on a row: removes the address and everything that was sent to it.
  Recorded as `subscriber.removed` with the address as the subject. This is the
  "forget me" button.
- **Resend confirmation** for a pending address: new token, new mail, recorded
  as `subscriber.confirmation_resent`.

Webhook subscribers follow the same rules. **Export webhooks** downloads the
confirmed ones, paused ones included, in a file of their own
(`host,status,paused_at,subscribed_at`, status is `active`, `failing` or
`paused`), so the email CSV keeps its two columns for whatever imports it. The
file names only the host of each address: the rest can carry the receiver's
token, and an export gets passed around.
**Delete** works the same and the audit log names the host. **New test call** on
a pending webhook starts a new round of proof (new code, new secret), recorded as
`subscriber.confirmation_resent`, and **Resume** on a paused one is recorded as
`subscriber.resumed`.

What is stored per subscriber: the address (for a webhook: the address and its
signing secret, both encrypted with `APP_KEY`, and a keyed hash of the address
to find it again), the confirmation and unsubscribe times, and the IP the sign up
came from. Unconfirmed subscribers are deleted on their own after 7 days.

The subscriber API (`/api/v1/subscribers`) lists and changes email subscribers
only; webhook subscribers are managed on the Subscribers screen.

## Limits

- Mail goes through whatever **Settings → Central mail** or the page's own SMTP
  (or `MAIL_*`) points at; on a cPanel, DirectAdmin or Plesk account that usually
  means the host's SMTP and its hourly cap. The batch size of 50 per minute is
  deliberately below most of them.

## Multiple pages

Each subscription belongs to one status page. The same email can follow several pages
and unsubscribe independently. Page branding and optional SMTP are configured through
the selected page. Confirmation/unsubscribe links stay on the central installation
host so customer domain changes do not break them. See [page administration](multiple-status-pages.md).
