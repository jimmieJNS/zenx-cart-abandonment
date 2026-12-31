# zenX Cart Abandonment v1.0.15

Single encapsulated Zen Cart 2.0.0 through 2.2.3 plugin combining everything from
the predecessor manual abandoned-cart tool (manual email, contacted
tracking, recovered-sales report — original by JM Ivler et al.) and the
predecessor automatic-reminder tool (reminder sequences with dry-run approval,
opt-outs/unsubscribe, send history, retention auto-delete, CLI cron).

One admin page: Customers > zenX Cart Abandonment
(Carts / Automatic Reminders / Results tabs; Automatic
Reminders has Overview & sending / Settings / Test email / Opt-outs /
Send history sub-tabs, each its own page).
Reports > zenX Cart Abandonment opens the Results tab.
Configuration > zenX Cart Abandonment holds all settings in
one group. Automatic sending is OFF and unapproved on install/migration
state is preserved; nothing sends until a dry run is reviewed and
approved, and global SEND_EMAILS must be true.

## Install / migration
Upload `ZenxCartAbandonment/v1.0.15/` under `zc_plugins/`, install in
Plugin Manager. Installer is idempotent and non-destructive: creates
tables if missing, inserts only missing settings, migrates predecessor
configuration groups into one, deregisters predecessor admin pages and
plugin_control rows (JnsAbandonedCart, JnsRecoverCartSales), registers
the single new page set. Settings keys/tables keep their existing names
(RCS_*, ZENX_ABANDONED_CART_*, zenx_scart, zenx_abandoned_cart_*) so history,
opt-outs and approval state carry over untouched.

After installing: delete old plugin folders
(`zc_plugins/JnsAbandonedCart`, `zc_plugins/JnsRecoverCartSales`),
classic predecessor webroot files
(`YOUR_ADMIN/recover_cart_sales.php`, `stats_recover_cart_sales.php`,
related language/extra_datafiles, `email/email_template_recover_cart_sales.html`),
and update cron to hourly:
`php zc_plugins/ZenxCartAbandonment/v1.0.15/cron/zenx_cart_abandonment_cron.php --auto`

### Upgrading from v1.0.1 or earlier (plugin renamed in v1.0.2)

v1.0.2 ships under the new plugin folder `ZenxCartAbandonment`
(earlier releases used a different folder name). Upload
`zc_plugins/ZenxCartAbandonment/v1.0.2/`, then install it in
Admin > Modules > Plugin Manager. Do not uninstall the old version
first (that deletes its settings). The installer migrates the old
registration automatically: the old plugin entry and admin pages are
removed and admin-profile access moves to the new pages. Settings
keys (`RCS_*`, `ZENX_ABANDONED_CART_*`) and the `zenx_` tables are
unchanged, so history, opt-outs and approval state carry over
untouched. After the new version shows as installed and enabled,
delete the old plugin folder from `zc_plugins/` and update the cron
path to `zc_plugins/ZenxCartAbandonment/v1.0.15/cron/zenx_cart_abandonment_cron.php --auto`.

## Uninstall / purge
Uninstall removes menu entries and all settings; data tables are kept.
Purge manually if wanted: DROP zenx_scart, zenx_abandoned_cart_reminders,
zenx_abandoned_cart_optouts, zenx_abandoned_cart_history.
External services: none.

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
