# zenX Cart Abandonment v1.0.7

Single encapsulated Zen Cart 2.2.x plugin combining everything from
the predecessor manual abandoned-cart tool (manual email, contacted
tracking, recovered-sales report — original by JM Ivler et al.) and the
predecessor automatic-reminder tool (reminder sequences with dry-run approval,
opt-outs/unsubscribe, send history, retention auto-delete, CLI cron).

One admin page: Customers > zenX Cart Abandonment
(Abandoned Carts / Automatic Reminders / Results tabs; Automatic
Reminders has Overview & sending / Settings / Test email / Opt-outs /
Send history sub-tabs, each its own page).
Reports > zenX Cart Abandonment opens the Results tab.
Configuration > zenX Cart Abandonment holds all settings in
one group. Automatic sending is OFF and unapproved on install/migration
state is preserved; nothing sends until a dry run is reviewed and
approved, and global SEND_EMAILS must be true.

## Install / migration
Upload `ZenxCartAbandonment/v1.0.7/` under `zc_plugins/`, install in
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
`php zc_plugins/ZenxCartAbandonment/v1.0.7/cron/zenx_cart_abandonment_cron.php --auto`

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
path to `zc_plugins/ZenxCartAbandonment/v1.0.7/cron/zenx_cart_abandonment_cron.php --auto`.

## Uninstall / purge
Uninstall removes menu entries and all settings; data tables are kept.
Purge manually if wanted: DROP zenx_scart, zenx_abandoned_cart_reminders,
zenx_abandoned_cart_optouts, zenx_abandoned_cart_history.
External services: none.
