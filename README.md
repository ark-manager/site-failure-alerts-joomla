# Site Failure Alerts for Joomla

The failures that cost the most make no noise. The site opens, uptime is green — and the scheduled
tasks stopped when the lazy scheduler was switched off, the VirtueMart shop has taken no orders
since the payment plugin was updated, or the mail server stopped answering. Nobody notices until a
customer complains.

Site Failure Alerts checks the site at most every 15 minutes, after a page has been sent to a
visitor, and e-mails you when:

- **Scheduled tasks are not running** (overdue), **keep failing**, or are **stuck locked**.
- **The shop stopped taking orders** — VirtueMart or HikaShop, for the hours you choose (only for
  shops that actually sell: at least 3 orders in the last 30 days).
- **Paid orders are left waiting** to be shipped.
- **Forms went silent** — RSForm! Pro or Convert Forms, for the hours you choose.
- **The mail server set in Global Configuration does not answer**, or the watch's own alert could
  not be sent. (Joomla only records a failed e-mail in debug mode, so other extensions' failed
  e-mails cannot be counted.)
- **The home page is blank or not answering.**
- **A new Super User appears** — the classic sign of a break-in.

One e-mail when something goes wrong, one when it is back to normal. Open problems also show to
Super Users on the administrator home page.

## Install

Extensions → Install → upload the zip. Then System → Plugins → "System - Site Failure Alerts":
enable it and set the alert address.

## Privacy

Counts and dates only — never a name, address, amount or message. No call to any outside service:
the only request is to your own home page, and the only thing that leaves the site is the alert.
Its state lives in one small table, removed on uninstall.

## What it does not do

It watches one site with fixed thresholds you choose. It does not learn what is normal for each
site, rank problems across a portfolio, watch the server itself, or fix anything.

## Looking after many client sites?

[Agency Resource Keeper](https://www.ark-manager.com/) reads every site and server your agency looks
after against its own normal, and gives your team one prioritised list: what needs a person now,
what can wait, and what can be left alone.

Joomla 4.1+ / 5.x · PHP 8.1+ · GPL-2.0-or-later.

## Read more

- [Why we built it: thirty years of deciding what to fix first](https://www.ark-manager.com/why-we-built-it/)
- [Joomla scheduled tasks not running: the lazy scheduler and the quiet night](https://www.ark-manager.com/joomla-scheduled-tasks-not-running/)
- [Free site failure alerts for every platform](https://www.ark-manager.com/free-site-failure-alerts/)
