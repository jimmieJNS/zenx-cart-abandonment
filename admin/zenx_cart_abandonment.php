<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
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

/** Rows per page for every admin list: LIST_PER_PAGE setting (default
 *  25), with a 10/25/50/100 override in the filter. Display only. */
function zca_per_page($manager): int
{
    return in_array((int)($_GET['per_page'] ?? 0), [10, 25, 50, 100], true)
        ? (int)$_GET['per_page'] : $manager->listPerPage();
}
function zca_per_options($manager, int $perPage): string
{
    $html = '';
    foreach (array_unique([$manager->listPerPage(), 10, 25, 50, 100]) as $n) {
        $html .= '<option value="' . (int)$n . '"'
            . ($perPage === (int)$n ? ' selected' : '') . '>' . (int)$n . '</option>';
    }
    return $html;
}
function zca_valid_date($v): string
{
    return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)
        && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))
        ? $v : '';
}
/** Pager nav: Showing X-Y of Z, Page P of N, Prev/Next + page numbers. */
function zca_pager(array $params, string $pageKey, int $cur, int $total, int $perPage, string $hash = ''): string
{
    $pages = max(1, (int)ceil($total / $perPage));
    $shown = $total === 0 ? 0 : min($perPage, $total - ($cur - 1) * $perPage);
    $from = $total === 0 ? 0 : ($cur - 1) * $perPage + 1;
    $html = '<nav class="zca-pager" aria-label="List pages"><span>Showing '
        . $from . '&ndash;' . ($total === 0 ? 0 : $from + $shown - 1)
        . ' of ' . $total . ' &middot; Page ' . $cur . ' of ' . $pages . '</span> ';
    $link = static function (int $p, string $label, bool $current = false) use ($params, $pageKey, $hash): string {
        if ($current) return '<strong aria-current="page">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</strong> ';
        return '<a href="' . zen_href_link(FILENAME_ZENX_CART_ABANDONMENT,
            http_build_query($params + [$pageKey => $p])) . $hash . '">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a> ';
    };
    if ($cur > 1) $html .= $link($cur - 1, '‹ Prev');
    $lo = max(1, min($cur - 2, $pages - 4));
    for ($p = $lo; $p <= min($pages, $lo + 4); $p++) $html .= $link($p, (string)$p, $p === $cur);
    if ($cur < $pages) $html .= $link($cur + 1, 'Next ›');
    return $html . '</nav>';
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
    if ($subject === '') {
        $manualSubject = trim((string)($manager->settings()['MANUAL_SUBJECT'] ?? ''));
        $subject = $manualSubject !== '' ? strtr($manualSubject, ['{store_name}' => STORE_NAME]) : EMAIL_TEXT_SUBJECT;
    }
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
        $textMsg = strip_tags($email . "\n\n" . $psText);
        $paras = [];
        foreach (preg_split('/\n\s*\n/', strip_tags($email)) ?: [] as $para) {
            $para = trim($para);
            if ($para !== '') $paras[] = $para;
        }
        if ($psHtml === '' && $psText !== '') $paras[] = $psText;
        $tableItems = [];
        foreach ($rows as $row) {
            $tableItems[] = ['name' => (string)$row['name'], 'model' => (string)$row['model'],
                'qty' => rtrim(rtrim(number_format((float)$row['qty'], 2), '0'), '.'),
                'amount' => number_format((float)$row['qty'] * (float)$row['price'], 2)];
        }
        $htmlMsg = ['EMAIL_MESSAGE_HTML' => $manager->brandedEmailHtml(
            'Your cart is saved', $paras, $tableItems,
            ['Return to your cart' => $manager->siteUrl() . '/index.php?main_page=shopping_cart'])
            . $psHtml];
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
            'LIST_PER_PAGE' => [5, 200],
        ];
        foreach ($ints as $key => [$min, $max]) {
            $manager->saveSetting($key, (string)max($min, min($max, (int)($_POST[$key] ?? $min))));
        }
        $sendTime = trim((string)($_POST['SEND_TIME'] ?? '10:30'));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $sendTime)) $sendTime = '10:30';
        $manager->saveSetting('SEND_TIME', $sendTime);
        $tz = trim((string)($_POST['TIMEZONE'] ?? ''));
        if ($tz !== '' && !in_array($tz, timezone_identifiers_list(), true)) $tz = '';
        $manager->saveSetting('TIMEZONE', $tz);
        foreach (['SENDER_NAME','SENDER_EMAIL','REPLY_TO','STORE_ADDRESS','SUBJECT1','BODY1','SUBJECT2','BODY2',
                  'SUBJECT3','BODY3','COUPON_CODE','COUPON_TEXT','TEST_EMAIL','MANUAL_SUBJECT','TEST_SUBJECT_PREFIX'] as $key) {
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
        $testPrefix = (string)($manager->settings()['TEST_SUBJECT_PREFIX'] ?? '[TEST] ');
            $res = $manager->sendMail($to, $testPrefix . $mail['subject'], $mail['body'], (string)($mail['html'] ?? ''));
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

/** Carts tab: original zenX Cart Abandonment manual tool. */
function rcs_render_carts($manager, $db, $currencies, $e, $tokenField, $manualReport): void
{
    $tdate = isset($_GET['tdate']) ? max(0, (int)$_GET['tdate']) : (int)rcs_cfg('RCS_BASE_DAYS', '30');
    $cq = trim((string)($_GET['cq'] ?? ''));
    $cstatus = (string)($_GET['cstatus'] ?? 'all');
    if (!in_array($cstatus, ['all', 'uncontacted', 'contacted', 'opted_out'], true)) $cstatus = 'all';
    $perPage = zca_per_page($manager);

    $online = [];
    if (rcs_cfg('RCS_CHECK_SESSIONS', 'false') === 'true') {
        $who = $db->Execute("SELECT customer_id FROM " . TABLE_WHOS_ONLINE
            . " WHERE time_last_click > " . (time() - 1200));
        while (!$who->EOF) { $online[(int)$who->fields['customer_id']] = true; $who->MoveNext(); }
    }
    // One row per cart (customer), most recent cart first. Search and
    // the contacted/opted-out filter run over these rows; only the
    // page being shown loads basket items and order matching.
    $since = date('Ymd', time() - $tdate * 86400);
    $where = "cb.customers_basket_date_added >= '" . $since . "'";
    if ($cq !== '') {
        $like = "'%" . zen_db_input($cq) . "%'";
        $where .= " AND (CONCAT(cus.customers_firstname, ' ', cus.customers_lastname) LIKE $like"
            . " OR cus.customers_email_address LIKE $like"
            . " OR cus.customers_telephone LIKE $like"
            . " OR EXISTS (SELECT 1 FROM " . TABLE_CUSTOMERS_BASKET . " cb2"
            . " JOIN " . TABLE_PRODUCTS . " p ON p.products_id = cb2.products_id"
            . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd"
            . " ON pd.products_id = p.products_id AND pd.language_id = " . (int)$_SESSION['languages_id']
            . " WHERE cb2.customers_id = cb.customers_id"
            . " AND (pd.products_name LIKE $like OR p.products_model LIKE $like)))";
    }
    $meta = $db->Execute("SELECT cb.customers_id,
            MAX(cb.customers_basket_date_added) AS basket_date,
            cus.customers_firstname, cus.customers_lastname,
            cus.customers_telephone, cus.customers_email_address, sc.datemodified
        FROM " . TABLE_CUSTOMERS_BASKET . " cb
        LEFT JOIN " . TABLE_CUSTOMERS . " cus ON cus.customers_id=cb.customers_id
        LEFT JOIN " . TABLE_SCART . " sc ON sc.customers_id=cb.customers_id
        WHERE " . $where . "
        GROUP BY cb.customers_id
        ORDER BY basket_date DESC, cb.customers_id DESC");
    // Sent quotes count as contacted (zenX Quote-to-Order), matched by
    // account or email, when the quote was sent on/after the cart date.
    $quoteSentMap = $manager->quoteSentMap();
    $optoutSets = $manager->optoutSets();
    $allCarts = [];
    $statusCounts = ['all' => 0, 'uncontacted' => 0, 'contacted' => 0, 'opted_out' => 0];
    while (!$meta->EOF) {
        $f = $meta->fields;
        $cid = (int)$f['customers_id'];
        $meta->MoveNext();
        if (isset($online[$cid])) continue;
        $emailAddr = trim((string)$f['customers_email_address']);
        $basketDate = (string)$f['basket_date'];
        $contacted = false;
        $sentDate = '';
        if (!empty($f['datemodified'])
            && (time() - (int)rcs_cfg('RCS_EMAIL_TTL', '90') * 86400) <= strtotime((string)$f['datemodified'])) {
            $contacted = true;
            $sentDate = (string)$f['datemodified'];
        }
        $sentQuoteDate = $quoteSentMap['c:' . $cid] ?? ($quoteSentMap['e:' . strtolower($emailAddr)] ?? '');
        if ($sentQuoteDate !== '' && strcmp($sentQuoteDate, $basketDate) >= 0
            && (time() - (int)rcs_cfg('RCS_EMAIL_TTL', '90') * 86400) <= strtotime($sentQuoteDate)
            && strcmp($sentQuoteDate, $sentDate) > 0) {
            $contacted = true;
            $sentDate = $sentQuoteDate;
        }
        $optedOut = isset($optoutSets['ids'][$cid])
            || isset($optoutSets['emails'][strtolower($emailAddr)]);
        $statusCounts['all']++;
        $statusCounts[$optedOut ? 'opted_out' : ($contacted ? 'contacted' : 'uncontacted')]++;
        if ($cstatus === 'opted_out' && !$optedOut) continue;
        if ($cstatus === 'contacted' && ($optedOut || !$contacted)) continue;
        if ($cstatus === 'uncontacted' && ($optedOut || $contacted)) continue;
        $allCarts[] = ['fields' => $f, 'contacted' => $contacted,
            'sentDate' => $sentDate, 'optedOut' => $optedOut, 'items' => []];
    }
    $totalCarts = count($allCarts);
    $cpage = min(max(1, (int)($_GET['cpage'] ?? 1)),
        max(1, (int)ceil($totalCarts / $perPage)));
    $pageCarts = array_slice($allCarts, ($cpage - 1) * $perPage, $perPage);
    $customers = [];
    foreach ($pageCarts as $cart) $customers[(int)$cart['fields']['customers_id']] = $cart;
    if ($customers !== []) {
        $basket = $db->Execute("SELECT cb.customers_id, cb.products_id, cb.customers_basket_quantity,
                cb.customers_basket_date_added
            FROM " . TABLE_CUSTOMERS_BASKET . " cb
            WHERE cb.customers_id IN (" . implode(',', array_keys($customers)) . ")
              AND cb.customers_basket_date_added >= '" . $since . "'
            ORDER BY cb.customers_basket_date_added DESC");
        while (!$basket->EOF) {
            $customers[(int)$basket->fields['customers_id']]['items'][] = $basket->fields;
            $basket->MoveNext();
        }
    }
    $cartParams = ['tab' => 'carts', 'tdate' => $tdate];
    if ($cq !== '') $cartParams['cq'] = $cq;
    if ($cstatus !== 'all') $cartParams['cstatus'] = $cstatus;
    if (isset($_GET['per_page'])) $cartParams['per_page'] = $perPage;
    ?>
    <div class="zca-toolbar">
    <form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT); ?>" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap">
      <input type="hidden" name="cmd" value="zenx_cart_abandonment">
      <input type="hidden" name="tab" value="carts">
      <div><label><?php echo DAYS_FIELD_PREFIX; ?></label>
      <input class="form-control" type="number" name="tdate" value="<?php echo $tdate; ?>" size="4" style="width:90px;text-align:right"></div>
      <div><?php echo DAYS_FIELD_POSTFIX; ?></div>
      <div class="zca-grow"><label for="zcaCartSearch">Search carts</label>
      <input type="search" id="zcaCartSearch" name="cq" value="<?php echo $e($cq); ?>" class="form-control" placeholder="Customer, email, phone or product"></div>
      <div><label for="zcaCartStatus">Status</label>
      <select id="zcaCartStatus" name="cstatus" class="form-control">
        <?php foreach (['all' => 'All carts', 'uncontacted' => 'Uncontacted', 'contacted' => 'Contacted', 'opted_out' => 'Opted out'] as $v => $label) { ?>
        <option value="<?php echo $v; ?>"<?php echo $cstatus === $v ? ' selected' : ''; ?>><?php echo $label; ?> (<?php echo (int)$statusCounts[$v]; ?>)</option>
        <?php } ?>
      </select></div>
      <div><label for="zcaCartPer">Per page</label>
      <select id="zcaCartPer" name="per_page" class="form-control"><?php echo zca_per_options($manager, $perPage); ?></select></div>
      <button type="submit" class="btn btn-default"><?php echo DAYS_FIELD_BUTTON; ?></button>
      <?php if ($cq !== '' || $cstatus !== 'all') { ?>
      <a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=carts&tdate=' . $tdate); ?>">Clear</a>
      <?php } ?>
    </form>
    </div>
    <div class="zca-chips">
      <span class="zca-chip zca-c-uncontacted">NOT CONTACTED (<?php echo (int)$statusCounts['uncontacted']; ?>) — safe carts pre-checked</span>
      <span class="zca-chip zca-c-contacted">CONTACTED &#10003; (<?php echo (int)$statusCounts['contacted']; ?>)</span>
      <span class="zca-chip zca-c-matched">Matched order</span>
      <span class="zca-chip">Opted out (<?php echo (int)$statusCounts['opted_out']; ?>) — cannot be checked</span>
    </div>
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

    $grandTotal = 0.0;
    $shown = 0;
    echo zca_pager($cartParams, 'cpage', $cpage, $totalCarts, $perPage);
    echo '<p class="hint">Most recent carts first. The email below goes to the '
        . 'checked customers on this page.</p>';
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
        $f = $cust['fields'];
        $name = trim((string)$f['customers_firstname'] . ' ' . (string)$f['customers_lastname']);
        $emailAddr = trim((string)$f['customers_email_address']);
        $basketDate = (string)$f['basket_date'];
        $contacted = $cust['contacted'];
        $sentDate = $cust['sentDate'];
        $optedOut = $cust['optedOut'];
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
        <tr class="zenx-rcs-customer <?php echo $statusClass; ?>" data-zca-group="<?php echo $cid; ?>" data-zca-search="<?php echo $e(strtolower($name . ' ' . $emailAddr . ' ' . (string)$f['customers_telephone'])); ?>">
          <td align="center" width="1%"><input type="checkbox" name="custid[]" value="<?php echo $cid; ?>"
            <?php echo (rcs_cfg('RCS_AUTO_CHECK', 'true') === 'true' && $checked) ? 'checked' : ''; ?>
            <?php echo $optedOut ? 'disabled title="Opted out"' : ''; ?>></td>
          <td width="14%"><?php if ($contacted) { ?>
            <span class="badge zca-good zca-contact-badge"><?php echo TEXT_CONTACTED_BADGE; ?></span>
            <?php if ($sentDate !== '') { ?><br><small><?php echo $e(rcs_date_short($sentDate)); ?></small><?php } ?>
            <?php } else { ?>
            <span class="badge zca-warn zca-contact-badge"><?php echo TEXT_NOT_CONTACTED_BADGE; ?></span>
            <?php } ?>
            <?php echo $optedOut ? '<br><span class="badge zca-bad">Opted out</span>' : ''; ?></td>
          <td width="15%"><?php echo $e(rcs_date_short($basketDate)); ?></td>
          <td width="25%"><a href="<?php echo zen_href_link(FILENAME_CUSTOMERS, 'search=' . urlencode((string)$f['customers_lastname'])); ?>" target="_blank"><?php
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
            <tr class="dataTableRow zenx-rcs-product" data-zca-group="<?php echo $cid; ?>" data-zca-search="<?php echo $e(strtolower((string)$prod->fields['products_model'] . ' ' . (string)$prod->fields['products_name'])); ?>">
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
        <tr data-zca-group="<?php echo $cid; ?>"><td align="right" colspan="8"><b><?php echo TABLE_CART_TOTAL; ?></b> <?php echo $currencies->format($cartTotal); ?></td></tr>
        <tr data-zca-group="<?php echo $cid; ?>"><td colspan="8" align="right">
          <?php if (!$contacted) { ?>
          <button type="submit" class="btn btn-xs btn-default" form="rcs-contacted-<?php echo $cid; ?>"><?php echo TEXT_SET_CONTACTED; ?></button>
          <?php } else { ?>
          <span class="badge zca-good zca-contact-badge"><?php echo TEXT_CONTACTED_BADGE; ?><?php echo $sentDate !== '' ? ' ' . $e(rcs_date_short($sentDate)) : ''; ?></span>
          <?php } ?>
          <button type="submit" class="btn btn-xs btn-danger" form="rcs-delete-<?php echo $cid; ?>"
            onclick="return confirm('Delete this cart?');"><?php echo IMAGE_DELETE; ?></button>
        </td></tr>
        <?php
    }
    if ($shown === 0) {
        echo '<tr><td colspan="8">No carts match in the last ' . $tdate . ' days'
            . ($cq !== '' || $cstatus !== 'all' ? ' with that search/filter' : '') . '.</td></tr>';
    }
    ?>
      <tr><td align="right" colspan="8"><hr><b><?php echo TABLE_GRAND_TOTAL; ?> (this page) </b><?php echo $currencies->format($grandTotal); ?></td></tr>
      </tbody></table>
    <?php echo zca_pager($cartParams, 'cpage', $cpage, $totalCarts, $perPage); ?>

    <div class="card">
      <h3><?php echo PSMSG; ?></h3>
      <div class="zca-rows">
      <div class="zca-row"><div><label><?php echo TEXT_FROM; ?></label></div>
      <div><input class="form-control" type="text" disabled value="<?php echo $e(STORE_OWNER . ' <' . STORE_OWNER_EMAIL_ADDRESS . '>'); ?>"></div></div>
      <div class="zca-row"><div><label><?php echo TEXT_SUBJECT; ?></label></div>
      <div><input class="form-control" type="text" name="subject" value="<?php echo $e($_POST['subject'] ?? EMAIL_TEXT_SUBJECT); ?>"></div></div>
      <div class="zca-row"><div><label><?php echo defined('TEXT_MESSAGE_HTML') ? TEXT_MESSAGE_HTML : 'HTML Message:'; ?></label></div>
      <div>
      <?php if (!defined('EMAIL_USE_HTML') || EMAIL_USE_HTML !== 'true') {
          echo '<p class="hint">' . (defined('TEXT_WARNING_HTML_DISABLED') ? TEXT_WARNING_HTML_DISABLED : '') . '</p>';
      } ?>
      <textarea class="form-control" name="message_html" rows="8"><?php echo $e($_POST['message_html'] ?? ''); ?></textarea></div></div>
      <div class="zca-row"><div><label><?php echo defined('TEXT_MESSAGE') ? TEXT_MESSAGE : 'Text Message:'; ?></label></div>
      <div><textarea class="form-control" name="message" rows="8"><?php echo $e($_POST['message'] ?? ''); ?></textarea></div></div>
      </div>
      <div class="zca-savebar">
      <button type="submit" class="btn btn-primary"><?php echo IMAGE_SEND_EMAIL; ?></button>
      <span class="hint">Checked customers only. Opted-out customers are skipped automatically.
      Manual sends are marked contacted and recorded in Automatic Reminders &gt; Send history.</span>
      </div>
    </div>
    </form>
    <?php
    // Separate POST forms for set-contacted/delete (referenced by form= above).
    foreach ($customers as $cid => $cust) {
        $formActions = ['delete' => 'delete'];
        if (empty($cust['contacted'])) $formActions = ['contacted' => 'setcontacted'] + $formActions;
        foreach ($formActions as $idPart => $actionName) {
            echo '<form id="rcs-' . $idPart . '-' . (int)$cid . '" method="post" action="'
                . zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=carts') . '" style="display:none">'
                . $tokenField
                . '<input type="hidden" name="rcs_action" value="' . $actionName . '">'
                . '<input type="hidden" name="customer_id" value="' . (int)$cid . '">'
                . '<input type="hidden" name="tdate" value="' . $tdate . '"></form>';
        }
    }
}

/** Results tab: original recovered-sales report. */
function rcs_render_results($manager, $db, $currencies, $e): void
{
    $tdate = isset($_GET['tdate']) ? max(0, (int)$_GET['tdate'])
        : (int)(rcs_cfg('RCS_REPORT_DAYS') !== '' ? rcs_cfg('RCS_REPORT_DAYS') : rcs_cfg('RCS_BASE_DAYS', '30'));
    $ndate = date('Ymd', strtotime('-' . $tdate . ' days'));
    $rq = trim((string)($_GET['rq'] ?? ''));
    $perPage = zca_per_page($manager);
    ?>
    <div class="zca-toolbar">
    <form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT); ?>" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap">
      <input type="hidden" name="cmd" value="zenx_cart_abandonment">
      <input type="hidden" name="tab" value="results">
      <div><label><?php echo DAYS_FIELD_PREFIX; ?></label>
      <input class="form-control" type="number" name="tdate" value="<?php echo $tdate; ?>" size="4" style="width:90px;text-align:right"></div>
      <div><?php echo DAYS_FIELD_POSTFIX; ?></div>
      <div class="zca-grow"><label for="zcaResultsSearch">Search recovered</label>
      <input type="search" id="zcaResultsSearch" name="rq" value="<?php echo $e($rq); ?>" class="form-control" placeholder="Customer, email or order #"></div>
      <div><label for="zcaResultsPer">Per page</label>
      <select id="zcaResultsPer" name="per_page" class="form-control"><?php echo zca_per_options($manager, $perPage); ?></select></div>
      <button type="submit" class="btn btn-default"><?php echo DAYS_FIELD_BUTTON; ?></button>
      <?php if ($rq !== '') { ?>
      <a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=results&tdate=' . $tdate); ?>">Clear</a>
      <?php } ?>
    </form>
    </div>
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
    <?php
    // Totals above the list are for the whole window; the list itself
    // searches and pages through every recovered sale in it.
    $recoveredTotal = count($recovered);
    if ($rq !== '') {
        $needle = strtolower($rq);
        $recovered = array_values(array_filter($recovered, static function ($row) use ($needle) {
            return strpos(strtolower(trim((string)$row['customers_firstname'] . ' '
                . (string)$row['customers_lastname'])), $needle) !== false
                || strpos(strtolower((string)$row['customers_email_address']), $needle) !== false
                || (string)(int)$row['orders_id'] === $needle;
        }));
    }
    $totalRecoveredRows = count($recovered);
    $rpage = min(max(1, (int)($_GET['rpage'] ?? 1)),
        max(1, (int)ceil($totalRecoveredRows / $perPage)));
    $recoveredPage = array_slice($recovered, ($rpage - 1) * $perPage, $perPage);
    $resultParams = ['tab' => 'results', 'tdate' => $tdate];
    if ($rq !== '') $resultParams['rq'] = $rq;
    if (isset($_GET['per_page'])) $resultParams['per_page'] = $perPage;
    ?>
    <div class="grid">
      <div class="card"><div class="zca-stat"><?php echo $examined; ?></div><b><?php echo TOTAL_RECORDS; ?></b></div>
      <div class="card"><div class="zca-stat"><?php echo $recoveredTotal; ?></div><b><?php echo TOTAL_SALES; ?></b><?php echo TOTAL_SALES_EXPLANATION; ?></div>
      <div class="card"><div class="zca-stat"><?php echo $examined ? zen_round(($recoveredTotal / $examined) * 100, 2) : 0; ?>%</div><b><?php echo TOTAL_RECOVERED; ?></b> <?php echo $currencies->format(zen_round($totalRecovered, 2)); ?></div>
    </div>
    <?php echo zca_pager($resultParams, 'rpage', $rpage, $totalRecoveredRows, $perPage); ?>
    <table class="table table-striped"><thead><tr>
      <th><?php echo TABLE_HEADING_SCART_ID; ?></th>
      <th><?php echo TABLE_HEADING_SCART_ADD_DATE; ?></th>
      <th><?php echo TABLE_HEADING_SCART_SENT_DATE; ?></th>
      <th><?php echo TABLE_HEADING_CUSTOMER; ?></th>
      <th><?php echo TABLE_HEADING_ORDER_DATE; ?></th>
      <th><?php echo TABLE_HEADING_ORDER_STATUS; ?></th>
      <th><?php echo TABLE_HEADING_ORDER_AMOUNT; ?></th>
    </tr></thead><tbody>
    <?php if ($recoveredPage === []) { ?>
      <tr><td colspan="7">No recovered sales match in this window.</td></tr>
    <?php } ?>
    <?php foreach ($recoveredPage as $row) { ?>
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
    <?php echo zca_pager($resultParams, 'rpage', $rpage, $totalRecoveredRows, $perPage); ?>
    <p align="right"><b><?php echo TOTAL_RECOVERED; ?>&nbsp;<?php
        echo $examined ? zen_round(($recoveredTotal / $examined) * 100, 2) : 0; ?>%&nbsp;&nbsp;<?php
        echo $currencies->format(zen_round($totalRecovered, 2)); ?></b></p>
    <?php
}

$s = $manager->settings(true);
$approved = $manager->isApproved();
$enabled = $s['ENABLED'] === '1';
$coupon = $manager->couponStatus();
$dryCurrent = (string)$s['LAST_DRY_RUN_HASH'] !== '' && hash_equals((string)$s['LAST_DRY_RUN_HASH'], $manager->settingsHash($s));
$perPage = zca_per_page($manager);
// Send history + opt-outs: one page at a time, searchable. Auto-cleanup
// of old history (above) and automatic sending on/off are unchanged.
$hq = trim((string)($_GET['hq'] ?? ''));
$hstatus = trim((string)($_GET['hstatus'] ?? ''));
$hfrom = zca_valid_date($_GET['hfrom'] ?? '');
$hto = zca_valid_date($_GET['hto'] ?? '');
$historyTotal = $manager->historyPage(['q' => $hq, 'status' => $hstatus,
    'from' => $hfrom, 'to' => $hto, 'per' => 1])['total'];
$hpage = min(max(1, (int)($_GET['hpage'] ?? 1)),
    max(1, (int)ceil($historyTotal / $perPage)));
$history = $manager->historyPage(['q' => $hq, 'status' => $hstatus,
    'from' => $hfrom, 'to' => $hto, 'per' => $perPage,
    'offset' => ($hpage - 1) * $perPage])['rows'];
$historyParams = ['tab' => 'auto'];
if ($hq !== '') $historyParams['hq'] = $hq;
if ($hstatus !== '') $historyParams['hstatus'] = $hstatus;
if ($hfrom !== '') $historyParams['hfrom'] = $hfrom;
if ($hto !== '') $historyParams['hto'] = $hto;
if (isset($_GET['per_page'])) $historyParams['per_page'] = $perPage;
$oq = trim((string)($_GET['oq'] ?? ''));
$optoutTotal = $manager->optoutsPage(['q' => $oq, 'per' => 1])['total'];
$opage = min(max(1, (int)($_GET['opage'] ?? 1)),
    max(1, (int)ceil($optoutTotal / $perPage)));
$optouts = $manager->optoutsPage(['q' => $oq, 'per' => $perPage,
    'offset' => ($opage - 1) * $perPage])['rows'];
$optoutParams = ['tab' => 'auto'];
if ($oq !== '') $optoutParams['oq'] = $oq;
if (isset($_GET['per_page'])) $optoutParams['per_page'] = $perPage;
$historyCountAll = $manager->historyCount();
$optoutCountAll = $manager->optoutCount();
// Which Automatic Reminders sub-panel opens (pager/search returns land
// back on their own panel instead of Overview).
$autoPanel = 'zca-auto-overview';
if (isset($_GET['hpage']) || $hq !== '' || $hstatus !== '' || $hfrom !== '' || $hto !== '') {
    $autoPanel = 'zca-auto-history';
} elseif (isset($_GET['opage']) || $oq !== '') {
    $autoPanel = 'zca-auto-optouts';
}
// Tab counts: carts in the working window, results records in theirs.
$cartWindowDays = isset($_GET['tdate']) && $tab === 'carts'
    ? max(0, (int)$_GET['tdate']) : (int)rcs_cfg('RCS_BASE_DAYS', '30');
$rc = $db->Execute("SELECT COUNT(DISTINCT customers_id) AS c FROM " . TABLE_CUSTOMERS_BASKET
    . " WHERE customers_basket_date_added >= '" . date('Ymd', time() - $cartWindowDays * 86400) . "'");
$cartsCount = $rc->EOF ? 0 : (int)$rc->fields['c'];
$resultWindowDays = isset($_GET['tdate']) && $tab === 'results'
    ? max(0, (int)$_GET['tdate'])
    : (int)(rcs_cfg('RCS_REPORT_DAYS') !== '' ? rcs_cfg('RCS_REPORT_DAYS') : rcs_cfg('RCS_BASE_DAYS', '30'));
$rc = $db->Execute("SELECT COUNT(*) AS c FROM " . TABLE_SCART
    . " WHERE dateadded >= '" . date('Ymd', strtotime('-' . $resultWindowDays . ' days')) . "'");
$resultsCount = $rc->EOF ? 0 : (int)$rc->fields['c'];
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
.zca-pager{display:flex;flex-wrap:wrap;gap:.6rem;align-items:center;margin:.75rem 0}
.zca-pager a{padding:.35rem .7rem;border:1px solid #b9c9da;border-radius:.5rem;text-decoration:none}
body.zenx-admin-skin.zenx-dark .zca-pager a{border-color:#4a6a8a}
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
body.zenx-admin-skin tr.zenx-rcs-uncontacted>td{background:#fff4d6!important;border-top-color:#d97706!important}
body.zenx-admin-skin tr.zenx-rcs-contacted>td{background:#e6f7df!important;border-top-color:#2e7d32!important}
body.zenx-admin-skin tr.zenx-rcs-matched>td{background:#e0ecff!important;border-top-color:#2f80ed!important}
body.zenx-admin-skin tr.zenx-rcs-customer>td a{color:#0b4f8a!important;font-weight:600;text-decoration:underline;text-underline-offset:2px}
body.zenx-admin-skin .zenx-rcs-current{color:#0b4f8a;font-weight:700}
body.zenx-admin-skin tr.zenx-rcs-product>td{font-size:14px;line-height:1.45}
body.zenx-admin-skin.zenx-dark tr.zenx-rcs-customer>td{background:#17324f!important;color:#eaf4ff!important;border-top-color:#5aa9e6!important}
body.zenx-admin-skin.zenx-dark tr.zenx-rcs-uncontacted>td{background:#4a3a17!important;border-top-color:#f5c04e!important}
body.zenx-admin-skin.zenx-dark tr.zenx-rcs-contacted>td{background:#24402a!important;border-top-color:#7bc47f!important}
body.zenx-admin-skin.zenx-dark tr.zenx-rcs-matched>td{background:#17324f!important;border-top-color:#5aa9e6!important}
body.zenx-admin-skin.zenx-dark tr.zenx-rcs-customer>td a{color:#9ecbff!important}
body.zenx-admin-skin.zenx-dark .zenx-rcs-current{color:#9ecbff}

/* v1.0.5 layout: sticky tabs, sub-tabs, sections, save bar (Quote style) */
.zenx-ac{max-width:1400px;padding-bottom:90px}
.zenx-ac .zca-sub{opacity:.75;margin:0 0 10px}
.zenx-rcs-tabs{position:sticky;top:0;z-index:30;padding:10px 0;background:#f4f6f9}
body.zenx-admin-skin.zenx-dark .zenx-rcs-tabs{background:#161b22}
.zenx-rcs-tabs a{padding:11px 26px;font-size:16px;border:2px solid #2b6cb0;color:#2b6cb0;background:#fff}
.zenx-rcs-tabs a:hover{background:#e8f1fa;color:#1d4e79;text-decoration:none}
.zenx-rcs-tabs a.active{background:#2b6cb0;color:#fff}
body.zenx-admin-skin.zenx-dark .zenx-rcs-tabs a{background:#1e242e;color:#8fc1f0;border-color:#8fc1f0}
body.zenx-admin-skin.zenx-dark .zenx-rcs-tabs a:hover{background:#27313f;color:#bcd9f7}
body.zenx-admin-skin.zenx-dark .zenx-rcs-tabs a.active{background:#2b6cb0;color:#fff;border-color:#2b6cb0}
.zenx-ac .zca-subtabs{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0}
.zenx-ac .zca-subtab{padding:8px 18px;font-size:14px;font-weight:700;border-radius:999px;border:2px solid #7aa7cf;color:#2b6cb0;background:#fff;cursor:pointer}
.zenx-ac .zca-subtab.active{background:#2b6cb0;color:#fff;border-color:#2b6cb0}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-subtab{background:#1e242e;color:#8fc1f0;border-color:#4a6a8a}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-subtab.active{background:#2b6cb0;color:#fff}
.zenx-ac .zca-panel{display:none}
.zenx-ac .zca-panel.active{display:block}
.zenx-ac.no-js .zca-panel{display:block}
.zenx-ac .zca-chips{display:flex;gap:10px;flex-wrap:wrap;margin:12px 0}
.zenx-ac .zca-chip{background:#eef3f8;border:1px solid #cfdce9;border-radius:999px;padding:7px 16px;font-weight:700;color:#1b3a5c}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-chip{background:#27313f;border-color:#3d4a5a;color:#cfe2f5}
.zenx-ac .zca-chip.zca-c-uncontacted{background:#fdf0d3;border-color:#e8c877;color:#713f12}
.zenx-ac .zca-chip.zca-c-contacted{background:#dff2e2;border-color:#9fd3ae;color:#14532d}
.zenx-ac .zca-chip.zca-c-matched{background:#e0ecff;border-color:#a9c6f5;color:#173a6b}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-chip.zca-c-uncontacted{background:#4a3a17;color:#f5dfae;border-color:#8a6d2f}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-chip.zca-c-contacted{background:#1d4028;color:#b7e4c7;border-color:#2e6b3e}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-chip.zca-c-matched{background:#17324f;color:#bcd9f7;border-color:#3d5a7a}
.zenx-ac .badge{display:inline-block;padding:3px 10px;border-radius:999px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;white-space:nowrap}
.zenx-ac .badge.zca-contact-badge{font-size:13px;padding:5px 12px;letter-spacing:.02em;white-space:normal;text-align:center;line-height:1.3}
body.zenx-admin-skin.zenx-dark .zenx-ac .badge{background:#31435a;color:#d6e7f8}
.zenx-ac .badge.zca-good{background:#dff2e2;color:#14532d}
.zenx-ac .badge.zca-bad{background:#fbe0e0;color:#7f1d1d}
.zenx-ac .badge.zca-warn{background:#fdf0d3;color:#713f12}
body.zenx-admin-skin.zenx-dark .zenx-ac .badge.zca-good{background:#1d4028;color:#b7e4c7}
body.zenx-admin-skin.zenx-dark .zenx-ac .badge.zca-bad{background:#4a2222;color:#f3c2c2}
body.zenx-admin-skin.zenx-dark .zenx-ac .badge.zca-warn{background:#4a3a17;color:#f5dfae}
.zenx-ac .zca-toolbar{position:sticky;top:64px;z-index:20;display:flex;gap:12px;flex-wrap:wrap;align-items:end;background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:14px 16px;margin:14px 0;color:#1c2733}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-toolbar{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-ac .zca-toolbar label{display:block;font-weight:700;margin:0 0 4px}
.zenx-ac .zca-toolbar .zca-grow{flex:1 1 260px}
.zenx-ac .zca-section{border:1px solid #dbe3ec;border-radius:12px;margin:14px 0;background:#fff;overflow:hidden;color:#1c2733}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-section{background:#1e242e;border-color:#39434f;color:#e2e8f0}
.zenx-ac .zca-section>summary{cursor:pointer;font-size:17px;font-weight:700;padding:15px 18px;list-style:none}
.zenx-ac .zca-section>summary::-webkit-details-marker{display:none}
.zenx-ac .zca-section>summary:before{content:"\25B8 ";color:#2b6cb0}
.zenx-ac .zca-section[open]>summary:before{content:"\25BE "}
.zenx-ac .zca-rows{padding:2px 18px 14px}
.zenx-ac .zca-row{display:grid;grid-template-columns:minmax(220px,1fr) minmax(240px,1.2fr);gap:18px;padding:13px 0;border-top:1px solid #e6edf4;align-items:start}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-row{border-top-color:#333c48}
.zenx-ac .zca-row label{font-weight:700;display:block;margin:0}
.zenx-ac .zca-help{opacity:.72;font-size:13px;margin-top:3px}
.zenx-ac .zca-savebar{position:sticky;bottom:0;z-index:25;display:flex;gap:14px;align-items:center;flex-wrap:wrap;background:#fff;border:1px solid #dbe3ec;border-radius:12px;padding:13px 16px;margin-top:16px;box-shadow:0 -2px 10px rgba(0,0,0,.08);color:#1c2733}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-savebar{background:#232b36;border-color:#39434f;color:#e2e8f0}
.zenx-ac .zca-unsaved{display:none;font-weight:700;color:#92400e;background:#fef3c7;border-radius:999px;padding:5px 13px}
body.zenx-admin-skin.zenx-dark .zenx-ac .zca-unsaved{color:#fde68a;background:#4a3a17}
.zenx-ac .zca-unsaved.on{display:inline-block}
.zenx-ac .zca-stat{font-size:26px;font-weight:800}
@media(max-width:760px){.zenx-ac{padding:14px 12px 90px}.zenx-ac .zca-row{grid-template-columns:1fr;gap:6px}.zenx-ac .zca-toolbar{top:0}.zenx-rcs-tabs a{padding:9px 17px;font-size:15px}}
</style>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<div class="container-fluid zenx-ac no-js" id="zenxCartAbandonmentAdmin">
<h1>zenX Cart Abandonment</h1>
<p class="zca-sub">Abandoned carts for registered customers, manual recovery email, automatic
reminder sequence, and recovered-sales results — one tool. Guests have no saved
email, so they are not covered. Opted-out customers are skipped by both manual
and automatic sends.</p>
<nav class="zenx-rcs-tabs">
<a href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=carts'); ?>"<?php echo $tab === 'carts' ? ' class="active"' : ''; ?>>Carts (<?php echo (int)$cartsCount; ?>)</a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>"<?php echo $tab === 'auto' ? ' class="active"' : ''; ?>>Automatic Reminders<?php echo $enabled && $approved ? ' (ON)' : ' (OFF)'; ?></a>
<a href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=results'); ?>"<?php echo $tab === 'results' ? ' class="active"' : ''; ?>>Results (<?php echo (int)$resultsCount; ?>)</a>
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
<nav class="zca-subtabs">
<?php foreach (['zca-auto-overview' => 'Overview &amp; sending',
    'zca-auto-settings' => 'Settings', 'zca-auto-test' => 'Test email',
    'zca-auto-optouts' => 'Opt-outs (' . (int)$optoutCountAll . ')',
    'zca-auto-history' => 'Send history (' . (int)$historyCountAll . ')'] as $panelId => $panelLabel) { ?>
<button type="button" class="zca-subtab<?php echo $autoPanel === $panelId ? ' active' : ''; ?>" data-panel="<?php echo $panelId; ?>"><?php echo $panelLabel; ?></button>
<?php } ?>
</nav>
<div class="zca-panel<?php echo $autoPanel === 'zca-auto-overview' ? ' active' : ''; ?>" id="zca-auto-overview">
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
waiting for next-step interval <?php echo (int)$dryResult['excluded']['waiting_interval']; ?>,
quote already sent <?php echo (int)($dryResult['excluded']['quote_sent'] ?? 0); ?>.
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
<p><strong>Subject:</strong> <?php echo $e($preview['subject']); ?></p><pre><?php echo $e($preview['body']); ?></pre>
<?php if (!empty($preview['html'])) { ?><h4>HTML preview</h4>
<iframe title="Branded HTML email preview" style="width:100%;height:640px;border:1px solid #d7e0ea;background:#fff" srcdoc="<?php echo $e($preview['html']); ?>"></iframe><?php } ?>
<?php } ?>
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

</div>
<div class="zca-panel" id="zca-auto-test">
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

</div>
<div class="zca-panel" id="zca-auto-settings">
<div class="zca-toolbar"><div class="zca-grow"><label for="zcaSettingsSearch">Search settings</label>
<input type="search" id="zcaSettingsSearch" class="form-control" placeholder="Try: delay, coupon, sender, template, timezone"></div>
<div><button type="button" class="btn btn-default" id="zcaExpandAll">Expand all</button>
<button type="button" class="btn btn-default" id="zcaCollapseAll">Collapse all</button></div></div>
<div class="card"><h3>Settings</h3>
<form method="post" id="zcaSettingsForm" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>">
<?php echo $tokenField; ?><input type="hidden" name="ac_action" value="settings">
<details class="zca-section" open><summary>Sequence &amp; timing</summary><div class="zca-rows">
<div class="zca-row" data-search=""><div><label>First reminder delay (days)</label></div><div><input class="form-control" type="number" min="0" max="60" name="DELAY_DAYS" value="<?php echo $e($s['DELAY_DAYS']); ?>">
<div class="zca-help">Basket dates are date-only, so 1 = next day.</div></div></div>
<div class="zca-row" data-search=""><div><label>Second reminder after (days)</label></div><div><input class="form-control" type="number" min="0" max="60" name="INTERVAL2_DAYS" value="<?php echo $e($s['INTERVAL2_DAYS']); ?>"></div></div>
<div class="zca-row" data-search=""><div><label>Third reminder after (days)</label></div><div><input class="form-control" type="number" min="0" max="60" name="INTERVAL3_DAYS" value="<?php echo $e($s['INTERVAL3_DAYS']); ?>"></div></div>
<div class="zca-row" data-search=""><div><label>Maximum reminders per cart</label></div><div><select class="form-control" name="MAX_REMINDERS">
<?php for ($i = 1; $i <= 3; $i++) { ?><option value="<?php echo $i; ?>"<?php echo (int)$s['MAX_REMINDERS'] === $i ? ' selected' : ''; ?>><?php echo $i; ?></option><?php } ?></select></div></div>
<div class="zca-row" data-search=""><div><label>Ignore carts older than (days)</label></div><div><input class="form-control" type="number" min="1" max="365" name="MAX_AGE_DAYS" value="<?php echo $e($s['MAX_AGE_DAYS']); ?>"></div></div>
<div class="zca-row" data-search=""><div><label>Maximum emails per run</label></div><div><input class="form-control" type="number" min="1" max="500" name="MAX_PER_RUN" value="<?php echo $e($s['MAX_PER_RUN']); ?>"></div></div>
<div class="zca-row" data-search=""><div><label>Automatic send time</label></div><div><input class="form-control" type="time" name="SEND_TIME" value="<?php echo $e($s['SEND_TIME']); ?>">
<div class="zca-help">Hourly cron sends once a day at/after this time.</div></div></div>
<div class="zca-row" data-search=""><div><label>Auto-delete send history older than (days)</label></div><div><input class="form-control" type="number" min="0" max="3650" name="HISTORY_RETENTION_DAYS" value="<?php echo $e($s['HISTORY_RETENTION_DAYS']); ?>">
<div class="zca-help">Deletes old send-history/email-log rows only — never carts or opt-outs. 0 = off. Runs on this page and hourly cron.<?php if (($s['LAST_CLEANUP_AT'] ?? '') !== '') { ?> Last cleanup: <?php echo $e($s['LAST_CLEANUP_AT']); ?>, deleted <?php echo $e($s['LAST_CLEANUP_COUNT']); ?> row(s).<?php } ?></div></div></div>
<div class="zca-row" data-search=""><div><label>Admin list rows per page</label></div><div><input class="form-control" type="number" min="5" max="200" name="LIST_PER_PAGE" value="<?php echo $e($s['LIST_PER_PAGE'] ?? '25'); ?>">
<div class="zca-help">Carts, send history, opt-outs and results per page; every list pages through all rows. Default: 25. Display only — changing it does not affect sending or approval.</div></div></div>
<div class="zca-row" data-search=""><div><label>Timezone</label></div><div><input class="form-control" type="text" name="TIMEZONE" value="<?php echo $e($s['TIMEZONE']); ?>" placeholder="Blank = store timezone">
<div class="zca-help">Default: blank, which uses the store timezone. Set e.g. America/New_York only to override it.</div></div></div>
<div class="zca-row" data-search=""><div><label>Manual email default subject</label></div><div><input class="form-control" type="text" name="MANUAL_SUBJECT" value="<?php echo $e($s['MANUAL_SUBJECT'] ?? ''); ?>" placeholder="Blank = Inquiry from {store_name}">
<div class="zca-help">Default: blank (the general "Inquiry from {store_name}"). Placeholder: {store_name}.</div></div></div>
<div class="zca-row" data-search=""><div><label>Test email subject prefix</label></div><div><input class="form-control" type="text" name="TEST_SUBJECT_PREFIX" value="<?php echo $e($s['TEST_SUBJECT_PREFIX'] ?? '[TEST] '); ?>">
<div class="zca-help">Default: [TEST] </div></div></div>
</div></details>

<details class="zca-section"><summary>Sender</summary><div class="zca-rows">
<div class="zca-row" data-search=""><div><label>Sender name</label></div><div><input class="form-control" type="text" name="SENDER_NAME" value="<?php echo $e($s['SENDER_NAME']); ?>"></div></div>
<div class="zca-row" data-search=""><div><label>Sender email</label></div><div><input class="form-control" type="email" name="SENDER_EMAIL" value="<?php echo $e($s['SENDER_EMAIL']); ?>"></div></div>
<div class="zca-row" data-search=""><div><label>Reply-To email</label></div><div><input class="form-control" type="email" name="REPLY_TO" value="<?php echo $e($s['REPLY_TO']); ?>"></div></div>
<div class="zca-row" data-search=""><div><label>Test email address</label></div><div><input class="form-control" type="email" name="TEST_EMAIL" value="<?php echo $e($s['TEST_EMAIL']); ?>"></div></div>
<div class="zca-row" data-search=""><div><label>Store address shown in email</label></div>
<div><input class="form-control" type="text" name="STORE_ADDRESS" value="<?php echo $e($s['STORE_ADDRESS']); ?>"></div></div>
</div></details>

<details class="zca-section"><summary>Coupon (optional)</summary><div class="zca-rows">
<div class="zca-row" data-search=""><div><label>Include a coupon code in reminders</label></div>
<div><label class="check"><input type="checkbox" name="COUPON_ENABLED" value="1"<?php echo $s['COUPON_ENABLED'] === '1' ? ' checked' : ''; ?>>
Include coupon</label></div></div>
<div class="zca-row" data-search=""><div><label>Coupon code (must already exist &amp; be active)</label></div>
<div><input class="form-control" type="text" name="COUPON_CODE" list="ac-coupons" value="<?php echo $e($s['COUPON_CODE']); ?>">
<datalist id="ac-coupons"><?php foreach ($activeCoupons as $code) { ?><option value="<?php echo $e($code); ?>"><?php } ?></datalist>
<div class="zca-help"><?php echo $e($coupon['message']); ?> Create coupons in Gift Certificates/Coupons first; this plugin never invents a discount.</div></div></div>
<div class="zca-row" data-search=""><div><label>Coupon appears starting in reminder</label></div><div><select class="form-control" name="COUPON_STEP">
<?php for ($i = 1; $i <= 3; $i++) { ?><option value="<?php echo $i; ?>"<?php echo (int)$s['COUPON_STEP'] === $i ? ' selected' : ''; ?>>Reminder <?php echo $i; ?></option><?php } ?></select></div></div>
<div class="zca-row" data-search=""><div><label>Coupon text</label></div>
<div><textarea class="form-control" name="COUPON_TEXT" rows="3"><?php echo $e($s['COUPON_TEXT']); ?></textarea></div></div>
</div></details>

<details class="zca-section"><summary>Email templates</summary><div class="zca-rows">
<div class="zca-row" data-search=""><div><label>Placeholders</label>
<div class="zca-help">{first_name} {last_name} {store_name} {items} {cart_url}
{coupon_code} {coupon_text} {store_address} {unsubscribe_url}</div></div><div></div></div>
<?php for ($i = 1; $i <= 3; $i++) { ?>
<div class="zca-row" data-search=""><div><label>Reminder <?php echo $i; ?> subject</label></div>
<div><input class="form-control" type="text" name="SUBJECT<?php echo $i; ?>" value="<?php echo $e($s['SUBJECT' . $i]); ?>"></div></div>
<div class="zca-row" data-search=""><div><label>Reminder <?php echo $i; ?> body</label></div>
<div><textarea class="form-control" name="BODY<?php echo $i; ?>" rows="12"><?php echo $e($s['BODY' . $i]); ?></textarea></div></div>
<?php } ?>
</div></details>
<div class="zca-savebar"><button type="submit" class="btn btn-primary">Save settings</button>
<span class="zca-unsaved" id="zcaUnsaved">Unsaved changes</span>
<span class="hint">Changing a sending setting turns automatic sending off until a new dry run is approved.</span></div>
</form></div>

</div>
<div class="zca-panel<?php echo $autoPanel === 'zca-auto-optouts' ? ' active' : ''; ?>" id="zca-auto-optouts">
<div class="card"><h3>Opt-outs</h3>
<form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>">
<?php echo $tokenField; ?><input type="hidden" name="ac_action" value="optout_add">
<div class="grid"><div><label>Email to opt out (STOP replies)</label>
<input class="form-control" type="email" name="optout_email"></div>
<div><label>Customer ID (optional)</label><input class="form-control" type="number" name="optout_customer" value="0"></div></div>
<button type="submit" class="btn btn-default" style="margin-top:10px">Add opt-out</button></form>
<form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT); ?>" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;margin-top:14px">
<input type="hidden" name="cmd" value="zenx_cart_abandonment"><input type="hidden" name="tab" value="auto">
<div class="zca-grow"><label for="zcaOptoutSearch">Search opt-outs</label>
<input type="search" id="zcaOptoutSearch" name="oq" value="<?php echo $e($oq); ?>" class="form-control" placeholder="Email, source or customer #"></div>
<div><label for="zcaOptoutPer">Per page</label>
<select id="zcaOptoutPer" name="per_page" class="form-control"><?php echo zca_per_options($manager, $perPage); ?></select></div>
<button type="submit" class="btn btn-default">Search</button>
<?php if ($oq !== '') { ?><a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>#zca-auto-optouts">Clear</a><?php } ?>
</form>
<?php echo zca_pager($optoutParams, 'opage', $opage, $optoutTotal, $perPage, '#zca-auto-optouts'); ?>
<?php if ($optouts === []) { ?><p style="margin-top:12px"><?php echo $oq !== '' ? 'No opt-outs match that search.' : 'No opt-outs recorded.'; ?></p><?php } else { ?>
<table class="table table-striped"><thead><tr><th>Email</th><th>Customer</th><th>Source</th><th>Date</th><th></th></tr></thead><tbody>
<?php foreach ($optouts as $o) { ?><tr><td><?php echo $e($o['email_address']); ?></td>
<td><?php echo (int)$o['customers_id'] ?: '—'; ?></td><td><span class="badge"><?php echo $e($o['source']); ?></span></td><td><?php echo $e($o['date_added']); ?></td>
<td><form method="post" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>"><?php echo $tokenField; ?>
<input type="hidden" name="ac_action" value="optout_remove">
<input type="hidden" name="optout_email" value="<?php echo $e($o['email_address']); ?>">
<button type="submit" class="btn btn-xs btn-default">Remove</button></form></td></tr><?php } ?>
</tbody></table>
<?php echo zca_pager($optoutParams, 'opage', $opage, $optoutTotal, $perPage, '#zca-auto-optouts'); ?>
<?php } ?></div>

</div>
<div class="zca-panel<?php echo $autoPanel === 'zca-auto-history' ? ' active' : ''; ?>" id="zca-auto-history">
<div class="card"><h3>Send history (<?php echo (int)$historyCountAll; ?>)</h3>
<form method="get" action="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT); ?>" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap">
<input type="hidden" name="cmd" value="zenx_cart_abandonment"><input type="hidden" name="tab" value="auto">
<div class="zca-grow"><label for="zcaHistorySearch">Search history</label>
<input type="search" id="zcaHistorySearch" name="hq" value="<?php echo $e($hq); ?>" class="form-control" placeholder="Email, detail or customer #"></div>
<div><label for="zcaHistoryStatus">Status</label>
<select id="zcaHistoryStatus" name="hstatus" class="form-control">
<option value="">All statuses</option>
<?php foreach (['sent', 'manual', 'test', 'automatic', 'failed', 'skipped'] as $st) { ?>
<option value="<?php echo $st; ?>"<?php echo $hstatus === $st ? ' selected' : ''; ?>><?php echo ucfirst($st); ?></option>
<?php } ?></select></div>
<div><label for="zcaHistoryFrom">From</label>
<input type="date" id="zcaHistoryFrom" name="hfrom" value="<?php echo $e($hfrom); ?>" class="form-control"></div>
<div><label for="zcaHistoryTo">to</label>
<input type="date" id="zcaHistoryTo" name="hto" value="<?php echo $e($hto); ?>" class="form-control"></div>
<div><label for="zcaHistoryPer">Per page</label>
<select id="zcaHistoryPer" name="per_page" class="form-control"><?php echo zca_per_options($manager, $perPage); ?></select></div>
<button type="submit" class="btn btn-default">Search</button>
<?php if ($hq !== '' || $hstatus !== '' || $hfrom !== '' || $hto !== '') { ?><a class="btn btn-default" href="<?php echo zen_href_link(FILENAME_ZENX_CART_ABANDONMENT, 'tab=auto'); ?>#zca-auto-history">Clear</a><?php } ?>
</form>
<?php echo zca_pager($historyParams, 'hpage', $hpage, $historyTotal, $perPage, '#zca-auto-history'); ?>
<?php if ($history === []) { ?><p><?php echo $hq !== '' || $hstatus !== '' || $hfrom !== '' || $hto !== '' ? 'No sends match that search.' : 'No sends recorded yet.'; ?></p><?php } else { ?>
<table class="table table-striped"><thead><tr><th>Date</th><th>Customer</th><th>Email</th><th>Step</th><th>Coupon</th><th>Status</th><th>Detail</th></tr></thead><tbody>
<?php foreach ($history as $h) { ?><tr><td><?php echo $e($h['date_added']); ?></td>
<td><?php echo (int)$h['customers_id'] ?: '—'; ?></td><td><?php echo $e($h['email_address']); ?></td>
<td><?php echo (int)$h['step']; ?></td><td><?php echo $e($h['coupon_code']); ?></td>
<td><span class="badge<?php echo in_array($h['status'], ['sent','manual','test','automatic'], true) ? ' zca-good' : ($h['status'] === 'failed' ? ' zca-bad' : ' zca-warn'); ?>"><?php echo $e($h['status']); ?></span></td><td><?php echo $e($h['detail']); ?></td></tr><?php } ?>
</tbody></table>
<?php echo zca_pager($historyParams, 'hpage', $hpage, $historyTotal, $perPage, '#zca-auto-history'); ?>
<?php } ?></div>
</div>

<?php } ?>
<?php if ($tab === 'results') { rcs_render_results($manager, $db, $currencies, $e); } ?>
</div>
<script>
(function(){
 var root=document.getElementById('zenxCartAbandonmentAdmin'); if(root){root.classList.remove('no-js');}
 var tabs=document.querySelectorAll('.zca-subtab');
 function show(id){
   var found=false;
   tabs.forEach(function(t){var on=t.getAttribute('data-panel')===id; t.classList.toggle('active',on); if(on)found=true;});
   document.querySelectorAll('.zca-panel').forEach(function(p){p.classList.toggle('active',p.id===id);});
   return found;
 }
 tabs.forEach(function(t){t.addEventListener('click',function(){
   var id=t.getAttribute('data-panel'); show(id);
   if(history.replaceState){history.replaceState(null,'','#'+id);}
 });});
 if(tabs.length && location.hash){show(location.hash.substring(1));}
 document.querySelectorAll('.zca-row').forEach(function(row){
   row.setAttribute('data-search', row.textContent.toLowerCase());
 });
 var search=document.getElementById('zcaSettingsSearch');
 if(search){search.addEventListener('input',function(){
   var q=search.value.trim().toLowerCase();
   document.querySelectorAll('.zca-section').forEach(function(sec){
     var any=false;
     sec.querySelectorAll('.zca-row').forEach(function(row){
       var hit=!q || row.getAttribute('data-search').indexOf(q)>-1;
       row.style.display=hit?'':'none'; if(hit)any=true;
     });
     sec.style.display=any?'':'none'; if(q&&any){sec.open=true;}
   });
 });}
 var ex=document.getElementById('zcaExpandAll'), co=document.getElementById('zcaCollapseAll');
 if(ex){ex.addEventListener('click',function(){document.querySelectorAll('.zca-section').forEach(function(s){s.open=true;});});}
 if(co){co.addEventListener('click',function(){document.querySelectorAll('.zca-section').forEach(function(s){s.open=false;});});}
 var form=document.getElementById('zcaSettingsForm'), badge=document.getElementById('zcaUnsaved');
 if(form&&badge){
   var dirty=false;
   form.addEventListener('input',function(){dirty=true;badge.classList.add('on');});
   form.addEventListener('change',function(){dirty=true;badge.classList.add('on');});
   form.addEventListener('submit',function(){dirty=false;});
   window.addEventListener('beforeunload',function(e){if(dirty){e.preventDefault();e.returnValue='';}});
 }
 var cartSearch=document.getElementById('zcaCartSearch');
 if(cartSearch){cartSearch.addEventListener('input',function(){
   var q=cartSearch.value.trim().toLowerCase(), groups={};
   document.querySelectorAll('[data-zca-group]').forEach(function(row){
     var g=row.getAttribute('data-zca-group');
     if(!groups[g]){groups[g]=false;}
     var hay=row.getAttribute('data-zca-search')||'';
     if(!q || hay.indexOf(q)>-1){groups[g]=true;}
   });
   document.querySelectorAll('[data-zca-group]').forEach(function(row){
     row.style.display=groups[row.getAttribute('data-zca-group')]?'':'none';
   });
 });}
})();
</script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
