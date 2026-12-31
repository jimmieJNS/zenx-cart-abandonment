# zenX Cart Abandonment — Instructions

## Where
Admin > **Customers > zenX Cart Abandonment** (three tabs).
Settings: **Configuration > zenX Cart Abandonment** plus the
Automatic Reminders tab. Report: **Reports > zenX Cart Abandonment** (Results tab).

## Carts tab (manual)
1. Set "Show for last N days" and click Go.
2. Every cart shows its contacted status as a badge: green
   **CONTACTED ✓** with the contacted date, or amber **NOT CONTACTED**
   (row tint matches; matched order is blue). "Safe" carts are
   pre-checked per settings; opted-out customers cannot be checked
   and are always skipped.
3. Edit subject/PS if wanted, then **Send Email** to checked customers.
   They are marked contacted and the send is recorded in Send history.
4. **Set Contacted** (shown only on NOT CONTACTED carts) marks without
   emailing; contacted carts show the green CONTACTED ✓ badge instead.
   **Delete** removes the customer's saved cart.

## Automatic Reminders tab
Sub-tabs: Overview & sending / Settings / Test email / Opt-outs /
Send history — each its own page. Settings are in collapsible
sections with a search box and a sticky Save bar.
Automatic sending starts **OFF**. Nothing emails customers until you
dry-run, review the recipient list, and approve.
1. **Settings** — sequence delays, maximum reminders, ignore carts older
   than, maximum per run, send time + timezone, sender/reply-to, store
   address, optional existing coupon, templates 1–3, and send-history
   auto-delete days (default 14, 0 = off).
2. **Test email** to yourself first.
3. **Dry run** — exactly who would be emailed; nobody is emailed.
4. **Approve & enable** — reminders send once a day at/after send time
   via hourly cron. **Pause** stops anytime. Changing a sending setting
   turns it off until a new dry run is approved — on purpose.
5. **Opt-outs** — unsubscribe link in every email; add STOP replies here.
   Opt-outs also block manual sends.
6. **Send history** — automatic, manual, test and failed sends; rows
   older than the retention setting auto-delete on admin load + cron.

## Results tab
Customers contacted in the date range who then ordered, with order
date/status/amount and recovery percentage.

## Upgrading from v1.0.1 or earlier (plugin renamed in v1.0.2)

v1.0.2 ships under the new plugin folder `ZenxCartAbandonment`.
Upload `zc_plugins/ZenxCartAbandonment/v1.0.2/`, then install it in
Admin > Modules > Plugin Manager — do not uninstall the old version
first. The installer migrates the old registration and admin pages
automatically; settings, history, opt-outs and approval state are
unchanged. After the new version shows as installed and enabled,
delete the old plugin folder from `zc_plugins/` and update the cron
path to the new folder/version.

## Migration
Replaces the predecessor abandoned-cart tools. Do not uninstall
either first (that deletes settings) — install this plugin and it
migrates settings/history/opt-outs and removes the old menus and
plugin registrations. Then delete the old plugin folders, classic
predecessor webroot files, and point cron at
`cron/zenx_cart_abandonment_cron.php --auto` hourly.

## v1.0.8 (2026-12-23)

Zen Cart 2.0.0-2.2.3 compatibility: installer configuration key writes/deletes wrapped for 2.0.0 (no ScriptedInstallHelpers). Installer executeUpgrade() signature made compatible with the 2.0.0 parent (optional $oldVersion).

## v1.0.9 (2026-12-23)

A customer who has already been **sent a quote** (zenX Quote-to-Order, matched by account or email, sent on/after the cart date) now shows **Contacted** on the Carts list with the quote sent date, is not pre-checked for manual email, and is skipped by automatic reminders — they have already been contacted about that cart. If they add to the cart again after the quote was sent, the cart counts as uncontacted again. The dry-run report counts these as "quote already sent". No settings or database change; upgrade via Plugin Manager, delete the old version folder, and update the cron path to `zc_plugins/ZenxCartAbandonment/v1.0.11/cron/zenx_cart_abandonment_cron.php --auto`.


## v1.0.10 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
- Uninstall now removes the plugin's Configuration section once its settings are deleted (a shared section is kept while another plugin still uses it), so no empty section is left behind.

## v1.0.11 (2026-12-30)

Automatic reminders are now multipart/alternative: branded HTML part (store header with logo, navy product table, cart button) plus the exact merchant plain-text template as the text part. Manual cart email branded the same way; dry-run preview shows the HTML. Direct mail() (including admin test send) now respects SEND_EMAILS. The email format is part of the approval hash, so automatic sending pauses until a fresh dry run is reviewed and approved. Update the cron path to v1.0.11.

## v1.0.14 (2026-12-30)

Admin list pagination: **Carts** opens most-recent-first with server
search (customer / email / phone / product), an
Uncontacted / Contacted / Opted-out filter with counts, and paging by
cart (the manual email goes to checked customers on the page shown).
**Send history** and **Opt-outs** search, filter (history status +
date range) and page instead of the old 50/200-row caps. **Results**
searches and pages recovered sales; window totals are unchanged.
Counts on the Carts/Results tabs and the Opt-outs/Send-history
sub-tabs. New **Admin list rows per page** setting (default 25;
10/25/50/100 in the filters) is display-only and outside the approval
hash, so automatic sending on/off, dry-run approval and the history
auto-cleanup are unchanged. Update the cron path to
`zc_plugins/ZenxCartAbandonment/v1.0.14/cron/zenx_cart_abandonment_cron.php --auto`.

## v1.0.13 (2026-12-30)

Hardcoded-settings audit: send timezone package default is now blank = store timezone (shops that set a timezone keep it); manual-email default subject and test-email subject prefix are settings. Automatic sending remains off until dry-run approval, unchanged.

## v1.0.15 (2026-12-31)

Carts list contacted status is now unmistakable: every cart shows a
green **CONTACTED ✓** badge with the contacted date under it, or an
amber **NOT CONTACTED** badge. The customer-row tint and the legend
chips match (amber = not contacted, green = contacted, blue = matched
order; light and dark admin). The **Set Contacted** button — and its
form — now appears **only on uncontacted carts**; a contacted cart
shows the green CONTACTED ✓ badge with its date at the bottom instead,
so there is no button inviting a second contact. Display only: no
settings, data, handlers or email changes; automatic sending on/off
and dry-run approval are unchanged. Update the cron path to
`zc_plugins/ZenxCartAbandonment/v1.0.15/cron/zenx_cart_abandonment_cron.php --auto`.
