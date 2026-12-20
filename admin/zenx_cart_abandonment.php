<?php
/**
 * zenX Cart Abandonment — combined zenX update.
 *
 * One admin page, three tabs:
 *  - tab=carts   (default) Original zenX Cart Abandonment manual tool:
 *                abandoned-cart list, contacted/matched highlighting,
 *                bulk manual email, set contacted, delete cart.
 *  - tab=auto    Automatic reminder sequence (formerly zenX Abandoned
 *                Cart): settings, dry run, owner approval gate, test
 *                send, opt-outs, send history.
 *  - tab=results Recovered-sales report (formerly stats page).
 *
 * Original zenX Cart Abandonment: JM Ivler / Aalst / willross / Lane Roathe /
 * iChoze / swguy, GPL. zenX update.
 * Manual sends respect automatic-reminder opt-outs and are recorded in
 * the shared send history; automatic sends update zenx_scart contacted dates.
 */
require 'includes/application_top.php';
global $db, $messageStack, $currencies;
require DIR_WS_CLASSES . 'currencies.php';
$currencies = new currencies();
if (function_exists('zen_get_zcversion') && zen_get_zcversion() >= '1.5.8') {
    $languageLoader->loadExtraLanguageFiles(DIR_WS_LANGUAGES, $_SESSION['language'], FILENAME_MAIL . '.php', '/');
}
require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxCartAbandonmentManager.php';
$manager = new ZenxCartAbandonmentManager();
$manager->ensureSchema();
$cleanup = $manager->cleanupHistory();
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$tokenField = '<input type="hidden" name="securityToken" value="' . $e($_SESSION['securityToken'] ?? '') . '">';
$tab = (string)($_GET['tab'] ?? 'carts');
if (!in_array($tab, ['carts', 'auto', 'results'], true)) $tab = 'carts';
$dryResult = null;
$preview = null;
$manualReport = null;

function rcs_cfg(string $key, string $default = ''): string
{
    return defined($key) ? (string)constant($key) : $default;
}
function rcs_date_short($rawDate): string
{
    $rawDate = (string)$rawDate;
    if (strlen($rawDate) !== 8 || !ctype_digit($rawDate)) return $rawDate;
    $ts = mktime(0, 0, 0, (int)substr($rawDate, 4, 2), (int)substr($rawDate, 6, 2), (int)substr($rawDate, 0, 4));
    return $ts ? date(DATE_FORMAT, $ts) : $rawDate;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && !hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)($_POST['securityToken'] ?? ''))) {
    $messageStack->add_session('Security token mismatch.', 'error');
    zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=' . $tab));
}

