# Alerts

Hear at once when something happens to your server, where you already are: on Zrzur, by email, on Telegram or ntfy, or at an address of your own.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The page Alerts of a server with its alerts](art/page.webp)

## What you get

A page "Alerts" on every server. An alert is one sentence: "When the server crashes, tell #staff on Zrzur."

- **What**: the server started, was stopped, crashed, stays offline for some minutes, is back; memory, disk or processor over a value for some minutes; an
  installation or a backup finished or failed; and chosen things from the activity log: a helper added or removed, files or a backup deleted, the password
  of a database or of an account changed.
- **Where**: a Zrzur webhook, any public https address (JSON with a signature), your own email through the mailer of the panel, a Telegram bot of your own, a topic on ntfy, or a webhook in the format of Slack. Telegram, ntfy and Slack were tried against a pretended service only, not against the real ones: press "Send a test" after adding one. **Send a
  test** says in plain words whether it arrived.
- **Ready sets** to take with one press: only trouble, nearly full, who changes what, is it open.
- **Not noisy**: a server that crashes again and again is one message with a count. The same thing within some minutes is put together. Quiet hours in your
  time zone, with the rest afterwards. A limit per hour. A pause before a warning is repeated. "Tell me when it is over".
- **History**: what was sent, what waits, what failed and why. A place that fails ten times in a row is paused, and its person gets an email about it.

The owner of the panel has the same page under Admin, Alerts, for all servers together, and for nodes that do not answer.

In English, Arabic, German, French, Spanish, Russian and Chinese. Each place has its own language and time zone.

- **Uptime monitor**: give a server the push address of your monitor (Uptime Kuma, type Push, 60 seconds, one retry or more) and it is called once a minute while the server runs. Nothing is sent while it does not run, so the monitor notices by the missing call, also when the panel itself stands still.
- **Above the console**: while an alert of the server is open (a crash, offline, memory, disk, processor, a failed backup or installation with "when it is over"), a line says so.

## Every feature in pictures

### Take a ready set

Choose the place and press one of four sets.

![The card Ready sets with four sets of alerts](art/ready.webp)

### Add a place

A Zrzur webhook or an address of your own, with language, time zone and quiet hours.

![The card Add a place with the steps for a Zrzur webhook](art/place.webp)

### Make an alert

It is one sentence: what happens, and who should hear it.

![The card New alert with the kinds of events and the places](art/new.webp)

### See alerts and places

Each alert can be switched off. Each place can be tested.

![The page with seven alerts and three places](art/full.webp)

### See what was sent

Sent, waiting and failed messages, with the reason.

![The history with sent messages and one that did not arrive](art/history.webp)

### Watch the whole panel

The owner has the same page for all servers together, and for nodes.

![The page Alerts of the whole panel](art/panel.webp)

### Telegram, ntfy and Slack's format

Three more places. Tried against pretended services only, not the real ones: send a test after adding one.

![The dialog Add a place with Telegram chosen](art/telegram.webp)

### An open alert above the console

While something one of your alerts watches is wrong, the console page says what and since when.

