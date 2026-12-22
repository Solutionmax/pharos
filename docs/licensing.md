# How licensing works

Written so that in six months you can answer "how does someone actually buy this"
without reading the code.

## The short version

A Pharos licence is **a signed sentence, not a database record.** There is no licence
server to call, nothing to check, nothing that can go down.

```
key = base64url(payload) . "." . base64url(signature)

payload = {"product":"pharos","issued_to":"...","features":["brand_pack"],"issued_at":"..."}
```

The customer pastes that string into the **Licence key** card under **Appearance → Branding** (an installation administrator). Pharos verifies the signature
against a public key compiled into the app and unlocks the features listed in the payload.
That is the whole mechanism.

**The private key is the entire product.** Anyone holding it can mint licences. Anyone
without it cannot forge one, no matter what they patch: they would have to change the
public key in their own copy, which is legal under the AGPL and also means they are no
longer running your build.

## Plans

| Plan | Price | What the key carries | Pages |
|---|---|---|---|
| Free | none | no key | 1 |
| Brand pack | € 79, one time | `brand_pack`, no `expires_at` | 1 |
| Supported | € 149 per year | `brand_pack`, `multi_pages`, `limits.status_pages` = 5, `expires_at` one year out | up to 5 |
| Commercial licence | from € 599 per year, by quote | `brand_pack`, `multi_pages`, no page limit, `expires_at` one year out | unlimited |

- **Free**: every feature of the core, 1 status page, the "Powered by Pharos" footer credit.
- **Brand pack**: own logo (light and dark), favicon, logo in email and on the monthly
  report PDF, editable mail templates, footer credit removed. Keeps working forever.
- **Supported**: the Brand pack included and kept, email support, and up to 5 status pages, each with its own components, subscribers, branding, email,
  integrations and user roles per page. [Private pages](private-pages.md) and
  [text messages](text-messages.md) for subscribers.
- **Commercial licence**: everything in Supported, unlimited status pages, and the AGPL
  publication duty lifted (that part is the written agreement, not the key).

When a yearly key lapses, `brand_pack` stays (it is in `License::PERPETUAL`) and existing
pages keep running, but creating or reactivating pages beyond 1 is blocked. A private page stays
private and texts keep going out; once switched off, neither can be switched on again without a plan.

Signing a Supported key by hand:

```bash
php artisan pharos:license:sign customer@example.net \
  --features=brand_pack,multi_pages --status-pages=5 --months=12 \
  --domain=status.customer.example --key=/root/secrets/pharos-license-secret.hex
```

For a commercial key, leave `--status-pages` off (no limit means unlimited).

Pages packs go in `--extra-pages`, three per pack (`--extra-pages=6` for two packs, at most 300).
They count on top of the plan and stay after `--months` runs out. A new key for a customer who
bought packs must carry the same `--extra-pages`, or they lose the pages they paid for.

The portal plans (`/account/buy/brand-pack`, `/account/buy/supported`) must sign keys with
these features and limits; prices stay as Stripe price IDs in the portal config. The
commercial licence is quoted individually and its key is signed by hand.

## The keys

| | |
|---|---|
| Secret (signing) | `/root/secrets/pharos-license-secret.hex` (**never leaves our side**) |
| Public (verifying) | `/root/secrets/pharos-license-public.hex` → `PHAROS_LICENSE_PUBLIC_KEY` in every install |

The same pair signs **release manifests** for the updater. A `purpose` field keeps the two
apart, so a licence key can never be replayed as a fake update and the other way round.

`pharos:release:sign` (run by `scripts/build-release.sh`) puts `released_at` in the signed
payload, in UTC to the second. Since 1.2.0 an installation refuses a manifest older than the
newest it has accepted, and an undated one once it has seen a dated one; 1.1.0 manifests (a date
without a time) still count, as midnight UTC. So `latest.json` must always be signed after the
manifest it replaces: the build script checks that against the live `latest.json` before it
uploads. Re-signing an older release later gives it a newer `released_at`; that is harmless,
because an install never installs a version lower than or equal to its own.

