# Changelog

## 1.1.1

- The panel reacts quicker: the look of the dialogs no longer makes the browser go over the whole page again after every small change on it
- In a window that is not tall the buttons of a long form stay in sight
- In Arabic with the extension Languages the headings of the dialogs begin at the edge like everything else
- One job on the schedule of the panel instead of four
- What asks a node or calls a monitor runs in the queue of the panel, no longer inside its schedule: a node that is slow holds up no schedule of a server

## 1.1.0

- New places: Telegram (a bot of your own), ntfy, and webhooks in the format of Slack. Tokens and addresses are kept encrypted and never shown
  again. These three were tried against a pretended service only, not against Telegram, ntfy or Slack themselves
- A push address of an uptime monitor (Uptime Kuma, type Push) for each server: called once a minute while it runs
- Above the console: a line while an alert of the server is open
- The README says which extension serves programs

## 1.0.1

- The browser's back button leads from the history back to the alerts instead of leaving the page, and a reload stays in the history.
- Every page of the panel starts faster: the addresses of Alerts are only read when somebody asks for them

## 1.0.0

- With Zrzur Bot: a place without any address, private messages to the owner, never twice with the bot
- Works with Plans: which eggs have Alerts, number of places and where new ones may go
- Alerts for a server and for the whole panel, to Zrzur, an address of your own and email
- Ready sets, quiet hours, one message for a crash loop, a word when it is over
- Tests with the real answer, history, pause after failures
- What a person may not see they cannot change, silence or read by its number either
- Only port 443 at first, limits for tests and for the whole panel, one plain answer for addresses of one's own
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour
