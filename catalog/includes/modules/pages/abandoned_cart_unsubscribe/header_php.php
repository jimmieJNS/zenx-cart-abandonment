<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** zenX Cart Abandonment one-click unsubscribe (signed link from email). */
require_once dirname(__DIR__, 4) . '/includes/classes/ZenxCartAbandonmentManager.php';
$zenxAcMessage = 'This unsubscribe link is not valid.';
$zenxAcDone = false;
try {
    $manager = new ZenxCartAbandonmentManager();
    $cid = (int)($_GET['c'] ?? 0);
    $email = trim((string)($_GET['e'] ?? ''));
    $token = (string)($_GET['t'] ?? '');
    if ($cid > 0 && filter_var($email, FILTER_VALIDATE_EMAIL)
        && hash_equals($manager->unsubscribeToken($cid, $email), $token)) {
        $manager->addOptout($cid, $email, 'unsubscribe-link');
        $zenxAcDone = true;
        $zenxAcMessage = 'You have been removed from cart reminder emails. '
            . 'Order and account emails are not affected.';
    }
} catch (Throwable $e) {
    $zenxAcMessage = 'Something went wrong. Reply to the reminder email with STOP and we will remove you.';
}
$GLOBALS['zenxAcMessage'] = $zenxAcMessage;
$GLOBALS['zenxAcDone'] = $zenxAcDone;
