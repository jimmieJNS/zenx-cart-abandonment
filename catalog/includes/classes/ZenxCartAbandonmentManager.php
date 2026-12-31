<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Cart Abandonment manager (zenX update).
 *
 * PDO-based so the same code runs in admin, catalog (unsubscribe), and the
 * CLI cron runner without a full Zen Cart bootstrap. Sending is gated by:
 * plugin enabled + owner approval of the exact reviewed settings +
 * global SEND_EMAILS. A dry run never sends and records the settings hash
 * that approval is tied to; changing settings after approval resets it.
 */
class ZenxCartAbandonmentManager
{
    public const PREFIX = 'ZENX_ABANDONED_CART_';

    private PDO $pdo;
    private string $prefix;
    private ?array $settings = null;

    public function __construct(?PDO $pdo = null, ?string $prefix = null)
    {
        $this->prefix = $prefix ?? (defined('DB_PREFIX') ? DB_PREFIX : '');
        $this->pdo = $pdo ?? new PDO(
            'mysql:host=' . DB_SERVER . ';dbname=' . DB_DATABASE . ';charset=utf8mb4',
            DB_SERVER_USERNAME,
            DB_SERVER_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    public function pdo(): PDO { return $this->pdo; }
    public function table(string $name): string { return $this->prefix . $name; }

    public static function settingDefs(): array
    {
        $body1 = "Hi {first_name},\n\nYou left a few things in your cart at {store_name}:\n\n{items}\n\nYour cart is saved in your account — pick up right where you left off:\n{cart_url}\n{coupon_text}\nQuestions about a product, quantities, or delivery? Reply to this email and we'll help.\n\nThanks for shopping with us,\n{store_name}\n{store_address}\n\nDon't want cart reminders? Unsubscribe here: {unsubscribe_url}\nOr reply to this email with STOP and we'll take you off the list.";
        $body2 = "Hi {first_name},\n\nJust a friendly reminder — these items are still in your cart at {store_name}:\n\n{items}\n\nFinish checking out whenever you're ready:\n{cart_url}\n{coupon_text}\nQuestions? Reply to this email and we'll help.\n\nThanks,\n{store_name}\n{store_address}\n\nDon't want cart reminders? Unsubscribe here: {unsubscribe_url}\nOr reply with STOP.";
        $body3 = "Hi {first_name},\n\nLast reminder from us — your cart at {store_name} is still saved:\n\n{items}\n\nPick up right where you left off:\n{cart_url}\n{coupon_text}\nQuestions? Reply to this email and we'll help.\n\nThanks,\n{store_name}\n{store_address}\n\nDon't want cart reminders? Unsubscribe here: {unsubscribe_url}\nOr reply with STOP.";
        return [
            'ENABLED' => ['Automatic Sending Enabled (1/0)', '0'],
            'APPROVED' => ['Owner Approved Reviewed Settings (1/0)', '0'],
            'APPROVED_HASH' => ['Approved Settings Hash', ''],
            'LAST_DRY_RUN_AT' => ['Last Dry Run At', ''],
            'LAST_DRY_RUN_COUNT' => ['Last Dry Run Recipient Count', '0'],
            'LAST_DRY_RUN_HASH' => ['Last Dry Run Settings Hash', ''],
            'LAST_AUTO_RUN_DATE' => ['Last Automatic Run Date', ''],
            'HISTORY_RETENTION_DAYS' => ['Auto-Delete Send History Older Than (days, 0=off)', '14'],
            // Display only: deliberately NOT part of settingsHash(), so
            // changing it never affects sending or owner approval.
            'LIST_PER_PAGE' => ['Admin List Rows Per Page (carts, history, opt-outs, results)', '25'],
            'LAST_CLEANUP_AT' => ['Last History Cleanup At', ''],
            'LAST_CLEANUP_COUNT' => ['Last History Cleanup Deleted Count', '0'],
            'DELAY_DAYS' => ['First Reminder Delay (days after basket date)', '1'],
            'INTERVAL2_DAYS' => ['Second Reminder Interval (days after first)', '3'],
            'INTERVAL3_DAYS' => ['Third Reminder Interval (days after second)', '4'],
            'MAX_REMINDERS' => ['Maximum Reminders Per Cart (1-3)', '2'],
            'MAX_AGE_DAYS' => ['Ignore Carts Older Than (days)', '14'],
            'MAX_PER_RUN' => ['Maximum Emails Per Run', '25'],
            'SEND_TIME' => ['Automatic Send Time (HH:MM)', '10:30'],
            'TIMEZONE' => ['Send Timezone (blank = store timezone)', ''],
            'MANUAL_SUBJECT' => ['Manual Email Default Subject', ''],
            'TEST_SUBJECT_PREFIX' => ['Test Email Subject Prefix', '[TEST] '],
            'SENDER_NAME' => ['Sender Name', ''],
            'SENDER_EMAIL' => ['Sender Email', ''],
            'REPLY_TO' => ['Reply-To Email', ''],
            'STORE_ADDRESS' => ['Store Address Shown In Email', ''],
            'SUBJECT1' => ['Reminder 1 Subject', 'You left something in your cart at {store_name}'],
            'BODY1' => ['Reminder 1 Body', $body1],
            'SUBJECT2' => ['Reminder 2 Subject', 'Still thinking it over? Your {store_name} cart is saved'],
            'BODY2' => ['Reminder 2 Body', $body2],
            'SUBJECT3' => ['Reminder 3 Subject', 'Last reminder: your {store_name} cart'],
            'BODY3' => ['Reminder 3 Body', $body3],
            'COUPON_ENABLED' => ['Include Coupon (1/0)', '0'],
            'COUPON_CODE' => ['Coupon Code (existing active coupon)', ''],
            'COUPON_STEP' => ['Coupon Appears In Reminder Number (1-3)', '2'],
            'COUPON_TEXT' => ['Coupon Text', "\nUse coupon code {coupon_code} at checkout.\n"],
            'TEST_EMAIL' => ['Test Email Address', ''],
            'SECRET' => ['Unsubscribe Signing Secret', ''],
        ];
    }

    public function ensureSchema(): void
    {
        $r = $this->table('zenx_abandoned_cart_reminders');
        $o = $this->table('zenx_abandoned_cart_optouts');
        $h = $this->table('zenx_abandoned_cart_history');
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `$r` (
            customers_id INT NOT NULL,
            basket_date VARCHAR(8) NOT NULL,
            reminders_sent INT NOT NULL DEFAULT 0,
            last_sent DATETIME NULL,
            last_step INT NOT NULL DEFAULT 0,
            PRIMARY KEY (customers_id, basket_date)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `$o` (
            customers_id INT NOT NULL DEFAULT 0,
            email_address VARCHAR(191) NOT NULL,
            source VARCHAR(32) NOT NULL DEFAULT 'admin',
            date_added DATETIME NOT NULL,
            PRIMARY KEY (email_address),
            KEY idx_customers_id (customers_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `$h` (
            history_id INT NOT NULL AUTO_INCREMENT,
            customers_id INT NOT NULL DEFAULT 0,
            email_address VARCHAR(255) NOT NULL DEFAULT '',
            basket_date VARCHAR(8) NOT NULL DEFAULT '',
            step INT NOT NULL DEFAULT 0,
            coupon_code VARCHAR(64) NOT NULL DEFAULT '',
            status VARCHAR(16) NOT NULL DEFAULT 'sent',
            detail VARCHAR(255) NOT NULL DEFAULT '',
            date_added DATETIME NOT NULL,
            PRIMARY KEY (history_id),
            KEY idx_date (date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // Original zenX Cart Abandonment contacted-tracking table.
        $sc = $this->table('zenx_scart');
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `$sc` (
            scartid INT NOT NULL AUTO_INCREMENT,
            customers_id INT NOT NULL DEFAULT 0,
            dateadded VARCHAR(8) NOT NULL DEFAULT '',
            datemodified VARCHAR(8) NOT NULL DEFAULT '',
            PRIMARY KEY (scartid),
            UNIQUE KEY customers_id (customers_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // Import any legacy runner tracking/opt-outs once (idempotent).
        if ($this->tableExists('jns_abandoned_cart_reminders')) {
            $legacy = $this->table('jns_abandoned_cart_reminders');
            $this->pdo->exec("INSERT IGNORE INTO `$r` (customers_id,basket_date,reminders_sent,last_sent,last_step)
                SELECT customers_id,basket_date,reminders_sent,last_sent,reminders_sent FROM `$legacy`");
            $customers = $this->table('customers');
            if ($this->tableExists('customers')) {
                $this->pdo->exec("INSERT IGNORE INTO `$o` (customers_id,email_address,source,date_added)
                    SELECT l.customers_id, LOWER(c.customers_email_address), 'legacy', NOW()
                    FROM `$legacy` l JOIN `$customers` c ON c.customers_id=l.customers_id
                    WHERE l.opted_out=1 AND c.customers_email_address LIKE '%@%.%'");
            }
        }
    }

    public function tableExists(string $name): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $st->execute([$this->table($name)]);
        return (int)$st->fetchColumn() > 0;
    }

    public function rawConfig(string $key, ?string $default = null): ?string
    {
        $st = $this->pdo->prepare('SELECT configuration_value FROM `' . $this->table('configuration') . '` WHERE configuration_key=? LIMIT 1');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? $default : (string)$v;
    }

    public function settings(bool $refresh = false): array
    {
        if ($this->settings !== null && !$refresh) return $this->settings;
        $out = [];
        foreach (self::settingDefs() as $short => [$title, $default]) {
            $out[$short] = $this->rawConfig(self::PREFIX . $short, $default);
        }
        // Friendly fallbacks so a fresh install shows sane sender values.
        if (trim((string)$out['SENDER_NAME']) === '') $out['SENDER_NAME'] = (string)$this->rawConfig('STORE_NAME', 'Store');
        if (trim((string)$out['SENDER_EMAIL']) === '') $out['SENDER_EMAIL'] = (string)($this->rawConfig('EMAIL_FROM') ?: $this->rawConfig('STORE_OWNER_EMAIL_ADDRESS', ''));
        if (trim((string)$out['REPLY_TO']) === '') $out['REPLY_TO'] = $out['SENDER_EMAIL'];
        if (trim((string)$out['STORE_ADDRESS']) === '') $out['STORE_ADDRESS'] = trim(strip_tags((string)$this->rawConfig('STORE_NAME_ADDRESS', '')));
        $this->settings = $out;
        return $out;
    }

    public function saveSetting(string $short, string $value): void
    {
        $key = self::PREFIX . $short;
        $defs = self::settingDefs();
        $title = $defs[$short][0] ?? $key;
        $groupId = $this->configGroupId();
        $st = $this->pdo->prepare('SELECT configuration_id FROM `' . $this->table('configuration') . '` WHERE configuration_key=? LIMIT 1');
        $st->execute([$key]);
        if ($st->fetchColumn() === false) {
            $ins = $this->pdo->prepare('INSERT INTO `' . $this->table('configuration') . '`
                (configuration_title,configuration_key,configuration_value,configuration_description,configuration_group_id,sort_order,date_added)
                VALUES (?,?,?,?,?,10,NOW())');
            $ins->execute([$title, $key, $value, 'Managed in Customers > zenX Cart Abandonment (Automatic Reminders tab).', $groupId]);
        } else {
            $upd = $this->pdo->prepare('UPDATE `' . $this->table('configuration') . '` SET configuration_value=?, last_modified=NOW() WHERE configuration_key=?');
            $upd->execute([$value, $key]);
        }
        $this->settings = null;
    }

    /** One configuration group: zenX Cart Abandonment. Migrates the
     *  predecessor configuration groups by
     *  renaming the first found; installer merges any others. */
    public function configGroupId(): int
    {
        $st = $this->pdo->prepare('SELECT configuration_group_id,configuration_group_title FROM `' . $this->table('configuration_group') . '` WHERE configuration_group_title IN (?,?,?,?,?,?,?) ORDER BY FIELD(configuration_group_title,?,?,?,?,?,?,?) LIMIT 1');
        $st->execute(['zenX Cart Abandonment','Recover Cart Sales','zenX Abandoned Cart','zenX Recovered Cart Sales','Recovered Cart Sales','zenX Recover Cart Sales','zenX Recovered Sales Results','zenX Cart Abandonment','Recover Cart Sales','zenX Abandoned Cart','zenX Recovered Cart Sales','Recovered Cart Sales','zenX Recover Cart Sales','zenX Recovered Sales Results']);
        $row = $st->fetch();
        if ($row !== false) {
            $id = (int)$row['configuration_group_id'];
            if ($row['configuration_group_title'] !== 'zenX Cart Abandonment') {
                $upd = $this->pdo->prepare('UPDATE `' . $this->table('configuration_group') . '` SET configuration_group_title=?,configuration_group_description=? WHERE configuration_group_id=?');
                $upd->execute(['zenX Cart Abandonment','zenX Cart Abandonment Configuration Values',$id]);
            }
            return $id;
        }
        $this->pdo->exec("INSERT INTO `" . $this->table('configuration_group') . "`
            (configuration_group_title,configuration_group_description,sort_order,visible)
            VALUES ('zenX Cart Abandonment','zenX Cart Abandonment Configuration Values',1,1)");
        $id = (int)$this->pdo->lastInsertId();
        $upd = $this->pdo->prepare('UPDATE `' . $this->table('configuration_group') . '` SET sort_order=? WHERE configuration_group_id=?');
        $upd->execute([$id, $id]);
        return $id;
    }

    /** Hash of every setting that affects who gets what email. */
    public function settingsHash(?array $s = null): string
    {
        $s = $s ?? $this->settings(true);
        $keys = ['DELAY_DAYS','INTERVAL2_DAYS','INTERVAL3_DAYS','MAX_REMINDERS','MAX_AGE_DAYS','MAX_PER_RUN',
            'SEND_TIME','TIMEZONE','SENDER_NAME','SENDER_EMAIL','REPLY_TO','STORE_ADDRESS',
            'SUBJECT1','BODY1','SUBJECT2','BODY2','SUBJECT3','BODY3',
            'COUPON_ENABLED','COUPON_CODE','COUPON_STEP','COUPON_TEXT'];
        $parts = [];
        foreach ($keys as $k) $parts[] = $k . '=' . (string)($s[$k] ?? '');
        // Email format is part of what the owner approves: the branded
        // HTML format pauses automatic sending until a fresh dry run is
        // reviewed and approved.
        $parts[] = 'FORMAT=branded-html-v1';
        return hash('sha256', implode("\n", $parts));
    }

    public function isApproved(): bool
    {
        $s = $this->settings(true);
        return $s['APPROVED'] === '1' && hash_equals((string)$s['APPROVED_HASH'], $this->settingsHash($s));
    }

    public function sendEmailsEnabled(): bool
    {
        return strtolower((string)$this->rawConfig('SEND_EMAILS', 'false')) === 'true';
    }

    public function pluginEnabled(): bool
    {
        if (!$this->tableExists('plugin_control')) return true;
        $st = $this->pdo->prepare('SELECT status FROM `' . $this->table('plugin_control') . '` WHERE unique_key IN (?,?,?) ORDER BY (unique_key=?) DESC LIMIT 1');
        // Legacy keys kept only so a pre-rename registration still gates sending until the v1.0.2 installer migrates it.
        $st->execute(['ZenxCartAbandonment', 'JnsCartAbandonment', 'JnsRecoverCartSales', 'ZenxCartAbandonment']);
        $v = $st->fetchColumn();
        return $v === false ? true : (int)$v === 1;
    }

    public function couponStatus(): array
    {
        $s = $this->settings();
        if ($s['COUPON_ENABLED'] !== '1') return ['enabled' => false, 'ok' => true, 'message' => 'Coupon off.'];
        $code = trim((string)$s['COUPON_CODE']);
        if ($code === '') return ['enabled' => true, 'ok' => false, 'message' => 'Coupon is on but no code is entered.'];
        if (!$this->tableExists('coupons')) return ['enabled' => true, 'ok' => false, 'message' => 'Coupons table not found.'];
        $st = $this->pdo->prepare('SELECT coupon_code,coupon_active,coupon_start_date,coupon_expire_date FROM `' . $this->table('coupons') . '` WHERE CAST(coupon_code AS BINARY)=CAST(? AS BINARY) LIMIT 1');
        $st->execute([$code]);
        $row = $st->fetch();
        if (!$row) return ['enabled' => true, 'ok' => false, 'message' => "Coupon '$code' does not exist."];
        if (strtoupper((string)$row['coupon_active']) !== 'Y') return ['enabled' => true, 'ok' => false, 'message' => "Coupon '$code' is not active."];
        $now = time();
        if (!empty($row['coupon_start_date']) && strtotime($row['coupon_start_date']) > $now) return ['enabled' => true, 'ok' => false, 'message' => "Coupon '$code' has not started yet."];
        if (!empty($row['coupon_expire_date']) && strtotime($row['coupon_expire_date']) < $now) return ['enabled' => true, 'ok' => false, 'message' => "Coupon '$code' is expired."];
        return ['enabled' => true, 'ok' => true, 'message' => "Coupon '$code' is active."];
    }

    public function activeCoupons(): array
    {
        if (!$this->tableExists('coupons')) return [];
        $rows = $this->pdo->query("SELECT coupon_code FROM `" . $this->table('coupons') . "`
            WHERE coupon_active='Y' AND coupon_start_date<=NOW() AND coupon_expire_date>=NOW()
            ORDER BY coupon_code")->fetchAll();
        return array_map(static fn($r) => (string)$r['coupon_code'], $rows);
    }

    /**
     * Eligible recipients for the next step, plus exclusion counts for the
     * dry-run report. Basket dates are date-only (Ymd) in Zen Cart.
     */
    public function candidates(): array
    {
        $this->ensureSchema();
        $s = $this->settings(true);
        $delay = max(0, (int)$s['DELAY_DAYS']);
        $maxAge = max($delay, (int)$s['MAX_AGE_DAYS']);
        $maxRemind = max(1, min(3, (int)$s['MAX_REMINDERS']));
        $maxPerRun = max(1, (int)$s['MAX_PER_RUN']);
        $guestId = (int)$this->rawConfig('CHECKOUT_ONE_GUEST_CUSTOMER_ID', '0');
        $posEmail = strtolower((string)$this->rawConfig('ZX_POS_GUEST_LOGIN_EMAIL', ''));
        $tz = $this->timezone();
        $today = new DateTimeImmutable('today', $tz);
        $dueDate = $today->modify("-{$delay} days")->format('Ymd');
        $oldestDate = $today->modify("-{$maxAge} days")->format('Ymd');

        $basket = $this->table('customers_basket');
        $customers = $this->table('customers');
        $reminders = $this->table('zenx_abandoned_cart_reminders');
        $optouts = $this->table('zenx_abandoned_cart_optouts');
        $orders = $this->table('orders');
        $hasOrders = $this->tableExists('orders');
        $orderClause = $hasOrders
            ? "AND NOT EXISTS (SELECT 1 FROM `$orders` o WHERE o.customers_id=c.customers_id AND CAST(DATE_FORMAT(o.date_purchased,'%Y%m%d') AS BINARY) >= CAST(b.basket_date AS BINARY))"
            : '';
        $sql = "SELECT c.customers_id,c.customers_firstname,c.customers_lastname,c.customers_email_address,
                       b.basket_date,b.item_rows,COALESCE(r.reminders_sent,0) AS reminders_sent,r.last_sent
                FROM (SELECT customers_id,MAX(customers_basket_date_added) AS basket_date,COUNT(*) AS item_rows
                      FROM `$basket` GROUP BY customers_id) b
                JOIN `$customers` c ON c.customers_id=b.customers_id
                LEFT JOIN `$reminders` r ON r.customers_id=c.customers_id AND CAST(r.basket_date AS BINARY)=CAST(b.basket_date AS BINARY)
                WHERE CAST(b.basket_date AS BINARY) <= CAST(? AS BINARY) AND CAST(b.basket_date AS BINARY) >= CAST(? AS BINARY)
                  AND COALESCE(r.reminders_sent,0) < ?
                  $orderClause
                ORDER BY b.basket_date ASC";
        $st = $this->pdo->prepare($sql);
        $st->execute([$dueDate, $oldestDate, $maxRemind]);
        $rows = $st->fetchAll();

        $opted = [];
        foreach ($this->pdo->query("SELECT LOWER(email_address) AS e,customers_id FROM `$optouts`") as $o) {
            $opted['e:' . $o['e']] = true;
            if ((int)$o['customers_id'] > 0) $opted['c:' . (int)$o['customers_id']] = true;
        }
        // A customer who was already sent a quote for this cart has been
        // contacted: never queue an abandonment reminder for them.
        $quoteSent = $this->quoteSentMap();
        $intervals = [2 => max(0, (int)$s['INTERVAL2_DAYS']), 3 => max(0, (int)$s['INTERVAL3_DAYS'])];
        $now = new DateTimeImmutable('now', $tz);
        $eligible = [];
        $excluded = ['guest_or_pos' => 0, 'invalid_email' => 0, 'opted_out' => 0, 'waiting_interval' => 0, 'quote_sent' => 0];
        foreach ($rows as $row) {
            $cid = (int)$row['customers_id'];
            $email = trim((string)$row['customers_email_address']);
            if ($cid <= 0 || $cid === $guestId || ($posEmail !== '' && strtolower($email) === $posEmail)) { $excluded['guest_or_pos']++; continue; }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $excluded['invalid_email']++; continue; }
            if (isset($opted['e:' . strtolower($email)]) || isset($opted['c:' . $cid])) { $excluded['opted_out']++; continue; }
            $sentQuote = $quoteSent['c:' . $cid] ?? ($quoteSent['e:' . strtolower($email)] ?? '');
            if ($sentQuote !== '' && strcmp($sentQuote, (string)$row['basket_date']) >= 0) { $excluded['quote_sent']++; continue; }
            $step = (int)$row['reminders_sent'] + 1;
            if ($step > 1 && !empty($row['last_sent'])) {
                $last = new DateTimeImmutable((string)$row['last_sent'], $tz);
                if ($last->modify('+' . $intervals[$step] . ' days') > $now) { $excluded['waiting_interval']++; continue; }
            }
            $row['step'] = $step;
            $row['items'] = $this->basketItems($cid);
            if ($row['items'] === []) continue;
            $eligible[] = $row;
            if (count($eligible) >= $maxPerRun) break;
        }
        return ['eligible' => $eligible, 'excluded' => $excluded,
                'due_date' => $dueDate, 'oldest_date' => $oldestDate];
    }

    public function basketItems(int $customersId): array
    {
        $basket = $this->table('customers_basket');
        $products = $this->table('products');
        $desc = $this->table('products_description');
        if (!$this->tableExists('products') || !$this->tableExists('products_description')) return [];
        $sql = "SELECT cb.customers_basket_quantity AS qty,
                       COALESCE(pd.products_name, CONCAT('Product #', cb.products_id)) AS name,
                       COALESCE(p.products_model,'') AS model
                FROM `$basket` cb
                LEFT JOIN `$products` p ON p.products_id=cb.products_id
                LEFT JOIN `$desc` pd ON pd.products_id=cb.products_id
                     AND pd.language_id=(SELECT MIN(language_id) FROM `$desc` d2 WHERE d2.products_id=cb.products_id)
                WHERE cb.customers_id=? ORDER BY name";
        $st = $this->pdo->prepare($sql);
        $st->execute([$customersId]);
        return $st->fetchAll();
    }

    public function timezone(): DateTimeZone
    {
        $s = $this->settings();
        $tz = trim((string)($s['TIMEZONE'] ?? ''));
        if ($tz === '') $tz = date_default_timezone_get() ?: 'UTC';
        try { return new DateTimeZone($tz); }
        catch (Exception $e) { return new DateTimeZone(date_default_timezone_get() ?: 'UTC'); }
    }

    public function siteUrl(): string
    {
        if (defined('HTTPS_SERVER') && HTTPS_SERVER) return rtrim(HTTPS_SERVER, '/');
        if (defined('HTTP_SERVER') && HTTP_SERVER) return rtrim(HTTP_SERVER, '/');
        return '';
    }

    public function unsubscribeToken(int $customersId, string $email): string
    {
        $secret = (string)$this->settings()['SECRET'];
        return hash_hmac('sha256', $customersId . '|' . strtolower(trim($email)), $secret);
    }

    public function renderEmail(array $candidate, ?int $step = null): array
    {
        $s = $this->settings();
        $step = $step ?? (int)($candidate['step'] ?? 1);
        $step = max(1, min(3, $step));
        $items = $candidate['items'] ?? $this->basketItems((int)$candidate['customers_id']);
        $lines = [];
        foreach ($items as $it) {
            $qty = rtrim(rtrim(number_format((float)$it['qty'], 2, '.', ''), '0'), '.');
            $lines[] = $qty . ' x ' . $it['name'] . (!empty($it['model']) ? ' (' . $it['model'] . ')' : '');
        }
        $couponCode = '';
        $couponText = '';
        if ($s['COUPON_ENABLED'] === '1' && $step >= max(1, min(3, (int)$s['COUPON_STEP']))) {
            $couponCode = trim((string)$s['COUPON_CODE']);
            if ($couponCode !== '') {
                $couponText = str_replace('{coupon_code}', $couponCode, (string)$s['COUPON_TEXT']);
            }
        }
        $email = (string)$candidate['customers_email_address'];
        $cid = (int)$candidate['customers_id'];
        $vars = [
            '{first_name}' => trim((string)($candidate['customers_firstname'] ?? '')) ?: 'there',
            '{last_name}' => trim((string)($candidate['customers_lastname'] ?? '')),
            '{store_name}' => (string)$this->rawConfig('STORE_NAME', $s['SENDER_NAME']),
            '{items}' => implode("\n", $lines),
            '{cart_url}' => $this->siteUrl() . '/index.php?main_page=shopping_cart',
            '{coupon_code}' => $couponCode,
            '{coupon_text}' => $couponText,
            '{store_address}' => (string)$s['STORE_ADDRESS'],
            '{unsubscribe_url}' => $this->siteUrl() . '/index.php?main_page=abandoned_cart_unsubscribe&c=' . $cid
                . '&e=' . rawurlencode($email) . '&t=' . $this->unsubscribeToken($cid, $email),
        ];
        $body = strtr((string)$s['BODY' . $step], $vars);
        // Branded HTML part built from the merchant's own template text:
        // the plain items block becomes the product table, everything
        // else keeps the edited wording (URLs linkified).
        $itemsBlock = implode("\n", $lines);
        $paras = [];
        foreach (preg_split('/\n\s*\n/', $body) ?: [] as $para) {
            $para = trim($para);
            if ($para === '' || $para === $itemsBlock) continue;
            $paras[] = $para;
        }
        $tableItems = [];
        foreach ($items as $it) {
            $tableItems[] = ['name' => (string)$it['name'],
                'model' => (string)($it['model'] ?? ''),
                'qty' => rtrim(rtrim(number_format((float)$it['qty'], 2, '.', ''), '0'), '.')];
        }
        $html = $this->brandedEmailHtml('Your cart is saved', $paras, $tableItems,
            ['Return to your cart' => $vars['{cart_url}']], true);
        return [
            'subject' => strtr((string)$s['SUBJECT' . $step], $vars),
            'body' => $body,
            'html' => $html,
            'coupon_code' => $couponCode,
            'step' => $step,
        ];
    }

    /* ---- Branded customer email (shared zenX design) ----
     * Light background, store name/address/phone at left, logo at right,
     * navy #173f63 headings and product table. Values come from store
     * configuration/settings so the CLI cron renders the same email. */
    private function brandedStoreInfo(): array
    {
        $s = $this->settings();
        $name = trim((string)$this->rawConfig('STORE_NAME', '')) ?: 'Store';
        $phone = trim((string)$this->rawConfig('STORE_PHONE', ''));
        $address = [];
        $raw = str_replace(['<br>', '<br/>', '<br />'], "\n", (string)($s['STORE_ADDRESS'] ?? ''));
        foreach (preg_split('/\R/', strip_tags($raw)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if ($address === [] && !preg_match('/\d/', $line)) continue;
            if ($phone !== '' && preg_replace('/\D+/', '', $line) === preg_replace('/\D+/', '', $phone)) continue;
            if (preg_match('/^[\d\s()+\-.]+$/', $line) && strlen(preg_replace('/\D+/', '', $line)) >= 7) {
                if ($phone === '') $phone = $line;
                continue;
            }
            $address[] = $line;
        }
        return ['name' => $name, 'address' => $address, 'phone' => $phone];
    }

    private function brandedLogoUrl(): string
    {
        $base = $this->siteUrl();
        if ($base === '') return '';
        $file = defined('EMAIL_LOGO_FILENAME') && trim((string)EMAIL_LOGO_FILENAME) !== ''
            ? trim((string)EMAIL_LOGO_FILENAME) : 'header.jpg';
        return $base . '/email/' . $file;
    }

    private function brandedHeaderHtml(string $title, bool $withLogo = false): string
    {
        $info = $this->brandedStoreInfo();
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $left = '<div style="font-size:20px;font-weight:bold;color:#173f63;line-height:1.2">'
            . $e($info['name']) . '</div>';
        foreach ($info['address'] as $line) {
            $left .= '<div style="font-size:12px;color:#555555;line-height:1.45">' . $e($line) . '</div>';
        }
        if ($info['phone'] !== '') {
            $left .= '<div style="font-size:12px;color:#555555;line-height:1.45">' . $e($info['phone']) . '</div>';
        }
        $logo = $withLogo ? $this->brandedLogoUrl() : '';
        if ($logo !== '') {
            $right = '<img src="' . $e($logo) . '" alt="' . $e($info['name'])
                . '" style="max-width:220px;max-height:64px;border:0">';
        } else {
            $right = '<div style="display:inline-block;background:#173f63;color:#ffffff;'
                . 'font-size:13px;font-weight:bold;letter-spacing:1px;padding:8px 14px;border-radius:4px">'
                . $e(strtoupper($title)) . '</div>';
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
            . 'style="border-collapse:collapse;background:#ffffff"><tr>'
            . '<td align="left" valign="top" style="font-family:Arial,Helvetica,sans-serif;padding:0 12px 10px 0">'
            . $left . '</td>'
            . '<td align="right" valign="top" style="font-family:Arial,Helvetica,sans-serif;padding:0 0 10px 0">'
            . $right . '</td></tr></table>'
            . '<div style="border-top:3px solid #173f63;margin:0 0 16px 0"></div>';
    }

    /**
     * Branded HTML body. $paragraphs: plain-text paragraphs (URLs are
     * linkified). $items: rows with name/model/qty/amount keys (model and
     * amount columns appear only when a row carries them). $links:
     * label => URL navy buttons.
     */
    public function brandedEmailHtml(string $title, array $paragraphs, array $items = [], array $links = [], bool $withLogo = false): string
    {
        $e = static function ($v): string {
            return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        };
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#222222;'
            . 'background:#ffffff;max-width:680px;margin:0 auto;padding:8px 4px">'
            . ($withLogo ? $this->brandedHeaderHtml($title, true) : '')
            . '<h2 style="font-size:18px;color:#173f63;margin:0 0 12px 0">' . $e($title) . '</h2>';
        foreach ($paragraphs as $para) {
            $para = trim((string)$para);
            if ($para === '') continue;
            $safe = nl2br($e($para));
            $safe = preg_replace_callback('#https?://[^\s<]+#', static function ($m) {
                $url = rtrim($m[0], '.,)');
                return '<a href="' . $url . '" style="color:#173f63">' . $url . '</a>'
                    . substr($m[0], strlen($url));
            }, $safe);
            $html .= '<p style="font-size:14px;line-height:1.55;margin:0 0 12px 0">' . $safe . '</p>';
        }
        if ($items !== []) {
            $hasModel = false;
            $hasAmount = false;
            foreach ($items as $it) {
                if (trim((string)($it['model'] ?? '')) !== '') $hasModel = true;
                if (trim((string)($it['amount'] ?? '')) !== '') $hasAmount = true;
            }
            $th = 'background:#173f63;color:#ffffff;font-size:12px;text-align:left;padding:8px 10px';
            $html .= '<table width="100%" cellpadding="0" cellspacing="0" '
                . 'style="border-collapse:collapse;border:1px solid #d7e0ea;margin:4px 0 16px 0"><tr>'
                . '<th style="' . $th . '">Item</th>'
                . ($hasModel ? '<th style="' . $th . '">Model</th>' : '')
                . '<th style="' . $th . ';text-align:right">Qty</th>'
                . ($hasAmount ? '<th style="' . $th . ';text-align:right">Amount</th>' : '')
                . '</tr>';
            $i = 0;
            foreach ($items as $it) {
                $bg = ($i++ % 2 === 1) ? 'background:#f2f6fa;' : '';
                $td = $bg . 'font-size:13px;padding:8px 10px;border-top:1px solid #d7e0ea;vertical-align:top';
                $html .= '<tr><td style="' . $td . '">' . $e($it['name'] ?? '') . '</td>'
                    . ($hasModel ? '<td style="' . $td . '">' . $e($it['model'] ?? '') . '</td>' : '')
                    . '<td style="' . $td . ';text-align:right">' . $e($it['qty'] ?? '') . '</td>'
                    . ($hasAmount ? '<td style="' . $td . ';text-align:right">' . $e($it['amount'] ?? '') . '</td>' : '')
                    . '</tr>';
            }
            $html .= '</table>';
        }
        foreach ($links as $label => $url) {
            if (trim((string)$url) === '') continue;
            $html .= '<p style="margin:0 0 12px 0"><a href="' . $e($url) . '" '
                . 'style="display:inline-block;background:#173f63;color:#ffffff;text-decoration:none;'
                . 'font-size:14px;font-weight:bold;padding:10px 18px;border-radius:4px">'
                . $e($label) . '</a></p>';
        }
        $info = $this->brandedStoreInfo();
        $html .= '<div style="border-top:1px solid #d7e0ea;margin-top:18px;padding-top:10px;'
            . 'font-size:12px;color:#666666">Thank you,<br>' . $e($info['name'])
            . ($info['phone'] !== '' ? ' &middot; ' . $e($info['phone']) : '')
            . '</div></div>';
        return $html;
    }

    public function sendMail(string $to, string $subject, string $body, string $html = ''): array
    {
        // Direct mail() must respect the store email switch on every
        // path, including the admin test send.
        if (!$this->sendEmailsEnabled()) {
            return ['ok' => false, 'detail' => 'Store SEND_EMAILS is off; nothing was sent.'];
        }
        $s = $this->settings();
        $fromEmail = trim((string)$s['SENDER_EMAIL']);
        $fromName = trim((string)$s['SENDER_NAME']) ?: (string)$this->rawConfig('STORE_NAME', 'Store');
        $replyTo = trim((string)$s['REPLY_TO']) ?: $fromEmail;
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'detail' => 'Invalid recipient email.'];
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'detail' => 'Sender email is not valid.'];
        $cleanName = str_replace(["\r", "\n", '"'], '', $fromName);
        $headers = 'From: "' . $cleanName . '" <' . $fromEmail . ">\r\n";
        // Omit Reply-To when it equals the recipient (e.g. a test sent to the
        // store's own sales address): rspamd scores REPLYTO_EQ_TO_ADDR +5,
        // which filed the Dec 17 2026 test email as spam in the owner's Junk.
        if (strcasecmp($replyTo, $to) !== 0) {
            $headers .= 'Reply-To: ' . $replyTo . "\r\n";
        }
        // MIME-Version + 8bit transfer encoding: without them rspamd added
        // MISSING_MIME_VERSION (+1.95) and R_BAD_CTE_7BIT (+1.05).
        // With an HTML part the message is multipart/alternative and the
        // plain-text part is the merchant template exactly as before.
        $headers .= "MIME-Version: 1.0\r\n";
        if ($html !== '') {
            $boundary = 'zenx_' . bin2hex(random_bytes(12));
            $headers .= 'Content-Type: multipart/alternative; boundary="' . $boundary . "\"\r\n";
            $body = '--' . $boundary . "\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . $body . "\r\n--" . $boundary . "\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($html))
                . '--' . $boundary . "--\r\n";
        } else {
            $headers .= "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n";
        }
        $headers .= "X-Mailer: zenX Cart Abandonment 1.0.11\r\n";
        $params = '-f' . $fromEmail;
        $encodedSubject = function_exists('mb_encode_mimeheader')
            ? mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n")
            : $subject;
        $ok = @mail($to, $encodedSubject, $body, $headers, $params);
        return ['ok' => (bool)$ok, 'detail' => $ok ? 'Accepted by mail server.' : 'mail() was not accepted.'];
    }

    public function recordDryRun(array $result): void
    {
        $this->saveSetting('LAST_DRY_RUN_AT', (new DateTimeImmutable('now', $this->timezone()))->format('Y-m-d H:i:s'));
        $this->saveSetting('LAST_DRY_RUN_COUNT', (string)count($result['eligible']));
        $this->saveSetting('LAST_DRY_RUN_HASH', $this->settingsHash());
    }

    /**
     * Send to current eligible recipients. Caller must have already checked
     * gates; this re-checks them so no path can send unapproved.
     */
    public function runSend(string $source = 'manual'): array
    {
        $s = $this->settings(true);
        $gates = [
            'plugin' => $this->pluginEnabled(),
            'enabled' => $s['ENABLED'] === '1',
            'approved' => $this->isApproved(),
            'send_emails' => $this->sendEmailsEnabled(),
            'coupon' => $this->couponStatus()['ok'],
        ];
        if (in_array(false, $gates, true)) {
            return ['sent' => 0, 'failed' => 0, 'gates' => $gates, 'blocked' => true, 'recipients' => []];
        }
        $result = $this->candidates();
        $sent = 0; $failed = 0; $recipients = [];
        foreach ($result['eligible'] as $cand) {
            $mail = $this->renderEmail($cand);
            $res = $this->sendMail((string)$cand['customers_email_address'], $mail['subject'], $mail['body'], (string)($mail['html'] ?? ''));
            $this->recordHistory($cand, $mail, $res['ok'] ? 'sent' : 'failed', $source . ': ' . $res['detail']);
            if ($res['ok']) {
                $sent++;
                $this->markSent($cand, $mail['step']);
            } else {
                $failed++;
            }
            $recipients[] = ['customers_id' => (int)$cand['customers_id'], 'email' => (string)$cand['customers_email_address'],
                             'step' => $mail['step'], 'ok' => $res['ok']];
        }
        return ['sent' => $sent, 'failed' => $failed, 'gates' => $gates, 'blocked' => false, 'recipients' => $recipients];
    }

    private function markSent(array $cand, int $step): void
    {
        $r = $this->table('zenx_abandoned_cart_reminders');
        $now = (new DateTimeImmutable('now', $this->timezone()))->format('Y-m-d H:i:s');
        $st = $this->pdo->prepare("INSERT INTO `$r` (customers_id,basket_date,reminders_sent,last_sent,last_step)
            VALUES (?,?,1,?,?) ON DUPLICATE KEY UPDATE reminders_sent=reminders_sent+1,last_sent=VALUES(last_sent),last_step=VALUES(last_step)");
        $st->execute([(int)$cand['customers_id'], (string)$cand['basket_date'], $now, $step]);
        if ($this->tableExists('zenx_scart')) {
            $today = (new DateTimeImmutable('now', $this->timezone()))->format('Ymd');
            $sc = $this->pdo->prepare('INSERT INTO `' . $this->table('zenx_scart') . '` (customers_id,dateadded,datemodified)
                VALUES (?,?,?) ON DUPLICATE KEY UPDATE datemodified=VALUES(datemodified)');
            try { $sc->execute([(int)$cand['customers_id'], $today, $today]); } catch (Exception $e) { /* sync is best-effort */ }
        }
    }

    public function recordHistory(array $cand, array $mail, string $status, string $detail): void
    {
        $h = $this->table('zenx_abandoned_cart_history');
        $st = $this->pdo->prepare("INSERT INTO `$h`
            (customers_id,email_address,basket_date,step,coupon_code,status,detail,date_added)
            VALUES (?,?,?,?,?,?,?,NOW())");
        $st->execute([(int)($cand['customers_id'] ?? 0), (string)($cand['customers_email_address'] ?? ''),
            (string)($cand['basket_date'] ?? ''), (int)($mail['step'] ?? 0),
            (string)($mail['coupon_code'] ?? ''), $status, substr($detail, 0, 255)]);
    }

    public function addOptout(int $customersId, string $email, string $source = 'admin'): bool
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
        $this->ensureSchema();
        $st = $this->pdo->prepare('INSERT INTO `' . $this->table('zenx_abandoned_cart_optouts') . '`
            (customers_id,email_address,source,date_added) VALUES (?,?,?,NOW())
            ON DUPLICATE KEY UPDATE customers_id=VALUES(customers_id),source=VALUES(source)');
        $st->execute([$customersId, $email, $source]);
        return true;
    }

    public function removeOptout(string $email): void
    {
        $st = $this->pdo->prepare('DELETE FROM `' . $this->table('zenx_abandoned_cart_optouts') . '` WHERE CAST(email_address AS BINARY)=CAST(? AS BINARY)');
        $st->execute([strtolower(trim($email))]);
    }

    /** All opt-outs as lookup sets: ['ids' => [id => true], 'emails' => [email => true]]. */
    public function optoutSets(): array
    {
        $this->ensureSchema();
        $sets = ['ids' => [], 'emails' => []];
        foreach ($this->pdo->query('SELECT customers_id, LOWER(email_address) AS e FROM `'
            . $this->table('zenx_abandoned_cart_optouts') . '`') as $o) {
            if ((int)$o['customers_id'] > 0) $sets['ids'][(int)$o['customers_id']] = true;
            if ((string)$o['e'] !== '') $sets['emails'][(string)$o['e']] = true;
        }
        return $sets;
    }

    /** Admin list rows per page (LIST_PER_PAGE setting, default 25). */
    public function listPerPage(): int
    {
        return max(5, min(200, (int)($this->settings()['LIST_PER_PAGE'] ?? 25)));
    }

    public function historyCount(): int
    {
        $this->ensureSchema();
        return (int)$this->pdo->query('SELECT COUNT(*) FROM `'
            . $this->table('zenx_abandoned_cart_history') . '`')->fetchColumn();
    }

    public function optoutCount(): int
    {
        $this->ensureSchema();
        return (int)$this->pdo->query('SELECT COUNT(*) FROM `'
            . $this->table('zenx_abandoned_cart_optouts') . '`')->fetchColumn();
    }

    /**
     * One page of send history, newest first, with the total matching.
     * $opts: q (email/detail/status/customer id), status, from/to
     * (YYYY-MM-DD), per, offset. Returns ['rows' => [...], 'total' => n].
     */
    public function historyPage(array $opts = []): array
    {
        $this->ensureSchema();
        $where = ['1=1'];
        $args = [];
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            if (preg_match('/\d/', $q)) {
                $where[] = '(email_address LIKE ? OR detail LIKE ? OR status LIKE ? OR customers_id = ?)';
                array_push($args, $like, $like, $like, (int)preg_replace('/\D+/', '', $q));
            } else {
                $where[] = '(email_address LIKE ? OR detail LIKE ? OR status LIKE ?)';
                array_push($args, $like, $like, $like);
            }
        }
        $status = trim((string)($opts['status'] ?? ''));
        if ($status !== '') { $where[] = 'status = ?'; $args[] = $status; }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            $d = (string)($opts[$key] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $where[] = "date_added $op ?";
                $args[] = $d . ($key === 'from' ? ' 00:00:00' : ' 23:59:59');
            }
        }
        $from = ' FROM `' . $this->table('zenx_abandoned_cart_history')
            . '` WHERE ' . implode(' AND ', $where);
        $st = $this->pdo->prepare('SELECT COUNT(*)' . $from);
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $per = max(1, (int)($opts['per'] ?? $this->listPerPage()));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $st = $this->pdo->prepare('SELECT *' . $from
            . ' ORDER BY history_id DESC LIMIT ? OFFSET ?');
        $i = 1;
        foreach ($args as $a) $st->bindValue($i++, $a);
        $st->bindValue($i++, $per, PDO::PARAM_INT);
        $st->bindValue($i, $offset, PDO::PARAM_INT);
        $st->execute();
        return ['rows' => $st->fetchAll(), 'total' => $total];
    }

    /**
     * One page of opt-outs, newest first, with the total matching.
     * $opts: q (email/source/customer id), per, offset.
     */
    public function optoutsPage(array $opts = []): array
    {
        $this->ensureSchema();
        $where = ['1=1'];
        $args = [];
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            if (preg_match('/\d/', $q)) {
                $where[] = '(email_address LIKE ? OR source LIKE ? OR customers_id = ?)';
                array_push($args, $like, $like, (int)preg_replace('/\D+/', '', $q));
            } else {
                $where[] = '(email_address LIKE ? OR source LIKE ?)';
                array_push($args, $like, $like);
            }
        }
        $from = ' FROM `' . $this->table('zenx_abandoned_cart_optouts')
            . '` WHERE ' . implode(' AND ', $where);
        $st = $this->pdo->prepare('SELECT COUNT(*)' . $from);
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $per = max(1, (int)($opts['per'] ?? $this->listPerPage()));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $st = $this->pdo->prepare('SELECT *' . $from
            . ' ORDER BY date_added DESC, email_address ASC LIMIT ? OFFSET ?');
        $i = 1;
        foreach ($args as $a) $st->bindValue($i++, $a);
        $st->bindValue($i++, $per, PDO::PARAM_INT);
        $st->bindValue($i, $offset, PDO::PARAM_INT);
        $st->execute();
        return ['rows' => $st->fetchAll(), 'total' => $total];
    }

    /** Opted-out lookup shared by manual and automatic sends. */
    public function isOptedOut(int $customersId, string $email): bool
    {
        $this->ensureSchema();
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM `' . $this->table('zenx_abandoned_cart_optouts') . '`
            WHERE CAST(email_address AS BINARY)=CAST(? AS BINARY) OR (customers_id>0 AND customers_id=?)');
        $st->execute([strtolower(trim($email)), $customersId]);
        return (int)$st->fetchColumn() > 0;
    }

    /**
     * Latest sent-quote date (Ymd) per customer, from zenX Quote-to-Order
     * when installed: ['c:<customers_id>' => 'Ymd', 'e:<email>' => 'Ymd'].
     * A sent quote means the customer has been contacted about their cart,
     * so the carts list shows Contacted and automatic reminders skip them
     * (until they add to the cart again after the quote was sent).
     * Empty when the quote module/table is absent.
     */
    public function quoteSentMap(): array
    {
        if (!$this->tableExists('zenx_quote_quotes')) return [];
        $t = $this->table('zenx_quote_quotes');
        try {
            $rows = $this->pdo->query("SELECT customers_id, LOWER(customer_email) AS email,"
                . " DATE_FORMAT(MAX(sent_date), '%Y%m%d') AS sent"
                . " FROM `$t` WHERE sent_date IS NOT NULL"
                . " AND status IN ('sent','viewed','accepted','converted','declined','expired')"
                . " GROUP BY customers_id, LOWER(customer_email)")->fetchAll();
        } catch (Exception $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $row) {
            $sent = (string)($row['sent'] ?? '');
            if ($sent === '') continue;
            $cid = (int)($row['customers_id'] ?? 0);
            if ($cid > 0 && strcmp($sent, $map['c:' . $cid] ?? '') > 0) $map['c:' . $cid] = $sent;
            $email = strtolower(trim((string)($row['email'] ?? '')));
            if ($email !== '' && strcmp($sent, $map['e:' . $email] ?? '') > 0) $map['e:' . $email] = $sent;
        }
        return $map;
    }

    /** Mark a customer contacted in the original zenx_scart table. */
    public function markContacted(int $customersId): void
    {
        $this->ensureSchema();
        $today = (new DateTimeImmutable('now', $this->timezone()))->format('Ymd');
        $st = $this->pdo->prepare('INSERT INTO `' . $this->table('zenx_scart') . '` (customers_id,dateadded,datemodified)
            VALUES (?,?,?) ON DUPLICATE KEY UPDATE datemodified=VALUES(datemodified)');
        $st->execute([$customersId, $today, $today]);
    }

    public function optouts(): array
    {
        $this->ensureSchema();
        return $this->pdo->query('SELECT * FROM `' . $this->table('zenx_abandoned_cart_optouts') . '` ORDER BY date_added DESC LIMIT 200')->fetchAll();
    }

    /**
     * Auto-delete send-history (email log) rows older than the configured
     * retention. Only zenx_abandoned_cart_history rows are touched — never
     * customer carts, reminder tracking, opt-outs, or zenx_scart. Retention 0
     * disables cleanup. Returns ['days'=>int,'deleted'=>int].
     */
    public function cleanupHistory(): array
    {
        $this->ensureSchema();
        $days = max(0, min(3650, (int)$this->settings(true)['HISTORY_RETENTION_DAYS']));
        if ($days === 0) return ['days' => 0, 'deleted' => 0];
        $st = $this->pdo->prepare('DELETE FROM `' . $this->table('zenx_abandoned_cart_history')
            . '` WHERE date_added < DATE_SUB(NOW(), INTERVAL ? DAY)');
        $st->bindValue(1, $days, PDO::PARAM_INT);
        $st->execute();
        $deleted = $st->rowCount();
        $this->saveSetting('LAST_CLEANUP_AT', (new DateTimeImmutable('now', $this->timezone()))->format('Y-m-d H:i:s'));
        $this->saveSetting('LAST_CLEANUP_COUNT', (string)$deleted);
        return ['days' => $days, 'deleted' => $deleted];
    }

    public function history(int $limit = 50): array
    {
        $this->ensureSchema();
        $st = $this->pdo->prepare('SELECT * FROM `' . $this->table('zenx_abandoned_cart_history') . '` ORDER BY history_id DESC LIMIT ?');
        $st->bindValue(1, $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }
}
