<?php
/**
 * zenX Cart Abandonment CLI runner.
 *
 *   php zenx_cart_abandonment_cron.php            # dry run, sends nothing
 *   php zenx_cart_abandonment_cron.php --send     # send now (all gates apply)
 *   php zenx_cart_abandonment_cron.php --auto     # hourly cron entry point:
 *                                              # sends once per day at/after
 *                                              # the configured send time
 *
 * Gates for any real send: plugin installed/enabled, automatic sending
 * enabled in admin, owner approval of the exact reviewed settings, and
 * global SEND_EMAILS=true. Schedule --auto hourly, for example:
 *   5 * * * * www-data /usr/bin/php /path/to/zc_plugins/ZenxCartAbandonment/v1.0.10/cron/zenx_cart_abandonment_cron.php --auto >> /path/to/private/abandoned-cart.log 2>&1
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
$pluginDir = dirname(__DIR__);
$webRoot = dirname(__DIR__, 4) . '/';
require $webRoot . 'includes/configure.php';
require $pluginDir . '/catalog/includes/classes/ZenxCartAbandonmentManager.php';

$mode = 'dry';
if (in_array('--send', $argv, true)) $mode = 'send';
if (in_array('--auto', $argv, true)) $mode = 'auto';

$manager = new ZenxCartAbandonmentManager();
$manager->ensureSchema();
$s = $manager->settings(true);
$tz = $manager->timezone();
$now = new DateTimeImmutable('now', $tz);
echo '[' . $now->format('Y-m-d H:i:s T') . "] zenX Cart Abandonment mode=$mode"
    . ' enabled=' . $s['ENABLED'] . ' approved=' . ($manager->isApproved() ? '1' : '0')
    . ' SEND_EMAILS=' . ($manager->sendEmailsEnabled() ? 'true' : 'false') . "\n";

if ($mode !== 'dry') {
    $cleanup = $manager->cleanupHistory();
    echo "History cleanup: retention {$cleanup['days']} day(s), deleted {$cleanup['deleted']} row(s).\n";
    $s = $manager->settings(true);
}

if ($mode === 'dry') {
    $result = $manager->candidates();
    $manager->recordDryRun($result);
    echo count($result['eligible']) . " recipient(s) would be emailed. Nothing sent.\n";
    foreach ($result['eligible'] as $cand) {
        echo '- customer ' . (int)$cand['customers_id'] . ' <' . $cand['customers_email_address'] . '>'
            . ' basket ' . $cand['basket_date'] . ' step ' . (int)$cand['step']
            . ' items=' . count($cand['items']) . "\n";
    }
    exit(0);
}

if ($mode === 'auto') {
    $sendTime = preg_match('/^\d{2}:\d{2}$/', (string)$s['SEND_TIME']) ? (string)$s['SEND_TIME'] : '10:30';
    $due = new DateTimeImmutable($now->format('Y-m-d') . ' ' . $sendTime, $tz);
    if ($now < $due) {
        echo "Not yet send time ($sendTime " . $tz->getName() . "). Nothing sent.\n";
        exit(0);
    }
    if ((string)$s['LAST_AUTO_RUN_DATE'] === $now->format('Y-m-d')) {
        echo "Already ran today. Nothing sent.\n";
        exit(0);
    }
}

$run = $manager->runSend($mode === 'auto' ? 'cron' : 'cli');
if ($run['blocked']) {
    echo 'Blocked by gates: ' . json_encode($run['gates']) . ". Nothing sent.\n";
    exit(0);
}
if ($mode === 'auto') {
    // Only a real (unblocked) run counts as today's run, so approving
    // later the same day still sends that day.
    $manager->saveSetting('LAST_AUTO_RUN_DATE', $now->format('Y-m-d'));
}
echo "Sent {$run['sent']}, failed {$run['failed']}.\n";
foreach ($run['recipients'] as $r) {
    echo '- customer ' . $r['customers_id'] . ' <' . $r['email'] . '> step ' . $r['step']
        . ' ' . ($r['ok'] ? 'sent' : 'FAILED') . "\n";
}
