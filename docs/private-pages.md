# Private status pages

A private page opens only for the people you give its password: for internal
systems, or for one customer. Everything else about the page stays the same:
checks run, incidents are posted, subscribers get their mail.

Private pages come with the **Supported** plan and up (the `multi_pages` right of
the licence key). Free and Brand pack show the switch locked, with a pointer to the
plan.

## Switching it on

Open **Status pages**, choose **Edit** on the page and switch on **Private page**.

- **Page password**: at least 8 characters. It is stored as a hash; nobody can read
  it back. Leave the field empty later to keep the current one. A new password signs
  every visitor out.
- **Remember a visitor for**: 30 days, 1 day, or until the browser closes (at most
  12 hours, also for a browser that restores its tabs). After that the password is
  asked again. A shorter choice also applies to visitors who are already in.

Switching private off opens the page again and keeps the password for next time.
Every change is in the audit log, without the password.

## What is locked

One lock covers every public way into the page, on its path (`/status/{slug}`), on
the installation address for the default page, and on its own domain:

- the status page, incident pages and the history
- monthly reports, the CSV and the PDF
- the RSS feed, badges, the widget and `status.json` (see the key below)
- the public API (`/api/v1/...` and `/api/v1/pages/{slug}/...`)
- the subscribe form, and the token it asks for
- error pages: they show no name, logo or favicon of a private page
- the signed out screens of the admin (sign in, password reset, two factor): when
  the default page is private, they show no name, logo or favicon of it, and the
  status line and panel of the sign in page say nothing

A visitor without the password is sent to the lock screen at `/access` (or
`/status/{slug}/access`) and comes back to the address they asked for. The lock
screen names nothing of the page, not even its name or logo: on a page made for one
customer, the brand would name that customer. It does use the page's colour and
theme.

Every answer of a private page carries `Cache-Control: private, no-store` and
`X-Robots-Tag: noindex`, so no proxy or CDN keeps a copy and search engines leave
it out. A private page is never sent on to its own domain from the installation
address: that would show the domain to someone without the password. Its links and
the subscribe form stay on the address it was opened on as well. Each address needs
its own pass, so a visitor who uses both types the password twice.

Failed passwords are limited to 5 per address and page in 5 minutes, and to 100 per
page in an hour from all addresses together. Visitors who are in already keep their
access when the limit is reached.

A visitor signs out with **Sign out** in the footer of the page: the pass on that
device ends at once and the lock screen opens.

## Admins

Someone signed in to the admin who may see the page opens it without the password,
on the installation address. The browser then also gets a visitor's pass, so the
report downloads, the feed and the widget open there too. On a page's own domain
the admin session does not reach; use the password there.

## The key for the feed, badges and widget

A feed reader or a website cannot type a password. These addresses carry the page's
key instead, for example `/status/{slug}/feed.xml?key=...`. The key opens the feed,
the badges, `widget.json`, `status.json` and `embed.js`, nothing else: not the page, the
reports or the API.

**Reports → Share your status** lists the feed, the widget code and every badge
address with the key. The page form shows the key under **Show the key**.
**Renew key** makes a new one; the old key stops working at once.

The key is stored encrypted with `APP_KEY`. A visitor who has the password can see
the feed in their browser, but the RSS link in the footer carries no key: give the
keyed address to whoever should have it.

## The API

The read API of a private page needs an API token with access to that page. Without
one it answers `401` with `{"message": "This status page is private."}`. Writes are
unchanged: they always needed a token (or, for heartbeats, the heartbeat address).

## Subscribers

Subscribing needs the password first: the form is on the page. Mails keep coming.
Links in a mail of a private page are personal: signed, with the subscriber's
token. They open the page or the incident for that subscriber without the password
and stop working when the subscriber leaves or is removed. A forwarded mail lets in
whoever holds it, the way its unsubscribe link does. Unsubscribing and the
subscription preferences work without the password, as before.

## The fallback copy

The static fallback copy (Settings, General) never includes a private page. A copy
made before the page became private is removed from the destination when you save
the page, and again on the next run if that failed.

## When the plan ends

When a yearly key runs out, a private page stays private and keeps working: it never
opens by itself. You can still change its password, how long visitors stay in and
its key, and switch it off. Once switched off it cannot be switched on again, and no
other page can be made private, until the plan is renewed.

## What it is not

There is one password per page, shared by everyone who may see it; there are no
accounts or invitations per person, no single sign on for visitors and no address
allow lists. To shut everyone out, change the password and renew the key.