If the secret ever leaks: generate a new pair, ship a release with the new public key, and
re-issue keys to existing customers. Old keys stop verifying on the new version only;
nobody's site breaks.

## Security releases and the update notice

Since 1.4.2 the admin tells an installation administrator about a newer release in one of three
levels. The signed manifest decides which, so nothing new is fetched and nothing is sent.

| Level | Colour | When | Can it be hidden? |
|---|---|---|---|
| **Required** | red | the manifest names a security fix this installation does not have yet, with level `required` | No. It stays until the installation runs the fixed version. |
| **Recommended** | amber | the same, with level `recommended` | Yes, per person and per release. |
| **Available** | blue | a newer release exists, nothing more | Yes, per person and per release. |

The notice is a banner at the top of every admin screen except **Updates**, a dot in the same
colour on the **Updates** menu entry, and on **Updates** itself a card **Security fixes in …** that
lists every advisory: what it is, what it means for the installation and how severe it is. Only
installation administrators see any of it. Visitors of the status page never do.

Hiding the amber or blue banner is stored with the user, in the same place as hidden *Good to
know* notes, so it stays hidden after signing in again and in another browser. A colleague still
sees it, the dot in the menu stays, and the banner returns with the next release or when the same
release becomes required. **Profile → Show all notes again** brings it back as well. The red
banner has no close button and ignores anything that was hidden before.

On an installation that cannot replace its own files (Docker, or a directory that is not
writable) the button reads **How to update** and, for Docker, the banner names the command for
the host.

### Signing a release with a security block

The block is optional. A manifest without it is an ordinary release.

```json
{
  "fixed_in": "1.4.3",
  "level": "required",
  "summary": "A crafted request can take your status page offline.",
  "advisories": [
    {
      "id": "CVE-2026-142612",
      "package": "laravel/framework",
      "title": "Denial of service through a crafted JSON request body",
      "impact": "Anyone who can reach your status page can make it stop answering. No sign in needed.",
      "severity": "high"
    }
  ]
}
```

Save it as a file and pass it when building or signing:

```bash
scripts/build-release.sh 1.4.3 --notes "Security release" --security security-1.4.3.json
# or, signing only:
php artisan pharos:release:sign 1.4.3 <url> <archive> --security=security-1.4.3.json
```

| Field | Rule |
|---|---|
| `fixed_in` | The version that closes the issue. Not higher than the release being signed. |
| `level` | `required` or `recommended`. |
| `summary` | One line, at most 300 characters. Shown in the banner. |
| `advisories` | 1 to 20 entries. |
| `advisories[].id` | Letters, digits, `.`, `_`, `:` and `-`, at most 64 characters. |
| `advisories[].package` | Optional, at most 100 characters. Leave it out for an issue in Pharos itself. |
| `advisories[].title`, `impact` | One line each, at most 200 and 400 characters. |
| `advisories[].severity` | `critical`, `high`, `medium` or `low`. The banner names the highest. |

The level applies to every installation **below `fixed_in`**, not only to the release that carries
the block. So a later ordinary release (1.4.4) is signed with the same file for as long as
installations on 1.4.2 should keep the red banner; an installation already on 1.4.3 sees 1.4.4 as
a plain blue update.

Everything in the block is shown as plain text, never as HTML or Markdown. The signing command
refuses a block that breaks a rule above. An installation that receives one anyway ignores the
whole block and treats the release as an ordinary update; the manifest itself stays valid.
Installations on 1.4.2 and older do not know the field and show only the dot in the menu.

### The end of security support

`--support-until 2032-12` (build script) or `--support-until=2032-12` (signing command) puts
`support_until` in the signed payload: the last month of security support (CRA art. 13(19)).
Updates shows "Security fixes until at least December 2032". Once that month is over, every admin
screen shows an amber notice that security support has ended, which each person can hide. The
signing command refuses a value that is not `YYYY-MM`; an installation that receives one anyway
ignores the field and the manifest stays valid. Keep the month equal to the support period on
pharosstatus.app/security.