/* ---------- Manual actions (original zenX Cart Abandonment) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['rcs_action'])) {
    $rcsAction = (string)$_POST['rcs_action'];
    if ($rcsAction === 'delete' || $rcsAction === 'setcontacted') {
        $cid = (int)($_POST['customer_id'] ?? 0);
        $cust = $db->Execute("SELECT customers_firstname, customers_lastname FROM " . TABLE_CUSTOMERS
            . " WHERE customers_id=" . $cid . " LIMIT 1");
        $name = $cust->EOF ? ('#' . $cid)
            : trim($cust->fields['customers_firstname'] . ' ' . $cust->fields['customers_lastname']);
        if ($rcsAction === 'delete') {
            $db->Execute("DELETE FROM " . TABLE_CUSTOMERS_BASKET . " WHERE customers_id=" . $cid);
            $db->Execute("DELETE FROM " . TABLE_CUSTOMERS_BASKET_ATTRIBUTES . " WHERE customers_id=" . $cid);
            $messageStack->add_session(MESSAGE_STACK_CART_CUSTOMER . $name . ' (ID ' . $cid . ')'
                . MESSAGE_STACK_DELETE_SUCCESS, 'success');
        } else {
            $manager->markContacted($cid);
            $messageStack->add_session(MESSAGE_STACK_CUSTOMER . $name . ' (ID ' . $cid . ')'
                . MESSAGE_STACK_SETCONTACTED, 'success');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT,
            'tab=carts&tdate=' . (int)($_POST['tdate'] ?? rcs_cfg('RCS_BASE_DAYS', '30'))));
    }
    if ($rcsAction === 'sendmail') {
        $manualReport = rcs_send_manual($manager, $db, $currencies);
    }
}

/** Original manual bulk email, with opt-out skip + shared history. */
function rcs_send_manual($manager, $db, $currencies): array
{
    $report = ['sent' => [], 'skipped_optout' => [], 'rows' => []];
    $subject = trim((string)($_POST['subject'] ?? ''));
    if ($subject === '') $subject = EMAIL_TEXT_SUBJECT;
    $psText = trim((string)($_POST['message'] ?? ''));
    $psHtml = trim((string)($_POST['message_html'] ?? ''));
    foreach ((array)($_POST['custid'] ?? []) as $rawCid) {
        $cid = (int)$rawCid;
        if ($cid <= 0) continue;
        $cust = $db->Execute("SELECT customers_firstname, customers_lastname, customers_email_address
            FROM " . TABLE_CUSTOMERS . " WHERE customers_id=" . $cid . " LIMIT 1");
        if ($cust->EOF) continue;
        $fname = (string)$cust->fields['customers_firstname'];
        $lname = (string)$cust->fields['customers_lastname'];
        $emailAddr = trim((string)$cust->fields['customers_email_address']);
        if ($manager->isOptedOut($cid, $emailAddr)) {
            $report['skipped_optout'][] = trim($fname . ' ' . $lname) . ' <' . $emailAddr . '>';
            continue;
        }
        $basket = $db->Execute("SELECT cb.products_id, cb.customers_basket_quantity,
                pd.products_name, p.products_model
            FROM " . TABLE_CUSTOMERS_BASKET . " cb
            LEFT JOIN " . TABLE_PRODUCTS . " p ON p.products_id=cb.products_id
            LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
              ON pd.products_id=cb.products_id AND pd.language_id=" . (int)$_SESSION['languages_id'] . "
            WHERE cb.customers_id=" . $cid . "
            ORDER BY cb.customers_basket_date_added DESC");
        $mline = '';
        $rows = [];
        $total = 0.0;
        while (!$basket->EOF) {
            if (empty($basket->fields['products_name'])) { $basket->MoveNext(); continue; }
            $qty = (float)$basket->fields['customers_basket_quantity'];
            $price = (float)zen_get_products_actual_price((int)$basket->fields['products_id']);
            $total += $qty * $price;
            $rows[] = ['model' => (string)$basket->fields['products_model'],
                'name' => (string)$basket->fields['products_name'],
                'qty' => $qty, 'price' => $price];
            $mline .= $basket->fields['customers_basket_quantity'] . ' x ' . $basket->fields['products_name'] . "\n";
            $url = zen_catalog_href_link(FILENAME_PRODUCT_INFO, 'products_id=' . (int)$basket->fields['products_id']);
            $mline .= '   <blockquote><a href="' . $url . '">' . $url . "</a></blockquote>\n\n";
            $basket->MoveNext();
        }
        if ($rows === []) continue;

        $email = '';
        if (rcs_cfg('RCS_EMAIL_FRIENDLY', 'true') === 'true') {
            $email .= EMAIL_TEXT_SALUTATION . $fname . ' ' . $lname . ',';
        } else {
            $email .= STORE_NAME . "\n" . EMAIL_SEPARATOR . "\n";
        }
        $orders = $db->Execute("SELECT orders_id FROM " . TABLE_ORDERS . " WHERE customers_id=" . $cid . " LIMIT 1");
        $email .= sprintf($orders->EOF ? EMAIL_TEXT_NEWCUST_INTRO : EMAIL_TEXT_CURCUST_INTRO, $mline);
        $email .= EMAIL_TEXT_BODY_HEADER . $mline . EMAIL_TEXT_BODY_FOOTER;
        $email .= (defined('EMAIL_USE_HTML') && EMAIL_USE_HTML === 'true')
            ? '<a href="' . zen_catalog_href_link(FILENAME_DEFAULT) . '">' . STORE_OWNER . "\n"
                . zen_catalog_href_link(FILENAME_DEFAULT) . '</a>'
            : STORE_OWNER . "\n" . zen_catalog_href_link(FILENAME_DEFAULT);
        $email .= "\n\n" . EMAIL_SEPARATOR . "\n\n" . EMAIL_TEXT_LOGIN;
        $loginUrl = zen_catalog_href_link(FILENAME_LOGIN, '', 'SSL');
        $email .= (defined('EMAIL_USE_HTML') && EMAIL_USE_HTML === 'true')
            ? '  <a href="' . $loginUrl . '">' . $loginUrl . '</a>'
            : '  (' . $loginUrl . ')';
        $unsubUrl = $manager->siteUrl() . '/index.php?main_page=abandoned_cart_unsubscribe&c=' . $cid
            . '&e=' . rawurlencode($emailAddr) . '&t=' . $manager->unsubscribeToken($cid, $emailAddr);
        $email .= "\n\nDon't want cart reminders? Unsubscribe here: " . $unsubUrl;

        $custname = trim($fname . ' ' . $lname);
        $htmlMsg = ['EMAIL_MESSAGE_HTML' => nl2br($email) . $psHtml];
        $textMsg = strip_tags($email . "\n\n" . $psText);
        zen_mail($custname, $emailAddr, $subject, $textMsg, STORE_NAME, STORE_OWNER_EMAIL_ADDRESS,
            $htmlMsg, 'zenx_cart_abandonment');
        if (zen_not_null(rcs_cfg('RCS_EMAIL_COPIES_TO'))) {
            zen_mail('', rcs_cfg('RCS_EMAIL_COPIES_TO'), $subject, $textMsg, STORE_NAME,
                STORE_OWNER_EMAIL_ADDRESS, $htmlMsg, 'zenx_cart_abandonment');
        }
        $manager->markContacted($cid);
        $manager->recordHistory(
            ['customers_id' => $cid, 'customers_email_address' => $emailAddr, 'basket_date' => ''],
            ['subject' => $subject, 'step' => 0, 'coupon_code' => ''],
            'manual', 'manual zenX Cart Abandonment email');
        $report['sent'][] = $custname . ' <' . $emailAddr . '>';
        $report['rows'][] = ['name' => $custname, 'items' => $rows, 'total' => $total];
    }
    return $report;
}


/* ---------- Automatic reminder actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)($_SESSION['securityToken'] ?? ''), (string)($_POST['securityToken'] ?? ''))) {
        $messageStack->add_session('Security token mismatch.', 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'));
    }
    $action = (string)($_POST['ac_action'] ?? '');
    if ($action === 'settings') {
        $beforeHash = $manager->settingsHash();
        $ints = [
            'DELAY_DAYS' => [0, 60], 'INTERVAL2_DAYS' => [0, 60], 'INTERVAL3_DAYS' => [0, 60],
            'MAX_REMINDERS' => [1, 3], 'MAX_AGE_DAYS' => [1, 365], 'MAX_PER_RUN' => [1, 500],
            'COUPON_STEP' => [1, 3], 'HISTORY_RETENTION_DAYS' => [0, 3650],
        ];
        foreach ($ints as $key => [$min, $max]) {
            $manager->saveSetting($key, (string)max($min, min($max, (int)($_POST[$key] ?? $min))));
        }
        $sendTime = trim((string)($_POST['SEND_TIME'] ?? '10:30'));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $sendTime)) $sendTime = '10:30';
        $manager->saveSetting('SEND_TIME', $sendTime);
        $tz = trim((string)($_POST['TIMEZONE'] ?? 'America/New_York'));
        if (!in_array($tz, timezone_identifiers_list(), true)) $tz = 'America/New_York';
        $manager->saveSetting('TIMEZONE', $tz);
        foreach (['SENDER_NAME','SENDER_EMAIL','REPLY_TO','STORE_ADDRESS','SUBJECT1','BODY1','SUBJECT2','BODY2',
                  'SUBJECT3','BODY3','COUPON_CODE','COUPON_TEXT','TEST_EMAIL'] as $key) {
            $manager->saveSetting($key, trim((string)($_POST[$key] ?? '')));
        }
        $manager->saveSetting('COUPON_ENABLED', ($_POST['COUPON_ENABLED'] ?? '') === '1' ? '1' : '0');
        if (!hash_equals($beforeHash, $manager->settingsHash())) {
            $manager->saveSetting('APPROVED', '0');
            $manager->saveSetting('APPROVED_HASH', '');
            $manager->saveSetting('ENABLED', '0');
            $messageStack->add_session('Settings saved. Because sending settings changed, automatic sending is OFF until you dry-run and approve again.', 'success');
        } else {
            $messageStack->add_session('Settings saved.', 'success');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'));
    }
    if ($action === 'dry_run') {
        $dryResult = $manager->candidates();
        $manager->recordDryRun($dryResult);
        if (!empty($dryResult['eligible'])) {
            $preview = $manager->renderEmail($dryResult['eligible'][0]);
        }
        $messageStack->add('Dry run complete — nobody was emailed. Review the recipient list below, then approve if it looks right.', 'success');
    } elseif ($action === 'approve_enable') {
        $s = $manager->settings(true);
        $hash = $manager->settingsHash($s);
        if (($_POST['approve_confirm'] ?? '') !== '1') {
            $messageStack->add_session('Tick the approval box first — approval means you reviewed the dry-run recipient list.', 'error');
        } elseif ((string)$s['LAST_DRY_RUN_HASH'] === '' || !hash_equals((string)$s['LAST_DRY_RUN_HASH'], $hash)) {
            $messageStack->add_session('Run a dry run with the current settings first, review the recipients, then approve.', 'error');
        } elseif (!$manager->couponStatus()['ok']) {
            $messageStack->add_session($manager->couponStatus()['message'], 'error');
        } elseif (!filter_var($s['SENDER_EMAIL'], FILTER_VALIDATE_EMAIL)) {
            $messageStack->add_session('Sender email is not valid.', 'error');
        } else {
            $manager->saveSetting('APPROVED', '1');
            $manager->saveSetting('APPROVED_HASH', $hash);
            $manager->saveSetting('ENABLED', '1');
            $messageStack->add_session('Approved and enabled. Automatic reminders will send once a day at/after the send time (hourly cron).', 'success');
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'));
    } elseif ($action === 'disable') {
        $manager->saveSetting('ENABLED', '0');
        $messageStack->add_session('Automatic sending paused (OFF). Approval is kept; settings changes will require a new dry run + approval.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'));
    } elseif ($action === 'test_send') {
        $s = $manager->settings(true);
        $to = trim((string)($_POST['test_to'] ?? $s['TEST_EMAIL']));
        $step = max(1, min(3, (int)($_POST['test_step'] ?? 1)));
        $sample = [
            'customers_id' => 0,
            'customers_firstname' => 'Test',
            'customers_lastname' => 'Customer',
            'customers_email_address' => $to,
            'basket_date' => date('Ymd'),
            'step' => $step,
            'items' => [['qty' => 1, 'name' => 'Sample Product', 'model' => 'TEST-1']],
        ];
        $mail = $manager->renderEmail($sample, $step);
        $res = $manager->sendMail($to, '[TEST] ' . $mail['subject'], $mail['body']);
        $manager->recordHistory($sample, $mail, $res['ok'] ? 'test' : 'failed', 'admin test: ' . $res['detail']);
        $messageStack->add_session($res['ok']
            ? 'Test reminder ' . $step . ' sent to ' . $to . '.'
            : 'Test send failed: ' . $res['detail'], $res['ok'] ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'));
    } elseif ($action === 'run_now') {
        if (($_POST['run_confirm'] ?? '') !== '1') {
            $messageStack->add_session('Tick the confirmation box to run sending now.', 'error');
        } else {
            $run = $manager->runSend('admin');
            if ($run['blocked']) {
                $messageStack->add_session('Sending blocked by gates: ' . json_encode($run['gates']), 'error');
            } else {
                $messageStack->add_session('Run complete: sent ' . $run['sent'] . ', failed ' . $run['failed'] . '.', 'success');
            }
        }
        zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'));
    } elseif ($action === 'optout_add') {
        $ok = $manager->addOptout((int)($_POST['optout_customer'] ?? 0), (string)($_POST['optout_email'] ?? ''), 'admin');
        $messageStack->add_session($ok ? 'Opt-out added.' : 'Enter a valid email address.', $ok ? 'success' : 'error');
        zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'));
    } elseif ($action === 'optout_remove') {
        $manager->removeOptout((string)($_POST['optout_email'] ?? ''));
        $messageStack->add_session('Opt-out removed.', 'success');
        zen_redirect(zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'));
    }
}

/** Abandoned Carts tab: original zenX Cart Abandonment manual tool. */
function rcs_render_carts($manager, $db, $currencies, $e, $tokenField, $manualReport): void
{
    $tdate = isset($_GET['tdate']) ? max(0, (int)$_GET['tdate']) : (int)rcs_cfg('RCS_BASE_DAYS', '30');
    ?>
    <form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT); ?>" style="margin:10px 0">
      <input type="hidden" name="cmd" value="zenx_cart_abandonment">
      <input type="hidden" name="tab" value="carts">
      <?php echo DAYS_FIELD_PREFIX; ?>
      <input type="number" name="tdate" value="<?php echo $tdate; ?>" size="4" style="width:80px;text-align:right">
      <?php echo DAYS_FIELD_POSTFIX; ?>
      <button type="submit" class="btn btn-default"><?php echo DAYS_FIELD_BUTTON; ?></button>
    </form>
    <?php
    if ($manualReport !== null) {
        echo '<div class="card"><h3>' . HEADING_EMAIL_SENT . '</h3>';
        if ($manualReport['sent'] === []) echo '<p>No email was sent.</p>';
        foreach ($manualReport['rows'] as $row) {
            echo '<p><strong>' . $e($row['name']) . '</strong></p><table class="table table-striped"><tbody>';
            foreach ($row['items'] as $it) {
                echo '<tr><td>' . $e($it['model']) . '</td><td>' . $e($it['name']) . '</td><td>'
                    . $e(rtrim(rtrim(number_format($it['qty'], 2, '.', ''), '0'), '.')) . '</td><td>'
                    . $currencies->format($it['price']) . '</td><td>'
                    . $currencies->format($it['qty'] * $it['price']) . '</td></tr>';
            }
            echo '<tr><td colspan="4" align="right"><b>' . TABLE_CART_TOTAL . '</b></td><td>'
                . $currencies->format($row['total']) . '</td></tr></tbody></table>';
        }
        if ($manualReport['skipped_optout'] !== []) {
            echo '<p>Skipped (opted out): ' . $e(implode(', ', $manualReport['skipped_optout'])) . '</p>';
        }
        echo '<p><a href="' . zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=carts&tdate=' . $tdate) . '">'
            . TEXT_RETURN . '</a></p></div>';
        return;
    }

    $online = [];
    if (rcs_cfg('RCS_CHECK_SESSIONS', 'false') === 'true') {
        $who = $db->Execute("SELECT customer_id FROM " . TABLE_WHOS_ONLINE
            . " WHERE time_last_click > " . (time() - 1200));
        while (!$who->EOF) { $online[(int)$who->fields['customer_id']] = true; $who->MoveNext(); }
    }
    $since = date('Ymd', time() - $tdate * 86400);
    $basket = $db->Execute("SELECT cb.customers_id, cb.products_id, cb.customers_basket_quantity,
            cb.customers_basket_date_added, cus.customers_firstname, cus.customers_lastname,
            cus.customers_telephone, cus.customers_email_address, sc.datemodified
        FROM " . TABLE_CUSTOMERS_BASKET . " cb
        LEFT JOIN " . TABLE_CUSTOMERS . " cus ON cus.customers_id=cb.customers_id
        LEFT JOIN " . TABLE_SCART . " sc ON sc.customers_id=cb.customers_id
        WHERE cb.customers_basket_date_added >= '" . $since . "'
        ORDER BY cb.customers_id ASC, cb.customers_basket_date_added DESC");
    $customers = [];
    while (!$basket->EOF) {
        $cid = (int)$basket->fields['customers_id'];
        if (!isset($customers[$cid])) {
            $customers[$cid] = ['fields' => $basket->fields, 'items' => []];
        }
        $customers[$cid]['items'][] = $basket->fields;
        $basket->MoveNext();
    }

    $grandTotal = 0.0;
    $shown = 0;
    ?>
    <form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=carts'); ?>">
    <?php echo $tokenField; ?>
    <input type="hidden" name="rcs_action" value="sendmail">
    <table class="table">
      <thead><tr class="dataTableHeadingRow">
        <th colspan="2"><?php echo TABLE_HEADING_CONTACT; ?></th>
        <th><?php echo TABLE_HEADING_DATE; ?></th>
        <th><?php echo TABLE_HEADING_CUSTOMER; ?></th>
        <th colspan="2"><?php echo TABLE_HEADING_EMAIL; ?></th>
        <th colspan="2"><?php echo TABLE_HEADING_PHONE; ?></th>
      </tr></thead><tbody>
    <?php
    foreach ($customers as $cid => $cust) {
        if (isset($online[$cid])) continue;
        $f = $cust['fields'];
        $name = trim((string)$f['customers_firstname'] . ' ' . (string)$f['customers_lastname']);
        $emailAddr = trim((string)$f['customers_email_address']);
        $basketDate = (string)$cust['items'][0]['customers_basket_date_added'];
        $contacted = false;
        $sentDate = '';
        if (!empty($f['datemodified'])
            && (time() - (int)rcs_cfg('RCS_EMAIL_TTL', '90') * 86400) <= strtotime((string)$f['datemodified'])) {
            $contacted = true;
            $sentDate = (string)$f['datemodified'];
        }
        $optedOut = $manager->isOptedOut($cid, $emailAddr);
        $checked = !$contacted && !$optedOut;
        $statusClass = $contacted ? 'zenx-rcs-contacted' : 'zenx-rcs-uncontacted';
        $statusText = '';
        $isCurrent = false;

        $dateClause = rcs_cfg('RCS_CARTS_MATCH_ALL_DATES', 'true') === 'true'
            ? '' : " AND date_purchased >= '" . $basketDate . "'";
        $orders = $db->Execute("SELECT orders_id, orders_status FROM " . TABLE_ORDERS
            . " WHERE (customers_id=" . $cid
            . " OR customers_email_address='" . zen_db_input($emailAddr) . "'"
            . " OR customers_name='" . zen_db_input($name) . "')" . $dateClause);
        if (!$orders->EOF) {
            if (rcs_cfg('RCS_CHECK_REPEAT', 'false') === 'true') continue;
            $isCurrent = true;
            $productIds = array_map(static fn($i) => (int)$i['products_id'], $cust['items']);
            $matched = false;
            $matchedStatus = null;
            while (!$orders->EOF) {
                $op = $db->Execute("SELECT products_id FROM " . TABLE_ORDERS_PRODUCTS
                    . " WHERE orders_id=" . (int)$orders->fields['orders_id']
                    . " AND products_id IN (" . implode(',', $productIds ?: [0]) . ") LIMIT 1");
                if (!$op->EOF) {
                    // A quote-only order is not a sale: the cart is still
                    // open for login/checkout, so don't treat it as a
                    // matched (recovered) cart and hide it from the list.
                    $qrec = $db->Execute("SELECT orders_status_name FROM " . TABLE_ORDERS_STATUS
                        . " WHERE language_id=" . (int)$_SESSION['languages_id']
                        . " AND orders_status_id=" . (int)$orders->fields['orders_status']);
                    if (!$qrec->EOF && stripos((string)$qrec->fields['orders_status_name'], 'quote') === 0) {
                        $orders->MoveNext();
                        continue;
                    }
                    $matched = true;
                    $matchedStatus = (int)$orders->fields['orders_status'];
                    break;
                }
                $orders->MoveNext();
            }
            if ($matched) {
                if ($matchedStatus > (int)rcs_cfg('RCS_PENDING_SALE_STATUS', '1')) $checked = false;
                if (rcs_cfg('RCS_SKIP_MATCHED_CARTS', 'true') === 'true' && !$checked) continue;
                $statusClass = 'zenx-rcs-matched';
                $srec = $db->Execute("SELECT orders_status_name FROM " . TABLE_ORDERS_STATUS
                    . " WHERE language_id=" . (int)$_SESSION['languages_id']
                    . " AND orders_status_id=" . $matchedStatus);
                $statusText = ' [' . ($srec->EOF ? TEXT_CURRENT_CUSTOMER : $srec->fields['orders_status_name']) . ']';
            }
        }
        $shown++;
        ?>
        <tr class="zenx-rcs-customer <?php echo $statusClass; ?>">
          <td align="center" width="1%"><input type="checkbox" name="custid[]" value="<?php echo $cid; ?>"
            <?php echo (rcs_cfg('RCS_AUTO_CHECK', 'true') === 'true' && $checked) ? 'checked' : ''; ?>
            <?php echo $optedOut ? 'disabled title="Opted out"' : ''; ?>></td>
          <td width="9%"><b><?php echo $sentDate !== '' ? $e(rcs_date_short($sentDate)) : TEXT_NOT_CONTACTED; ?></b>
            <?php echo $optedOut ? '<br>Opted out' : ''; ?></td>
          <td width="15%"><?php echo $e(rcs_date_short($basketDate)); ?></td>
          <td width="30%"><a href="<?php echo zen_href_link(FILENAME_CUSTOMERS, 'search=' . urlencode((string)$f['customers_lastname'])); ?>" target="_blank"><?php
            echo $isCurrent ? '<span class="zenx-rcs-current">' . $e($name) . '</span>' : $e($name);
            ?></a><?php echo $e($statusText); ?></td>
          <td colspan="2" width="30%"><a href="<?php echo zen_href_link('mail.php', 'selected_box=tools&customer=' . urlencode($emailAddr)); ?>" target="_blank"><?php echo $e($emailAddr); ?></a></td>
          <td colspan="2" width="15%"><?php echo $e($f['customers_telephone']); ?></td>
        </tr>
        <?php
        $cartTotal = 0.0;
        $n = 0;
        foreach ($cust['items'] as $item) {
            $qty = (float)$item['customers_basket_quantity'];
            if ($qty <= 0 || !zen_products_id_valid((int)$item['products_id'])) continue;
            $prod = $db->Execute("SELECT p.products_model, p.products_type, pd.products_name
                FROM " . TABLE_PRODUCTS . " p
                LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                  ON pd.products_id=p.products_id AND pd.language_id=" . (int)$_SESSION['languages_id'] . "
                WHERE p.products_id=" . (int)$item['products_id']);
            if ($prod->EOF) continue;
            $price = (float)zen_get_products_actual_price((int)$item['products_id']);
            $cartTotal += $qty * $price;
            $n++;
            $attribs = '';
            if (rcs_cfg('RCS_SHOW_ATTRIBUTES', 'true') === 'true') {
                $attr = $db->Execute("SELECT po.products_options_name poname, pov.products_options_values_name povname
                    FROM " . TABLE_CUSTOMERS_BASKET_ATTRIBUTES . " cba
                    JOIN " . TABLE_PRODUCTS_OPTIONS . " po ON po.products_options_id=cba.products_options_id
                      AND po.language_id=" . (int)$_SESSION['languages_id'] . "
                    JOIN " . TABLE_PRODUCTS_OPTIONS_VALUES . " pov ON pov.products_options_values_id=cba.products_options_value_id
                      AND pov.language_id=" . (int)$_SESSION['languages_id'] . "
                    WHERE cba.products_id=" . (int)$item['products_id'] . " AND cba.customers_id=" . $cid);
                while (!$attr->EOF) {
                    $attribs .= '<br><small><i> - ' . $e($attr->fields['poname']) . ' '
                        . $e($attr->fields['povname']) . '</i></small>';
                    $attr->MoveNext();
                }
            }
            ?>
            <tr class="dataTableRow zenx-rcs-product">
              <td colspan="2" width="10%"><?php echo $n; ?></td>
              <td width="15%"><?php echo $e($prod->fields['products_model']); ?></td>
              <td colspan="2" width="55%"><a href="<?php echo zen_href_link($GLOBALS['zc_products']->get_admin_handler($prod->fields['products_type']),
                    'product_type=' . (int)$prod->fields['products_type']
                    . '&cPath=' . zen_get_product_path((int)$item['products_id'])
                    . '&pID=' . (int)$item['products_id'] . '&action=new_product'); ?>" target="_blank"><b><?php
                    echo $e($prod->fields['products_name']); ?></b></a><?php echo $attribs; ?></td>
              <td align="center" width="5%"><?php echo $e(rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.')); ?></td>
              <td align="right" width="5%"><?php echo $currencies->format($price); ?></td>
              <td align="right" width="10%"><?php echo $currencies->format($qty * $price); ?></td>
            </tr>
            <?php
        }
        $grandTotal += $cartTotal;
        ?>
        <tr><td align="right" colspan="8"><b><?php echo TABLE_CART_TOTAL; ?></b> <?php echo $currencies->format($cartTotal); ?></td></tr>
        <tr><td colspan="8" align="right">
          <button type="submit" class="btn btn-xs btn-default" form="rcs-contacted-<?php echo $cid; ?>"><?php echo TEXT_SET_CONTACTED; ?></button>
          <button type="submit" class="btn btn-xs btn-danger" form="rcs-delete-<?php echo $cid; ?>"
            onclick="return confirm('Delete this cart?');"><?php echo IMAGE_DELETE; ?></button>
        </td></tr>
        <?php
    }
    if ($shown === 0) {
        echo '<tr><td colspan="8">No abandoned carts in the last ' . $tdate . ' days.</td></tr>';
    }
    ?>
      <tr><td align="right" colspan="8"><hr><b><?php echo TABLE_GRAND_TOTAL; ?></b><?php echo $currencies->format($grandTotal); ?></td></tr>
      </tbody></table>

    <div class="card">
      <p><b><?php echo PSMSG; ?></b></p>
      <label><?php echo TEXT_FROM; ?></label>
      <input class="form-control" type="text" disabled value="<?php echo $e(STORE_OWNER . ' <' . STORE_OWNER_EMAIL_ADDRESS . '>'); ?>">
      <label><?php echo TEXT_SUBJECT; ?></label>
      <input class="form-control" type="text" name="subject" value="<?php echo $e($_POST['subject'] ?? EMAIL_TEXT_SUBJECT); ?>">
      <label><?php echo defined('TEXT_MESSAGE_HTML') ? TEXT_MESSAGE_HTML : 'HTML Message:'; ?></label>
      <?php if (!defined('EMAIL_USE_HTML') || EMAIL_USE_HTML !== 'true') {
          echo '<p class="hint">' . (defined('TEXT_WARNING_HTML_DISABLED') ? TEXT_WARNING_HTML_DISABLED : '') . '</p>';
      } ?>
      <textarea class="form-control" name="message_html" rows="8"><?php echo $e($_POST['message_html'] ?? ''); ?></textarea>
      <label><?php echo defined('TEXT_MESSAGE') ? TEXT_MESSAGE : 'Text Message:'; ?></label>
      <textarea class="form-control" name="message" rows="8"><?php echo $e($_POST['message'] ?? ''); ?></textarea>
      <p class="hint">Checked customers only. Opted-out customers are skipped automatically.
      Manual sends are marked contacted and recorded in Automatic Reminders &gt; Send history.</p>
      <button type="submit" class="btn btn-primary"><?php echo IMAGE_SEND_EMAIL; ?></button>
    </div>
    </form>
    <?php
    // Separate POST forms for set-contacted/delete (referenced by form= above).
    foreach (array_keys($customers) as $cid) {
        foreach (['contacted' => 'setcontacted', 'delete' => 'delete'] as $idPart => $actionName) {
            echo '<form id="rcs-' . $idPart . '-' . (int)$cid . '" method="post" action="'
                . zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=carts') . '" style="display:none">'
                . $tokenField
                . '<input type="hidden" name="rcs_action" value="' . $actionName . '">'
                . '<input type="hidden" name="customer_id" value="' . (int)$cid . '">'
                . '<input type="hidden" name="tdate" value="' . $tdate . '"></form>';
        }
    }
}

/** Results tab: original Recovered Sales Results report. */
function rcs_render_results($db, $currencies, $e): void
{
    $tdate = isset($_GET['tdate']) ? max(0, (int)$_GET['tdate'])
        : (int)(rcs_cfg('RCS_REPORT_DAYS') !== '' ? rcs_cfg('RCS_REPORT_DAYS') : rcs_cfg('RCS_BASE_DAYS', '30'));
    $ndate = date('Ymd', strtotime('-' . $tdate . ' days'));
    ?>
    <form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT); ?>" style="margin:10px 0">
      <input type="hidden" name="cmd" value="zenx_cart_abandonment">
      <input type="hidden" name="tab" value="results">
      <?php echo DAYS_FIELD_PREFIX; ?>
      <input type="number" name="tdate" value="<?php echo $tdate; ?>" size="4" style="width:80px;text-align:right">
      <?php echo DAYS_FIELD_POSTFIX; ?>
      <button type="submit" class="btn btn-default"><?php echo DAYS_FIELD_BUTTON; ?></button>
    </form>
    <?php
    $scart = $db->Execute("SELECT s.scartid, s.customers_id, s.dateadded, s.datemodified,
            c.customers_firstname, c.customers_lastname, c.customers_email_address
        FROM " . TABLE_SCART . " s
        LEFT JOIN " . TABLE_CUSTOMERS . " c ON c.customers_id=s.customers_id
        WHERE s.dateadded >= '" . $ndate . "' ORDER BY s.dateadded DESC");
    $examined = $scart->RecordCount();
    $recovered = [];
    $totalRecovered = 0.0;
    while (!$scart->EOF) {
        $orders = $db->Execute("SELECT o.orders_id, o.date_purchased, s.orders_status_name,
                ot.text AS order_total, ot.value
            FROM " . TABLE_ORDERS . " o
            LEFT JOIN " . TABLE_ORDERS_TOTAL . " ot ON ot.orders_id=o.orders_id AND ot.class='ot_total'
            LEFT JOIN " . TABLE_ORDERS_STATUS . " s
              ON s.orders_status_id=o.orders_status AND s.language_id=" . (int)$_SESSION['languages_id'] . "
            WHERE o.customers_id=" . (int)$scart->fields['customers_id'] . "
              AND o.orders_status > " . (int)rcs_cfg('RCS_PENDING_SALE_STATUS', '1') . "
              AND o.date_purchased >= '" . date('Y-m-d', strtotime((string)$scart->fields['dateadded'])) . "'
            ORDER BY o.date_purchased ASC LIMIT 1");
        if (!$orders->EOF) {
            $totalRecovered += (float)$orders->fields['value'];
            $recovered[] = array_merge($scart->fields, $orders->fields);
        }
        $scart->MoveNext();
    }
    ?>
    <p><b><?php echo TOTAL_RECORDS; ?></b> <?php echo $examined; ?><br>
    <b><?php echo TOTAL_SALES; ?></b> <?php echo count($recovered) . TOTAL_SALES_EXPLANATION; ?></p>
    <table class="table table-striped"><thead><tr>
      <th><?php echo TABLE_HEADING_SCART_ID; ?></th>
      <th><?php echo TABLE_HEADING_SCART_ADD_DATE; ?></th>
      <th><?php echo TABLE_HEADING_SCART_SENT_DATE; ?></th>
      <th><?php echo TABLE_HEADING_CUSTOMER; ?></th>
      <th><?php echo TABLE_HEADING_ORDER_DATE; ?></th>
      <th><?php echo TABLE_HEADING_ORDER_STATUS; ?></th>
      <th><?php echo TABLE_HEADING_ORDER_AMOUNT; ?></th>
    </tr></thead><tbody>
    <?php foreach ($recovered as $row) { ?>
      <tr>
        <td align="right"><?php echo (int)$row['scartid']; ?></td>
        <td align="center"><?php echo $e(rcs_date_short($row['dateadded'])); ?></td>
        <td align="center"><?php echo $e(rcs_date_short($row['datemodified'])); ?></td>
        <td><a href="<?php echo zen_href_link(FILENAME_CUSTOMERS, 'search=' . urlencode((string)$row['customers_email_address'])); ?>"><?php
            echo $e(trim((string)$row['customers_firstname'] . ' ' . (string)$row['customers_lastname'])); ?></a></td>
        <td align="center"><?php echo $e(zen_date_short($row['date_purchased'])); ?></td>
        <td align="center"><?php echo $e($row['orders_status_name']); ?></td>
        <td align="right"><?php echo $e(strip_tags((string)$row['order_total'])); ?></td>
      </tr>
    <?php } ?>
    </tbody></table>
    <p align="right"><b><?php echo TOTAL_RECOVERED; ?>&nbsp;<?php
        echo $examined ? zen_round((count($recovered) / $examined) * 100, 2) : 0; ?>%&nbsp;&nbsp;<?php
        echo $currencies->format(zen_round($totalRecovered, 2)); ?></b></p>
    <?php
}

$s = $manager->settings(true);
$approved = $manager->isApproved();
$enabled = $s['ENABLED'] === '1';
$coupon = $manager->couponStatus();
$dryCurrent = (string)$s['LAST_DRY_RUN_HASH'] !== '' && hash_equals((string)$s['LAST_DRY_RUN_HASH'], $manager->settingsHash($s));
$optouts = $manager->optouts();
$history = $manager->history(50);
$activeCoupons = $manager->activeCoupons();
?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<meta charset="<?php echo CHARSET; ?>">
<title>zenX Cart Abandonment</title>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
<style>
.zenx-ac{padding:18px 22px 28px}.zenx-ac h1{color:var(--zenx-primary,#1b3a5c);font-weight:700;margin-top:0}
body.zenx-admin-skin.zenx-dark .zenx-ac h1{color:#fff}
.zenx-ac .card{background:#fff;border:1px solid #e1e8f0;border-radius:10px;padding:16px 18px;margin:14px 0;box-shadow:0 1px 4px rgba(0,0,0,.06)}
body.zenx-admin-skin.zenx-dark .zenx-ac .card{background:#1e242e;border-color:#333c48;color:#dde3ea}
.zenx-ac .card h3{margin-top:0}.zenx-ac label{display:block;margin:10px 0 4px;font-weight:600}
.zenx-ac label.check{margin:12px 0}.zenx-ac .hint{font-size:12px;opacity:.75;margin:2px 0 8px}
.zenx-ac .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:0 18px}
.zenx-ac .form-control{width:100%;max-width:520px}
body.zenx-admin-skin.zenx-dark .zenx-ac .form-control{background:#232b36;color:#dde3ea;border-color:#3a4452}
.zenx-ac textarea.form-control{max-width:860px;font-family:inherit}
.zenx-ac .status{border-radius:10px;padding:14px 16px;margin:12px 0;border:1px solid #ffd49a;background:#fff7e8;color:#6b4a00}
.zenx-ac .status.on{border-color:#9fd3ae;background:#edf9f0;color:#14532d}
body.zenx-admin-skin.zenx-dark .zenx-ac .status{background:#2a2417;color:#f2d492}
body.zenx-admin-skin.zenx-dark .zenx-ac .status.on{background:#16281c;color:#a7e8bb}
.zenx-ac .steps{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0}
.zenx-ac .step{border:1px solid #d7e2ee;border-radius:999px;padding:6px 12px;font-size:13px}
body.zenx-admin-skin.zenx-dark .zenx-ac .step{border-color:#3a4452}
.zenx-ac .step.done{border-color:#9fd3ae;font-weight:700}
.zenx-ac .table>tbody>tr>td{vertical-align:top;padding:8px 12px}
.zenx-ac pre{white-space:pre-wrap;background:rgba(127,127,127,.08);padding:12px;border-radius:8px}
.zenx-ac .btn{min-height:34px}
.zenx-rcs-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0}
.zenx-rcs-tabs a{border:1px solid #d7e2ee;border-radius:999px;padding:8px 16px;font-weight:600;text-decoration:none}
.zenx-rcs-tabs a.active{background:var(--zenx-primary,#1b3a5c);color:#fff;border-color:transparent}
body.zenx-admin-skin tr.zenx-rcs-customer>td{background:#e8f4ff!important;color:#12263a!important;border-top:3px solid #2f80ed!important;font-size:14px;line-height:1.45}
body.zenx-admin-skin tr.zenx-rcs-contacted>td{background:#fde8ea!important;border-top-color:#d64550!important}
body.zenx-admin-skin tr.zenx-rcs-matched>td{background:#e6f7df!important;border-top-color:#4c9a3f!important}
body.zenx-admin-skin tr.zenx-rcs-customer>td a{color:#0b4f8a!important;font-weight:600;text-decoration:underline;text-underline-offset:2px}
body.zenx-admin-skin .zenx-rcs-current{color:#0b4f8a;font-weight:700}
body.zenx-admin-skin tr.zenx-rcs-product>td{font-size:14px;line-height:1.45}
body.zenx-admin-skin.zenx-dark tr.zenx-rcs-customer>td{background:#17324f!important;color:#eaf4ff!important;border-top-color:#5aa9e6!important}
body.zenx-admin-skin.zenx-dark tr.zenx-rcs-contacted>td{background:#4a2430!important;border-top-color:#e5737d!important}
body.zenx-admin-skin.zenx-dark tr.zenx-rcs-matched>td{background:#24402a!important;border-top-color:#7bc47f!important}
body.zenx-admin-skin.zenx-dark tr.zenx-rcs-customer>td a{color:#9ecbff!important}
body.zenx-admin-skin.zenx-dark .zenx-rcs-current{color:#9ecbff}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zenx-ac">
<h1>zenX Cart Abandonment</h1>
<p>Abandoned carts for registered customers, manual recovery email, automatic
reminder sequence, and recovered-sales results — one tool. Guests have no saved
email, so they are not covered. Opted-out customers are skipped by both manual
and automatic sends.</p>
<nav class="zenx-rcs-tabs">
<a href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=carts'); ?>"<?php echo $tab === 'carts' ? ' class="active"' : ''; ?>>Abandoned Carts</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>"<?php echo $tab === 'auto' ? ' class="active"' : ''; ?>>Automatic Reminders<?php echo $enabled && $approved ? ' (ON)' : ' (OFF)'; ?></a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=results'); ?>"<?php echo $tab === 'results' ? ' class="active"' : ''; ?>>Results</a>
</nav>

<?php if ($tab === 'carts') { rcs_render_carts($manager, $db, $currencies, $e, $tokenField, $manualReport); } ?>
<?php if ($tab === 'auto') { ?>
<p>Automatic reminder emails for registered customers who left items in their cart.
Anyone who ordered since leaving the cart, opted out, or is the guest/POS account is skipped.</p>
<div class="status<?php echo $enabled && $approved ? ' on' : ''; ?>">
<strong><?php echo $enabled && $approved ? 'Automatic sending is ON.' : 'Automatic sending is OFF.'; ?></strong>
Enabled: <?php echo $enabled ? 'yes' : 'no'; ?> ·
Approved for current settings: <?php echo $approved ? 'yes' : 'no'; ?> ·
Store SEND_EMAILS: <?php echo $manager->sendEmailsEnabled() ? 'true' : 'false'; ?> ·
Coupon: <?php echo $e($coupon['message']); ?>
<?php if ($s['LAST_DRY_RUN_AT'] !== '') { ?><br>Last dry run: <?php echo $e($s['LAST_DRY_RUN_AT']); ?>
(<?php echo $e($s['LAST_DRY_RUN_COUNT']); ?> recipient(s))<?php echo $dryCurrent ? ' — matches current settings.' : ' — settings changed since; dry-run again.'; ?><?php } ?>
</div>
<div class="steps">
<span class="step done">1. Set up below</span>
<span class="step<?php echo $dryCurrent ? ' done' : ''; ?>">2. Dry run &amp; review recipients</span>
<span class="step<?php echo $approved ? ' done' : ''; ?>">3. Approve</span>
<span class="step<?php echo $enabled && $approved ? ' done' : ''; ?>">4. Automatic sending</span>
</div>

<div class="card"><h3>Dry run, approval &amp; sending</h3>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>" style="display:inline-block;margin-right:8px">
<?php echo $tokenField; ?><input type="hidden" name="ac_action" value="dry_run">
<button type="submit" class="btn btn-primary">Dry run — show recipients (sends nothing)</button></form>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>" style="display:inline-block">
<?php echo $tokenField; ?><input type="hidden" name="ac_action" value="disable">
<button type="submit" class="btn btn-default">Pause automatic sending</button></form>

<?php if ($dryResult !== null) { ?>
<h4 style="margin-top:18px">Dry-run recipients: <?php echo count($dryResult['eligible']); ?></h4>
<p class="hint">Basket dates <?php echo $e($dryResult['oldest_date']); ?> to <?php echo $e($dryResult['due_date']); ?>.
Skipped in window: guest/POS <?php echo (int)$dryResult['excluded']['guest_or_pos']; ?>,
invalid email <?php echo (int)$dryResult['excluded']['invalid_email']; ?>,
opted out <?php echo (int)$dryResult['excluded']['opted_out']; ?>,
waiting for next-step interval <?php echo (int)$dryResult['excluded']['waiting_interval']; ?>.
Customers who ordered since the basket date are already excluded.</p>
<?php if ($dryResult['eligible'] === []) { ?><p>No one would be emailed right now.</p><?php } else { ?>
<table class="table table-striped"><thead><tr><th>Customer</th><th>Email</th><th>Basket date</th><th>Reminder</th><th>Items</th></tr></thead><tbody>
<?php foreach ($dryResult['eligible'] as $cand) { ?>
<tr><td><?php echo $e(trim($cand['customers_firstname'] . ' ' . $cand['customers_lastname'])); ?> (#<?php echo (int)$cand['customers_id']; ?>)</td>
<td><?php echo $e($cand['customers_email_address']); ?></td><td><?php echo $e($cand['basket_date']); ?></td>
<td>#<?php echo (int)$cand['step']; ?></td><td><?php foreach ($cand['items'] as $it) {
    echo $e(rtrim(rtrim(number_format((float)$it['qty'], 2, '.', ''), '0'), '.') . ' x ' . $it['name']
        . (!empty($it['model']) ? ' (' . $it['model'] . ')' : '')) . '<br>'; } ?></td></tr>
<?php } ?></tbody></table>
<?php if ($preview !== null) { ?><h4>Preview of first email</h4>
<p><strong>Subject:</strong> <?php echo $e($preview['subject']); ?></p><pre><?php echo $e($preview['body']); ?></pre><?php } ?>
<?php } } ?>

<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>" style="margin-top:16px">
<?php echo $tokenField; ?><input type="hidden" name="ac_action" value="approve_enable">
<label class="check"><input type="checkbox" name="approve_confirm" value="1">
I reviewed the dry-run recipient list and approve automatic sending with these exact settings.</label>
<button type="submit" class="btn btn-success">Approve &amp; enable automatic sending</button>
<p class="hint">Changing any sending setting afterward turns automatic sending off until a new dry run is approved.</p></form>

<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>" style="margin-top:10px">
<?php echo $tokenField; ?><input type="hidden" name="ac_action" value="run_now">
<label class="check"><input type="checkbox" name="run_confirm" value="1">
Send to the currently eligible recipients right now (only works when enabled + approved).</label>
<button type="submit" class="btn btn-warning">Run sending now</button></form>
</div>

<div class="card"><h3>Test email</h3>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>">
<?php echo $tokenField; ?><input type="hidden" name="ac_action" value="test_send">
<div class="grid"><div><label>Send test to</label>
<input class="form-control" type="email" name="test_to" value="<?php echo $e($s['TEST_EMAIL']); ?>"></div>
<div><label>Reminder number</label><select class="form-control" name="test_step">
<?php for ($i = 1; $i <= 3; $i++) { ?><option value="<?php echo $i; ?>">Reminder <?php echo $i; ?></option><?php } ?>
</select></div></div>
<p class="hint">Uses a sample product and a [TEST] subject. This explicit test sends even while automatic sending is off.</p>
<button type="submit" class="btn btn-primary">Send test email</button></form></div>

<div class="card"><h3>Settings</h3>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>">
<?php echo $tokenField; ?><input type="hidden" name="ac_action" value="settings">
<h4>Sequence &amp; timing</h4>
<div class="grid">
<div><label>First reminder delay (days)</label><input class="form-control" type="number" min="0" max="60" name="DELAY_DAYS" value="<?php echo $e($s['DELAY_DAYS']); ?>">
<p class="hint">Basket dates are date-only, so 1 = next day.</p></div>
<div><label>Second reminder after (days)</label><input class="form-control" type="number" min="0" max="60" name="INTERVAL2_DAYS" value="<?php echo $e($s['INTERVAL2_DAYS']); ?>"></div>
<div><label>Third reminder after (days)</label><input class="form-control" type="number" min="0" max="60" name="INTERVAL3_DAYS" value="<?php echo $e($s['INTERVAL3_DAYS']); ?>"></div>
<div><label>Maximum reminders per cart</label><select class="form-control" name="MAX_REMINDERS">
<?php for ($i = 1; $i <= 3; $i++) { ?><option value="<?php echo $i; ?>"<?php echo (int)$s['MAX_REMINDERS'] === $i ? ' selected' : ''; ?>><?php echo $i; ?></option><?php } ?></select></div>
<div><label>Ignore carts older than (days)</label><input class="form-control" type="number" min="1" max="365" name="MAX_AGE_DAYS" value="<?php echo $e($s['MAX_AGE_DAYS']); ?>"></div>
<div><label>Maximum emails per run</label><input class="form-control" type="number" min="1" max="500" name="MAX_PER_RUN" value="<?php echo $e($s['MAX_PER_RUN']); ?>"></div>
<div><label>Automatic send time</label><input class="form-control" type="time" name="SEND_TIME" value="<?php echo $e($s['SEND_TIME']); ?>">
<p class="hint">Hourly cron sends once a day at/after this time.</p></div>
<div><label>Auto-delete send history older than (days)</label><input class="form-control" type="number" min="0" max="3650" name="HISTORY_RETENTION_DAYS" value="<?php echo $e($s['HISTORY_RETENTION_DAYS']); ?>">
<p class="hint">Deletes old send-history/email-log rows only — never carts or opt-outs. 0 = off. Runs on this page and hourly cron.<?php if (($s['LAST_CLEANUP_AT'] ?? '') !== '') { ?> Last cleanup: <?php echo $e($s['LAST_CLEANUP_AT']); ?>, deleted <?php echo $e($s['LAST_CLEANUP_COUNT']); ?> row(s).<?php } ?></p></div>
<div><label>Timezone</label><input class="form-control" type="text" name="TIMEZONE" value="<?php echo $e($s['TIMEZONE']); ?>"></div>
</div>

<h4 style="margin-top:20px">Sender</h4>
<div class="grid">
<div><label>Sender name</label><input class="form-control" type="text" name="SENDER_NAME" value="<?php echo $e($s['SENDER_NAME']); ?>"></div>
<div><label>Sender email</label><input class="form-control" type="email" name="SENDER_EMAIL" value="<?php echo $e($s['SENDER_EMAIL']); ?>"></div>
<div><label>Reply-To email</label><input class="form-control" type="email" name="REPLY_TO" value="<?php echo $e($s['REPLY_TO']); ?>"></div>
<div><label>Test email address</label><input class="form-control" type="email" name="TEST_EMAIL" value="<?php echo $e($s['TEST_EMAIL']); ?>"></div>
</div>
<label>Store address shown in email</label>
<input class="form-control" type="text" name="STORE_ADDRESS" value="<?php echo $e($s['STORE_ADDRESS']); ?>">

<h4 style="margin-top:20px">Coupon (optional)</h4>
<label class="check"><input type="checkbox" name="COUPON_ENABLED" value="1"<?php echo $s['COUPON_ENABLED'] === '1' ? ' checked' : ''; ?>>
Include a coupon code in reminders</label>
<div class="grid">
<div><label>Coupon code (must already exist &amp; be active)</label>
<input class="form-control" type="text" name="COUPON_CODE" list="ac-coupons" value="<?php echo $e($s['COUPON_CODE']); ?>">
<datalist id="ac-coupons"><?php foreach ($activeCoupons as $code) { ?><option value="<?php echo $e($code); ?>"><?php } ?></datalist>
<p class="hint"><?php echo $e($coupon['message']); ?> Create coupons in Gift Certificates/Coupons first; this plugin never invents a discount.</p></div>
<div><label>Coupon appears starting in reminder</label><select class="form-control" name="COUPON_STEP">
<?php for ($i = 1; $i <= 3; $i++) { ?><option value="<?php echo $i; ?>"<?php echo (int)$s['COUPON_STEP'] === $i ? ' selected' : ''; ?>>Reminder <?php echo $i; ?></option><?php } ?></select></div>
</div>
<label>Coupon text</label>
<textarea class="form-control" name="COUPON_TEXT" rows="3"><?php echo $e($s['COUPON_TEXT']); ?></textarea>

<h4 style="margin-top:20px">Email templates</h4>
<p class="hint">Placeholders: {first_name} {last_name} {store_name} {items} {cart_url}
{coupon_code} {coupon_text} {store_address} {unsubscribe_url}</p>
<?php for ($i = 1; $i <= 3; $i++) { ?>
<label>Reminder <?php echo $i; ?> subject</label>
<input class="form-control" type="text" name="SUBJECT<?php echo $i; ?>" value="<?php echo $e($s['SUBJECT' . $i]); ?>">
<label>Reminder <?php echo $i; ?> body</label>
<textarea class="form-control" name="BODY<?php echo $i; ?>" rows="12"><?php echo $e($s['BODY' . $i]); ?></textarea>
<?php } ?>
<p style="margin-top:16px"><button type="submit" class="btn btn-primary">Save settings</button></p>
</form></div>

<div class="card"><h3>Opt-outs</h3>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>">
<?php echo $tokenField; ?><input type="hidden" name="ac_action" value="optout_add">
<div class="grid"><div><label>Email to opt out (STOP replies)</label>
<input class="form-control" type="email" name="optout_email"></div>
<div><label>Customer ID (optional)</label><input class="form-control" type="number" name="optout_customer" value="0"></div></div>
<button type="submit" class="btn btn-default" style="margin-top:10px">Add opt-out</button></form>
<?php if ($optouts === []) { ?><p style="margin-top:12px">No opt-outs recorded.</p><?php } else { ?>
<table class="table table-striped"><thead><tr><th>Email</th><th>Customer</th><th>Source</th><th>Date</th><th></th></tr></thead><tbody>
<?php foreach ($optouts as $o) { ?><tr><td><?php echo $e($o['email_address']); ?></td>
<td><?php echo (int)$o['customers_id'] ?: '—'; ?></td><td><?php echo $e($o['source']); ?></td><td><?php echo $e($o['date_added']); ?></td>
<td><form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>"><?php echo $tokenField; ?>
<input type="hidden" name="ac_action" value="optout_remove">
<input type="hidden" name="optout_email" value="<?php echo $e($o['email_address']); ?>">
<button type="submit" class="btn btn-xs btn-default">Remove</button></form></td></tr><?php } ?>
</tbody></table><?php } ?></div>

<div class="card"><h3>Send history</h3>
<?php if ($history === []) { ?><p>No sends recorded yet.</p><?php } else { ?>
<table class="table table-striped"><thead><tr><th>Date</th><th>Customer</th><th>Email</th><th>Step</th><th>Coupon</th><th>Status</th><th>Detail</th></tr></thead><tbody>
<?php foreach ($history as $h) { ?><tr><td><?php echo $e($h['date_added']); ?></td>
<td><?php echo (int)$h['customers_id'] ?: '—'; ?></td><td><?php echo $e($h['email_address']); ?></td>
<td><?php echo (int)$h['step']; ?></td><td><?php echo $e($h['coupon_code']); ?></td>
<td><?php echo $e($h['status']); ?></td><td><?php echo $e($h['detail']); ?></td></tr><?php } ?>
</tbody></table><?php } ?></div>

<?php } ?>
<?php if ($tab === 'results') { rcs_render_results($db, $currencies, $e); } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