![The console of a server with the line Open alerts above it](art/open.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The page Alerts in Arabic, laid out right to left"> <img src="art/phone.webp" width="26%" alt="The page Alerts on a phone">

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/byteprinthq/alerts/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our free page [Byteprint](https://github.com/byteprinthq/byteprint#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [byp](https://github.com/byteprinthq/byteprint) is our free tool for the machine the panel runs on. It installs, updates and takes back:

    byp install https://github.com/byteprinthq/alerts

The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

## Settings

Admin, Extensions, Alerts:

| Setting | At the start | |
| --- | --- | --- |
| Where alerts may go | all four | Places of a kind that is not allowed any more get nothing |
| Alerts per server | 30 | Alerts that are there already stay |
| Places per server | 10 | Places that are there already stay |
| Messages to one place in an hour, at most | 30 | More than that waits and is put together |
| Messages of the whole panel in an hour, at most | 1000 | Tests, changed counts and tries that failed count too. More than that waits; a test is refused |
| More ports than 443 | none | For addresses people type. With every port you add, people can find out whether something answers there |
| Keep the history, in days | 30 | |

The limit for the whole panel is one for all: a few servers with many places can use it up for the others. Tests have limits of their own: 6 an hour to one
place and 12 an hour for one person.

## With Zrzur Bot

Without Zrzur Bot nothing changes. With it:

- "Zrzur, to me" stands first among the places: the private chat with the bot, no webhook address to paste. While a person has not connected Zrzur it arrives by email.
- The owner of a server hears privately when an alert finds it crashed, staying offline, short of memory, full on disk or failing to install, if they chose that under Notifications. About one server and thing at most once in 30 minutes.

**One of the two speaks, never both.** Where the server has a live card of the bot, the bot reports its crash to the owner; the bot also reports finished and failed backups, finished installations and new people with access. Alerts then stays quiet towards the owner: no private message of its own and nothing into their "Zrzur, to me" place. Channels, email and own addresses that somebody added in Alerts get their messages as always. Switch the bot's message off under Notifications and Alerts speaks instead.

## With Plans

With the extension Plans you decide per group of eggs whether a server has Alerts at all, how many places it may have and where new places may go. The settings
above stay: both apply, the stricter wins. Lowering takes nothing away: places that exist keep working. While it is closed for a server, its page is gone and
no new alerts of that server go to its own places; your alerts for the whole panel go on. Without Plans nothing changes.

## Rights

| Right | |
| --- | --- |
| `ext.alerts.view` | See alerts, places and history. Needed to get alerts too |
| `ext.alerts.manage` | Make, change and delete alerts and places, send tests, make a new key for the signature |

Alerts about backups need `backup.read` as well, those about helpers `user.read`, those from the activity log `activity.read`. Without
that right the page only says that there is one more alert; it cannot be read, changed, switched off or deleted, nor silenced through the place it goes to, and its
messages are not in the history. Making another key for such a place is refused as well.

The key for the signature is shown to the person who gave the address and to the owner of the server. Somebody else can make a new one and sees it once; the
activity log says so. When another person gives a new address, the place gets a new key.

A place belongs to the person who added it. When they lose access to the server, nothing is sent there any more, and the page says why; somebody who is still
there may keep using a webhook with one press. When the server gets a new owner, nothing is sent to the places from before, and the new owner sees neither
their names nor the old history.

## What leaves your panel

A message goes only to the places people added, sent by the queue of the panel: the name of the server, what happened and when, a link to the panel, and for some
alerts the user name of a person or the names of up to five files, databases or backups. Never an IP address or an email address of a person.

- `api.zrzur.com`, or the Zrzur at your own address, for webhooks.
- The https address somebody gave.
- `api.telegram.org`, `ntfy.sh` or `hooks.slack.com` (or the address of an own ntfy or Slack-like service), where somebody added such a place.
- The push address of an uptime monitor: a plain call without any content, once a minute while the server runs.
- The mail server of the panel, to the account address of the person who added it. Nobody can enter the address of somebody else.

**Is the account address confirmed?** The panel does not know: Pterodactyl v2 has no such state for an account. Somebody who gives a wrong address in their account
sends their alerts there.

Addresses of webhooks are kept encrypted and never shown again, not to administrators either. Only https, port 443 and public addresses are called, the address found is
the address called, redirects are not followed, and an answer may take ten seconds and be 64 KB. Names cannot mention anybody: `allowed_mentions` is empty for Zrzur, and Telegram, ntfy and Slack get plain text in which no name calls anybody.

For an address of somebody's own, people only read "It arrived" or "It did not answer as expected". Which answer it was, and whether a name is unknown or leads into a
private network, is only shown to administrators, so that nobody can look around in a network with it. How long an answer took can still be noticed.

## Your own address

This address is for hearing of the servers and nodes named in your alerts; a program that should get every event the panel records is served by [Hooks](https://github.com/byteprinthq/hooks).

A POST with JSON:

```json
{
  "id": 812,
  "event": "crash",
  "good_again": false,
  "text": "Survival crashed.",
  "details": ["3 times from 14:02 to 14:07"],
  "link": "https://panel.example.com/server/1a2b3c4d",
  "panel": "https://panel.example.com",
  "about": [
    { "type": "server", "name": "Survival", "link": "https://panel.example.com/server/1a2b3c4d", "count": 3,
      "first_at": "2026-12-23T14:02:10Z", "last_at": "2026-12-23T14:07:41Z", "values": {} }
  ]
}
```

`event` is one of `start`, `stop`, `crash`, `offline`, `back`, `memory`, `disk`, `cpu`, `installed`, `install_failed`, `backup_done`, `backup_failed`, `helper_added`,
`helper_removed`, `files_deleted`, `backup_deleted`, `database_password`, `password`, `node`, `test`.

Check the signature before you believe it. The key is on the page: the menu of the place, Show key.

```php
$body = file_get_contents('php://input');
$mine = 'sha256='.hash_hmac('sha256', $_SERVER['HTTP_X_ALERTS_TIME'].'.'.$body, $key);
$real = hash_equals($mine, $_SERVER['HTTP_X_ALERTS_SIGNATURE']) && abs(time() - (int) $_SERVER['HTTP_X_ALERTS_TIME']) < 300;
```

Answer with any 2xx within ten seconds. Otherwise it is tried again after 1, 5, 15 and 60 minutes; 4xx (except 408, 425 and 429) and redirects are not tried
again. After a lost answer the same message can come twice: `X-Alerts-Id` stays the same.

## Good to know

- Servers are looked at once a minute, with one question to each node however many servers it has. With 516 servers made up for the test that took less than a
  second and 12 questions to the database, on a busy test computer and without the way to a real node.
- The node does not say why a server went off. It counts as a crash when nobody stopped it in the panel, no schedule did, and its last lines do not say that it
  was closed in order. That takes two to three minutes to be sure. A game that closes itself without a word looks like a crash.
- Email and your own address wait three minutes for the next crash, ten at most, because a mail cannot be changed later. On Zrzur the first crash
  is told at once and the count in that message is brought up to date.
- "Stays offline" counts from the next time the server goes off, whoever stopped it.
- When a worker is stopped in the middle of sending, nobody knows whether the message arrived. It is marked as failed and not sent twice.
- After a node or the panel was away for more than three minutes, what happened in between is not guessed.
- A Zrzur at an address of its own needs webhooks switched on.
- The panel's own activity page shows its sentences only in English. For any other language it needs the extension [Languages](https://github.com/byteprinthq/languages); the pages of this extension do not.

## What was tried how

Zrzur, the web address, Telegram, ntfy, Slack's format and the push address of an uptime monitor were only tried with a pretended receiver that answers
as their public documentation says, never with the real services: we have no accounts there. Email
was only tried with the mailer that writes into the log. Crashes were tried with a pretended game on a real node, not with a real Minecraft server.
500 alerts at once with three workers were sent in 25 to 39 seconds to the pretended receiver, each once; the limit of the service itself will make it slower.
"A node does not answer" was tried with a made-up node, not by switching a real one off.
Light colours were tried with a made-up light theme.

## Remove it

    byp remove alerts

Alerts, places, history and settings are deleted with it; only entries in the activity log of the panel stay. If you switched it off before, the panel does not tell it
that it is being removed, so switch it on again first, or delete the nine tables `alertx_…` and the row ending in `create_alertx_tables` in `migrations` by hand.
`byp off alerts` stops everything and keeps it. Webhooks you made on Zrzur are yours: delete them there.

## Build it yourself

    byp dev

`tests/units.php` tries what calculates, `tests/keys.mjs` that no word is missing. `tests/up.sh <panel>` starts the pretended receiver beside a test panel, `tests/rules.php` asks every route and sends
through the real worker, `tests/down.sh <panel>` takes it away again. Never use them on a panel people need.

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