## Issuing a key by hand

For a commercial licence, or a customer who paid by invoice:

```bash
php artisan pharos:license:sign customer@example.net \
  --features=brand_pack \
  --key=/root/secrets/pharos-license-secret.hex
```

Prints the key. Mail it. Done.

Features currently understood by the app: `brand_pack` and `multi_pages`. Everything else in the payload is
ignored, so adding a future feature name to a key is harmless.

## Issuing a key after a payment

The portal (`/account`) does this automatically:

1. Customer clicks **Buy** on the pricing table → `/account/buy/{plan}`
2. The portal creates a Stripe Checkout session for the price ID in its config
3. Stripe redirects the customer, takes the money, and posts
   `checkout.session.completed` to the portal's webhook
4. The portal verifies the Stripe signature, records the customer, signs a licence key
   and emails it
5. The customer can log in later with a magic link to fetch the key again

Prices live in the portal's config as Stripe **price IDs**, not amounts. Changing a price
in Stripe therefore does not require a code change, and the pricing table on the website
never links to a Stripe URL that can go stale.

## Ordering from the admin

An installation administrator can also order from **Appearance › Branding**. Pharos then
talks to the portal, never to Stripe, and every call goes out from the installation:

1. **Order** on a plan card: Pharos posts the plan, the host from `APP_URL` and the current
   licence key (if any) to `{PHAROS_PORTAL_ORDER_URL}/quote`. The portal answers with the
   price. A one-time purchase for the same domain comes off the first year of a yearly plan.
2. **Continue to payment**: Pharos posts the same to `/start`, with the SHA-256 of a secret
   it keeps to itself and the address to return to. The portal opens Stripe Checkout and
   answers with its address; Pharos only follows an `https` address on `stripe.com`.
3. Back in the admin, Pharos posts the secret to `/claim`, gets the new key, verifies it
   like a pasted key and activates it. Until the key is there the screen says so; an order
   that was never paid is forgotten after a day.

Nothing is sent before the button is pressed, and the order window names what was sent.
The key is still emailed, and pasting it keeps working. An installation without a public
host in `APP_URL`, or one that cannot reach the portal, keeps the link to the website.
Set `PHAROS_PORTAL_ORDER_URL` to an empty value to turn ordering from the admin off.

## What the customer sees when it is wrong

Every failure reads as *not licensed*, never as an error:

- Malformed key → not licensed
- Valid signature, wrong product → not licensed
- No key at all → not licensed

A status page must not go down because a licence check had a bad day. That rule is in
`App\Services\License::verify()` and there is a test for it.

## Offline operation and page licences

No phone-home is required. Licence rights are verified locally; ordering from the admin
is the administrator's own action and optional. Keys may include
expiry and a central-installation domain binding; see the sections below.

Multiple pages use the signed `multi_pages` feature and optional positive integer
`limits.status_pages`. Supported keys carry a limit of 5; commercial keys carry no limit.
Both also include `brand_pack`. Creation
and reactivation above the active-page limit are blocked; existing pages keep running.
See [multiple status pages](multiple-status-pages.md) for signing examples and behavior.

## Keys that run out

A key may carry `expires_at`. Sign one with a term:

```bash
php artisan pharos:license:sign klant@example.net --features=brand_pack --months=12
```

A key may carry `issued_for`, the status page hostname it was sold for; Pharos refuses it on any
other host (case-insensitive, a leading `www.` is ignored). The portal fills it from the domain
typed at checkout. Sign one by hand with:

```bash
php artisan pharos:license:sign klant@example.net --features=brand_pack --domain=status.klant.nl
```

Leave `--months` off and the claim is absent, which means the key never expires.
That is what every key signed before this existed does, and they keep working.

Expired keys lose time-limited rights such as creating extra pages. Brand pack is
a perpetual feature and remains usable. Existing status pages continue operating.
The branding screen shows the expiry date and warns for the last thirty days.

There is still nothing to revoke a key that is already out there. That is the
price of checking offline, and expiry is the answer: a key that was passed around
runs out on its own.
