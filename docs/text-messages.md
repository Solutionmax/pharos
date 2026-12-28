# Text messages

Since 1.6.0 a status page can send a text (SMS) to a phone: **one when a public incident
is reported, and one when it is resolved**. Nothing in between, and nothing about
maintenance. For the people who have to know at once: customers with an SLA, or whoever is
on call. Everyone else is better served by email or a [webhook](subscribers.md).

Texts go out through your own [Twilio](https://www.twilio.com) account, set per status page.
They come with the **Supported** plan and up (the `multi_pages` right of the licence key), and
they are off until you set them up.

## Setting it up

You need a Twilio account with a phone number that can send SMS:

1. Create an account at Twilio and add credit. A trial account works for a first test, but
   it only texts numbers you verified at Twilio.
2. Buy a phone number with the **SMS** capability. Twilio asks for extra registration for some
   countries, the United States among them; do that first, or carriers there drop the texts.
3. In the Twilio console copy the **Account SID** (it starts with `AC`) and the **Auth token**.
4. In Pharos open **Subscribers**, and press **Set up** on the **Text message** row. This takes an
   administrator of the page. Fill in both, and the number.
5. Press **Save and switch on**. Pharos asks Twilio one read only question, whether this number is
   on this account and can send texts, and says which field is wrong when it is not. Nothing is
   stored or switched on until the answer is good, and no text is sent.

The auth token is stored encrypted and never shown again; leaving the field empty keeps it.

## Who gets texts

**Only people I choose** is the default. Visitors then see nothing about texts, and the public
addresses for it answer 404. **Everyone who signs up** adds a **Text message** tab under
"Get notified" on the status page.

Under **Subscribers**, **Manage** opens **Who gets texts**: groups, with people in them. An editor of
the page can change it, a viewer can read it.

- Make a group first, then **Add a person**: a name, a mobile number with its country code, and
  whether they hear about all services or about one. They need no code, and get a welcome text.
- **The tick** in front of a group or a person switches their texts on or off. Nobody is removed by it.
- **Edit** changes a person or moves them to another group. Another number gets a new welcome text.
- A group can be renamed, and removed when it is empty.
- People who signed up themselves are in **Signed up on the page**. Add the same number yourself and
  that person moves to your group.

Of a number only the last four digits are ever shown, on the screens and in the audit log. When
you go back from everyone to only people you choose, the sign ups stay stored but get nothing.

### Answering STOP

Anyone can answer **STOP** to a text. Twilio handles that itself and refuses every later text to them.
Pharos sees the refusal, shows **Answered STOP** and takes their tick away; you cannot put it back.
They can: by texting **START** to your number. Pharos tries again at the next incident, and once
Twilio accepts a text the mark is gone.

## What a text looks like

```
Northwind Hosting: Outbound email delayed. status.example.net/incidents/118
Northwind Hosting: Resolved after 42 min: Outbound email delayed. status.example.net/incidents/118
```

Every text is a single segment: at most 160 characters of the plain alphabet phones use for SMS. An
accent or a symbol outside it becomes the nearest plain letter, because one such character would
make the text twice or three times as expensive. A long title is shortened, the link never is.
Texts are in the language of the status page.

## What it costs

Twilio bills you directly; Pharos adds nothing. You pay a monthly amount for the number and an
amount per text, which depends on the country of the receiver and can differ a lot. Twilio lists both on
its pricing pages.

One incident costs about two texts per person. **Who gets texts** says how many people that
is now, and how many texts went out this month. A resolved incident nobody was told about yet costs one.

### The monthly limit

Under **Monthly limit** you set how many texts a page may send in a calendar month (UTC), 500 to
start with. Codes and welcome texts count. A text Twilio refused does not. At the limit texts stop until
the 1st, and the administrators get one email; email and webhook subscribers notice nothing.
With **Everyone who signs up** on, the last 50 texts of the month (half of a limit below 100) are kept for
the people you added.

## Visitors who sign up

A visitor leaves a number, gets a 6 digit code by text, and types it in. The code works for 10 minutes,
five tries at most, and only in the browser that asked for it. Until then the number is stored
nowhere but in that visitor's own session, encrypted.

Sign up forms that send texts attract **SMS pumping**: someone has your page send thousands of texts to
numbers they earn money on. Pharos limits that in several ways:

- **Countries that can sign up**: calling codes with commas between them, for example `+31, +32, +49`. It
  starts with the country of your own Twilio number. Other numbers are refused before
  anything is sent. A code stands for everyone who shares it: `+1` is the United States and Canada, but also
  much of the Caribbean, and `+7` is Russia and Kazakhstan. The countries of people you add
  yourself are not limited.
- One code a minute for a number, three an hour and five a day; five an hour for a visitor (an IPv6 network
  counts as one); 30 an hour and 100 a day for the page.
- The monthly limit above. Codes get at most half of what sign ups may use of it, so someone who keeps asking
  for codes cannot use up the texts of the people who did sign up.

Set the same countries at Twilio too, under **Messaging → Settings → Geo permissions**: that also stops
someone who got hold of your token.

The page never says whether a number is known already, over a limit or refused: the answer, and the
time it takes, are the same.

## When something goes wrong

`pharos:notify` sends the texts, every minute, after the mail. A second text costs money, so Pharos
claims a text before it calls Twilio, so a crash or a second run never sends it twice:

| What happened | What Pharos does |
|---|---|
| Twilio could not be reached, or asked to slow down | tries again on the next runs, three times in all |
| No answer in time, or an error at Twilio | does not try again: the text may have gone out. It counts towards the limit |
| Twilio refused it (wrong number, no credit, token replaced) | does not try again. It does not count |

The reason is in the `text_notifications` table and, without the number or the text, in the log.

## When the plan ends

When a yearly key runs out, texts keep going out and you can still manage the people and the settings.
Once switched off, texts cannot be switched on again until the plan is renewed. The people stay on the
list, and you can still remove them.

## Personal data

Per person Pharos stores the name you typed, the number (encrypted with `APP_KEY`, plus a keyed hash to find it
again and the last four digits), the services they chose and which texts went out when. **Remove**
deletes all of it, and so does deleting the page. The audit log keeps the name, or the last four digits. The CSV
exports under **Subscribers** hold no numbers. The number and the text also pass through Twilio, which
keeps its own message log; name it in your privacy statement.
