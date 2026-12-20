<?php
return [
    'pluginVersion' => 'v1.0.3',
    'pluginName' => 'zenX Cart Abandonment',
    'pluginDescription' => 'One abandoned-cart tool: cart list with manual bulk email, contacted tracking and recovered-sales report, plus automatic reminder sequences (delays, editable templates, optional existing coupon, dry-run recipient review and owner approval before anything can send, opt-outs/unsubscribe, send history with merchant-set auto-delete, CLI cron). One plugin, one Customers > zenX Cart Abandonment page with Abandoned Carts / Automatic Reminders / Results tabs. Migrates Recover Cart Sales and zenX Abandoned Cart settings, history and opt-outs; automatic sending stays off until dry-run approved.',
    'pluginAuthor' => 'zenX (based on Recover Cart Sales by JM Ivler et al.)',
    'pluginId' => 0,
    'changelog' => 'v1.0.3 2026-12-17: mail headers fixed so reminder/test emails stop scoring as spam - MIME-Version and 8bit Content-Transfer-Encoding added, X-Mailer carries a version, and Reply-To is omitted when it equals the recipient (test sent to the store sales address was filed in Junk: rspamd REPLYTO_EQ_TO_ADDR +5, MISSING_MIME_VERSION +1.95, R_BAD_CTE_7BIT +1.05); subject is MIME-encoded. No settings or data changes; update the cron path to v1.0.3. v1.0.2 2026-12-17: fresh-install fixes - pluginAuthor shortened to fit Plugin Manager (64-char limit); RCS_REPORT_ODD_STYLE description reworded so Zen Cart no longer converts a word in it to an actual empty value and fails the install; plugin folder and all internal names renamed to zenX (ZenxCartAbandonment folder, zenx_cart_abandonment admin page/files, ZenxCartAbandonmentManager class), with installer migration from the pre-rename registration and admin pages - settings keys and zenx_ tables unchanged, delete the old plugin folder after installing and update the cron path. v1.0.1 2026-12-17: database tables renamed to zenx_ prefix (installer migrates legacy table names preserving data; uninstall/purge lists zenx_ tables only). v1.0.0 New single module replacing Recover Cart Sales + zenX Abandoned Cart: manual sends, automatic reminders, opt-outs, history, retention auto-delete (default 14 days, 0=off), settings and cron in one encapsulated plugin. Installer migrates both predecessors (settings/history/opt-outs preserved, old menus and plugin registrations removed). Automatic sending remains off/unapproved until dry-run reviewed and approved.',
    'github_repo' => '',
    'zcVersions' => ['v2.2.0', 'v2.2.1', 'v2.2.2'],
    'pluginGroups' => [],
    'removesOldVersions' => true,
];
