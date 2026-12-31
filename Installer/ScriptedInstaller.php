<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Cart Abandonment installer (combined zenX update).
 *
 * Idempotent and non-destructive:
 * - Creates zenx_scart + automatic-reminder tables if missing; never drops data.
 * - Inserts only missing RCS_* (original) and ZENX_ABANDONED_CART_*
 *   (automatic reminders) settings, all in the single original
 *   "zenX Cart Abandonment" configuration group. Existing values, zenx_scart
 *   history, reminder tracking, opt-outs and approval state are preserved.
 *   (The classic install_rcs.php could delete/recreate the RCS config
 *   group; this installer never does that.)
 * - Migrates a zenX Abandoned Cart (JnsAbandonedCart) install: its menu
 *   entry is replaced by Customers > zenX Cart Abandonment and its
 *   plugin_control row is removed so Plugin Manager shows one plugin.
 *   Do NOT uninstall JnsAbandonedCart first (that deletes its settings);
 *   install this plugin, then delete the old plugin folder and update
 *   the cron path. Classic zenX Cart Abandonment webroot files should also
 *   be removed after installing (see README) so the encapsulated pages
 *   are the ones that load.
 * - v1.0.2 rename: releases up to v1.0.1 shipped under the legacy
 *   plugin folder/identity (see migrateRenamedPlugin()); v1.0.2 ships
 *   as ZenxCartAbandonment with zenx_* names throughout. Settings keys
 *   and zenx_ tables did not change. After installing, delete the old
 *   plugin folder and update the cron path.
 * - Fresh installs start with automatic sending OFF and unapproved.
 * Uninstall removes menu entries and all RCS and ZENX_ABANDONED_CART
 * settings; tables are kept (purge SQL in README).
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys/
     *  addConfigurationGroup) arrived in Zen Cart 2.0.1, and
     *  addConfigurationGroup took (string $title, array $properties) there
     *  before switching to (array $properties) in 2.1. These wrappers use
     *  the core helpers when present (either signature) and do the same
     *  work directly on 2.0.0. */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION, $data);
    }

    private function zenxDeleteConfigurationKeys(array $keys): void
    {
        if (method_exists($this, 'deleteConfigurationKeys')) {
            $this->deleteConfigurationKeys($keys);
            return;
        }
        if (empty($keys)) return;
        global $db;
        $list = implode("','", array_map(static fn ($v) => $db->prepare_input((string)$v), $keys));
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key IN ('" . $list . "')");
    }

    private function zenxAddConfigurationGroup(array $properties): int
    {
        global $db;
        $title = (string)($properties['configuration_group_title'] ?? '');
        if ($title !== '') {
            $exists = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
                . " WHERE configuration_group_title = '" . $db->prepare_input($title) . "' LIMIT 1");
            if (!$exists->EOF) return (int)$exists->fields['configuration_group_id'];
        }
        if (empty($properties['sort_order'])) {
            // Zen Cart 2.0.1's helper fatals fixing up an empty sort_order
            // (double WHERE in its UPDATE); supply one so it never tries.
            $max = $db->Execute("SELECT COALESCE(MAX(configuration_group_id), 0) + 1 AS nxt FROM " . TABLE_CONFIGURATION_GROUP);
            $properties['sort_order'] = (int)$max->fields['nxt'];
        }
        if (method_exists($this, 'addConfigurationGroup')) {
            $method = new ReflectionMethod($this, 'addConfigurationGroup');
            $params = $method->getParameters();
            $firstType = !empty($params) ? $params[0]->getType() : null;
            if (count($params) >= 2 || ($firstType instanceof ReflectionNamedType && $firstType->getName() === 'string')) {
                // Zen Cart 2.0.1 signature: (string $group_title, array $properties)
                return (int)$this->addConfigurationGroup($title, $properties);
            }
            return (int)$this->addConfigurationGroup($properties);
        }
        $data = [];
        foreach (['configuration_group_title', 'configuration_group_description', 'sort_order', 'visible'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION_GROUP, $data);
        $groupId = (int)$db->insert_ID();
        if (empty($properties['sort_order']) && $groupId > 0) {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION_GROUP . " SET sort_order = " . $groupId
                . " WHERE configuration_group_id = " . $groupId);
        }
        return $groupId;
    }
    /** Original zenX Cart Abandonment settings: key => [title, default, description, sort, set_function, use_function] */
    private static function rcsDefs(): array
    {
        $bool = "zen_cfg_select_option(array('true', 'false'),";
        return [
            'RCS_BASE_DAYS' => ['Look back days', '30', 'Number of days to look back from today for carts.', 10, null, null],
            'RCS_REPORT_DAYS' => ['Sales Results Report days', '90', 'Number of days the sales results report takes into account. The more days the longer the SQL queries!.', 15, null, null],
            'RCS_EMAIL_TTL' => ['Contacted History Limit', '90', 'Number of days to give for Contacted emails before they no longer show as being sent', 20, null, null],
            'RCS_EMAIL_FRIENDLY' => ['Personalized E-Mails', 'true', "If <b>true</b> then the customer's name will be used in the greeting. If <b>false</b> then a generic greeting will be used.", 30, $bool, null],
            'RCS_EMAIL_COPIES_TO' => ['E-Mail Copies to', '', 'If you want copies of emails that are sent to customers by zenX Cart Abandonment, enter the email address here. If empty no copies are sent', 35, null, null],
            'RCS_SHOW_ATTRIBUTES' => ['Show Attributes', 'true', 'Controls display of item attributes.<br /><br />Some sites have attributes for their items.<br /><br />Set this to <b>true</b> if yours does and you want to show them, otherwise set to <b>false</b>.', 40, $bool, null],
            'RCS_CHECK_SESSIONS' => ['Ignore Customers with Sessions', 'false', 'If you want the tool to ignore customers with an active session (ie, probably still shopping) set this to <b>true</b>.<br /><br />Setting this to <b>false</b> will operate in the default manner of ignoring session data &amp; using less resources', 41, $bool, null],
            'RCS_CHECK_REPEAT' => ['Ignore Repeat Customers', 'false', 'Setting this to true will cause zenX Cart Abandonment to ignore carts by repeat customers', 45, $bool, null],
            'RCS_CURCUST_COLOR' => ['Current Customer Color', '0000FF', 'Color for the word/phrase used to notate a current customer<br /><br />A current customer is someone who has purchased items from your store in the past.', 50, null, null],
            'RCS_UNCONTACTED_COLOR' => ['Uncontacted Highlight Color', '80FFFF', 'Row highlight color for uncontacted customers.<br /><br />An uncontacted customer is one that you have <i>not</i> used this tool to send an email to before.', 60, null, null],
            'RCS_CONTACTED_COLOR' => ['Contacted Highlight Color', 'FF9FA2', 'Row highlight color for contacted customers.<br /><br />An contacted customer is one that you <i>have</i> used this tool to send an email to before.', 70, null, null],
            'RCS_MATCHED_ORDER_COLOR' => ['Matching Order Highlight', '9FFF22', 'Row highlight color for entrees that may have a matching order.<br /><br />An entry will be marked with this color if an order contains one or more of an item in the cart <b>and</b> matches either the cart\'s customer email address or database ID.', 72, null, null],
            'RCS_SKIP_MATCHED_CARTS' => ['Skip Carts w/Matched Orders', 'true', 'To ignore carts with an a matching order set this to <b>true</b>.<br /><br />Setting this to <b>false</b> will cause entries with a matching order to show, along with the matching order\'s status.<br /><br />See documentation for details.', 80, $bool, null],
            'RCS_AUTO_CHECK' => ['Auto pre-check \'safe\' carts to email', 'true', 'To pre-check the checkboxes for entries which are most likely safe to email (ie, not existing customers, not previously emailed, etc.) set this to <b>true</b>.<br /><br />Setting this to <b>false</b> will leave all entries unchecked (you will have to check each entry you want to send an email for).', 82, $bool, null],
            'RCS_CARTS_MATCH_ALL_DATES' => ['Match orders from any date', 'true', 'If <b>true</b> then any order found with a matching item will be considered a matched order.<br /><br />If <b>false</b> only orders placed after the cart are considered.', 84, $bool, null],
            'RCS_PENDING_SALE_STATUS' => ['Lowest Pending sales status', '1', 'The highest Order-Status value that an order can have and still be considered pending. Any value higher than this will be considered by zenX Cart Abandonment as a completed sale.<br /><br />(Assumes order-status values are numerically sequential to match fulfillment processes. zenX Cart Abandonment is only aware of the status-id-number.) See documentation for details.', 85, 'zen_cfg_pull_down_order_statuses(', 'zen_get_order_status_name'],
            'RCS_REPORT_EVEN_STYLE' => ['Report Even Row CSS Style', 'dataTableRow', 'Style for even rows in results report. Typical options are <i>dataTableRow</i> and <i>attributes-even</i>.', 90, null, null],
            'RCS_REPORT_ODD_STYLE' => ['Report Odd Row CSS Style', '', 'Style for odd rows in results report. Typical options are blank (ie, no entry) and <i>attributes-odd</i>.', 92, null, null],
        ];
    }


    /** Rename legacy (pre-zenx_) tables to zenx_ names, preserving data.
     *  Runs on install/upgrade before schema creation. If both legacy and
     *  zenx_ tables exist, nothing is renamed or dropped. */
    private function zenxRenameLegacyTables(): void
    {
        global $db;
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $map = ['scart' => 'zenx_scart'];
        $exists = function (string $t) use ($db): bool {
            $r = $db->Execute("SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='" . zen_db_input($t) . "'");
            return (int)$r->fields['c'] > 0;
        };
        foreach ($map as $legacy => $new) {
            foreach (array_unique([$prefix . $legacy, $legacy]) as $from) {
                $to = $prefix . $new;
                if ($from !== $to && $exists($from) && !$exists($to) && !$exists($new)) {
                    $db->Execute("RENAME TABLE `" . $from . "` TO `" . $to . "`");
                    break;
                }
            }
        }
    }

    /**
     * v1.0.2 rename migration. Releases up to v1.0.1 shipped under
     * the legacy plugin folder/identity named in $legacy below;
     * v1.0.2 ships as ZenxCartAbandonment with zenx_* names
     * throughout. Settings keys (RCS_*, ZENX_ABANDONED_CART_*) and
     * the zenx_ tables did not change, so history, opt-outs and
     * approval state carry over untouched. This removes the legacy
     * plugin registration and admin pages and moves admin-profile
     * access to the new page keys. The legacy strings in this one
     * method are kept solely to find and migrate them. After
     * installing v1.0.2 the old plugin folder can be deleted and
     * the cron path updated to the new folder/version.
     */
    private function migrateRenamedPlugin(): void
    {
        global $db;
        $legacy = [
            'unique_key' => 'JnsCartAbandonment',
            'page_keys' => [
                'customersJnsCartAbandonment' => 'customersZenxCartAbandonment',
                'reportsJnsCartAbandonment' => 'reportsZenxCartAbandonment',
                'configJnsCartAbandonment' => 'configZenxCartAbandonment',
            ],
        ];
        $pluginTable = defined('TABLE_PLUGIN_CONTROL')
            ? TABLE_PLUGIN_CONTROL
            : DB_PREFIX . 'plugin_control';
        $check = $db->Execute("SHOW TABLES LIKE '" . str_replace('_', '\\_', $pluginTable) . "'");
        if (!$check->EOF) {
            $db->Execute("DELETE FROM `" . $pluginTable . "` WHERE unique_key = '"
                . zen_db_input($legacy['unique_key']) . "'");
        }
        $versionsTable = DB_PREFIX . 'plugin_control_versions';
        $check = $db->Execute("SHOW TABLES LIKE '" . str_replace('_', '\\_', $versionsTable) . "'");
        if (!$check->EOF) {
            $db->Execute("DELETE FROM `" . $versionsTable . "` WHERE unique_key = '"
                . zen_db_input($legacy['unique_key']) . "'");
        }
        $profilesTable = defined('TABLE_ADMIN_PAGES_TO_PROFILES')
            ? TABLE_ADMIN_PAGES_TO_PROFILES
            : DB_PREFIX . 'admin_pages_to_profiles';
        $check = $db->Execute("SHOW TABLES LIKE '" . str_replace('_', '\\_', $profilesTable) . "'");
        if (!$check->EOF) {
            foreach ($legacy['page_keys'] as $oldKey => $newKey) {
                $db->Execute("INSERT IGNORE INTO `" . $profilesTable . "` (profile_id, page_key)"
                    . " SELECT profile_id, '" . zen_db_input($newKey) . "' FROM `" . $profilesTable . "`"
                    . " WHERE page_key = '" . zen_db_input($oldKey) . "'");
                $db->Execute("DELETE FROM `" . $profilesTable . "` WHERE page_key = '"
                    . zen_db_input($oldKey) . "'");
            }
        }
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(array_keys($legacy['page_keys']));
        }
        // Existing installs: refresh descriptions reworded since they
        // were first stored (v1.0.2 odd-style fix; v1.0.6 zenX naming)
        // so the stored text matches. Values are never touched.
        foreach (['RCS_REPORT_ODD_STYLE', 'RCS_EMAIL_COPIES_TO', 'RCS_PENDING_SALE_STATUS'] as $refreshKey) {
            $def = self::rcsDefs()[$refreshKey];
            $db->Execute("UPDATE " . TABLE_CONFIGURATION
                . " SET configuration_description = '" . zen_db_input($def[2]) . "'"
                . " WHERE configuration_key = '" . zen_db_input($refreshKey) . "'");
        }
    }

    protected function executeInstall()
    {
        $this->zenxRenameLegacyTables();
        $this->migrateRenamedPlugin();
        global $db;
        require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxCartAbandonmentManager.php';
        $manager = new ZenxCartAbandonmentManager();
        $manager->ensureSchema();
        $groupId = $manager->configGroupId();

        // Original RCS settings: insert missing only, preserve existing.
        foreach (self::rcsDefs() as $key => [$title, $default, $desc, $sort, $setFn, $useFn]) {
            if ($manager->rawConfig($key) !== null) continue;
            $props = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $desc,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort,
            ];
            if ($setFn !== null) $props['set_function'] = $setFn;
            if ($useFn !== null) $props['use_function'] = $useFn;
            $this->zenxAddConfigurationKey($key, $props);
        }

        // Automatic-reminder settings (zenX Abandoned Cart keys, preserved
        // on migration so approval/tracking carry over).
        $legacy = [
            'DELAY_DAYS' => 'JNS_ABANDONED_CART_DELAY_DAYS',
            'INTERVAL2_DAYS' => 'JNS_ABANDONED_CART_INTERVAL_DAYS',
            'MAX_REMINDERS' => 'JNS_ABANDONED_CART_MAX_REMINDERS',
            'MAX_AGE_DAYS' => 'JNS_ABANDONED_CART_MAX_AGE_DAYS',
            'MAX_PER_RUN' => 'JNS_ABANDONED_CART_MAX_PER_RUN',
            'SUBJECT1' => 'JNS_ABANDONED_CART_SUBJECT',
        ];
        $sort = 100;
        foreach (ZenxCartAbandonmentManager::settingDefs() as $short => [$title, $default]) {
            $key = ZenxCartAbandonmentManager::PREFIX . $short;
            if ($manager->rawConfig($key) !== null) { $sort++; continue; }
            $value = $default;
            if (isset($legacy[$short])) {
                $old = $manager->rawConfig($legacy[$short]);
                if ($old !== null && $old !== '') $value = $old;
            }
            if ($short === 'SENDER_NAME') $value = (string)$manager->rawConfig('STORE_NAME', 'Store');
            if ($short === 'SENDER_EMAIL' || $short === 'REPLY_TO') {
                $value = (string)($manager->rawConfig('EMAIL_FROM') ?: $manager->rawConfig('STORE_OWNER_EMAIL_ADDRESS', ''));
            }
            if ($short === 'STORE_ADDRESS') $value = trim(strip_tags((string)$manager->rawConfig('STORE_NAME_ADDRESS', '')));
            if ($short === 'SECRET') $value = bin2hex(random_bytes(32));
            if ($short === 'ENABLED' || $short === 'APPROVED') $value = '0';
            $this->zenxAddConfigurationKey($key, [
                'configuration_title' => $title,
                'configuration_value' => $value,
                'configuration_description' => 'Automatic reminders: managed in Customers > zenX Cart Abandonment > Automatic Reminders tab.',
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ]);
        }
        if (trim((string)$manager->rawConfig(ZenxCartAbandonmentManager::PREFIX . 'SECRET', '')) === '') {
            $manager->saveSetting('SECRET', bin2hex(random_bytes(32)));
        }

        // One group: move any automatic settings still in the old zenX
        // Abandoned Cart group into the zenX Cart Abandonment group, then
        // remove the old group if it is empty.
        $oldGroup = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
            . " WHERE configuration_group_title IN ('zenX Abandoned Cart','Recover Cart Sales','zenX Recovered Cart Sales','Recovered Cart Sales','zenX Recover Cart Sales','zenX Recovered Sales Results') LIMIT 1");
        while (!$oldGroup->EOF) {
            $oldId = (int)$oldGroup->fields['configuration_group_id'];
            if ($oldId !== $groupId) {
                $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_group_id=" . $groupId
                    . " WHERE configuration_group_id=" . $oldId);
                $left = $db->Execute("SELECT COUNT(*) AS c FROM " . TABLE_CONFIGURATION
                    . " WHERE configuration_group_id=" . $oldId);
                if ((int)$left->fields['c'] === 0) {
                    $db->Execute("DELETE FROM " . TABLE_CONFIGURATION_GROUP
                        . " WHERE configuration_group_id=" . $oldId);
                }
            }
            $oldGroup = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
                . " WHERE configuration_group_title IN ('zenX Abandoned Cart','Recover Cart Sales','zenX Recovered Cart Sales','Recovered Cart Sales','zenX Recover Cart Sales','zenX Recovered Sales Results') LIMIT 1");
        }

        // Admin pages: one Customers page (tabs), Reports results tab,
        // Configuration > zenX Cart Abandonment. Replaces both predecessor menus.
        zen_deregister_admin_pages([
            'customersJnsAbandonedCart', 'recover_cart_sales',
            'stats_recover_cart_sales', 'config_recover_cart_sales',
            'customersZenxCartAbandonment', 'reportsZenxCartAbandonment',
            'configZenxCartAbandonment',
        ]);
        zen_register_admin_page('customersZenxCartAbandonment', 'BOX_CUSTOMERS_ZENX_CART_ABANDONMENT',
            'FILENAME_ZENX_CART_ABANDONMENT', '', 'customers', 'Y', 93);
        zen_register_admin_page('reportsZenxCartAbandonment', 'BOX_REPORTS_ZENX_CART_ABANDONMENT',
            'FILENAME_ZENX_CART_ABANDONMENT', 'tab=results', 'reports', 'Y', 200);
        zen_register_admin_page('configZenxCartAbandonment', 'BOX_CONFIG_ZENX_CART_ABANDONMENT',
            'FILENAME_CONFIGURATION', 'gID=' . $groupId, 'configuration', 'Y', 77);
        foreach (['customersZenxCartAbandonment', 'reportsZenxCartAbandonment', 'configZenxCartAbandonment'] as $pageKey) {
            $db->Execute("INSERT IGNORE INTO " . TABLE_ADMIN_PAGES_TO_PROFILES
                . " (profile_id, page_key) VALUES (1, '" . $pageKey . "')");
        }
        $db->Execute("DELETE FROM " . TABLE_ADMIN_PAGES_TO_PROFILES
            . " WHERE page_key IN ('customersJnsAbandonedCart','recover_cart_sales','stats_recover_cart_sales','config_recover_cart_sales')");

        // Migration: retire the zenX Abandoned Cart plugin registration so
        // Plugin Manager shows the single combined plugin. Settings and
        // tables above are already preserved; the old folder can be deleted.
        if (defined('TABLE_PLUGIN_CONTROL')) {
            $db->Execute("DELETE FROM " . TABLE_PLUGIN_CONTROL . " WHERE unique_key IN ('JnsAbandonedCart','JnsRecoverCartSales')");
        }
        $versionsTable = DB_PREFIX . 'plugin_control_versions';
        $check = $db->Execute("SHOW TABLES LIKE '" . str_replace('_', '\\_', $versionsTable) . "'");
        if (!$check->EOF) {
            $db->Execute("DELETE FROM `" . $versionsTable . "` WHERE unique_key IN ('JnsAbandonedCart','JnsRecoverCartSales')");
        }

        // v1.0.13 rename sweep: stored settings descriptions still
        // carrying the predecessor name now read zenX Cart Abandonment.
        $db->Execute("UPDATE " . TABLE_CONFIGURATION
            . " SET configuration_description = REPLACE(configuration_description, 'zenX Abandoned Cart', 'zenX Cart Abandonment')"
            . " WHERE configuration_description LIKE '%zenX Abandoned Cart%'");
        $db->Execute("UPDATE " . TABLE_CONFIGURATION
            . " SET configuration_description = REPLACE(REPLACE(REPLACE(configuration_description,"
            . " 'abandoned carts', 'carts'), 'abandoned cart', 'cart'), 'recover cart sales', 'zenX Cart Abandonment')"
            . " WHERE configuration_key LIKE 'RCS_%'");

        parent::executeInstall();
        return true;
    }

    protected function executeUpgrade($oldVersion = null)
    {
        $this->zenxRenameLegacyTables();
        $this->executeInstall();
        parent::executeUpgrade($oldVersion);
        return true;
    }
    /** Remove this plugin's Configuration section once its keys are
     *  gone. Only deletes the group row when no configuration rows
     *  remain in it, so a shared group (e.g. the common "zenX"
     *  group) survives while another plugin still uses it. */
    private function zenxDeleteEmptyConfigurationGroup(string $title): void
    {
        global $db;
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP')
            ? TABLE_CONFIGURATION_GROUP : $prefix . 'configuration_group';
        $configTable = defined('TABLE_CONFIGURATION')
            ? TABLE_CONFIGURATION : $prefix . 'configuration';
        $db->Execute("DELETE FROM " . $groupTable
            . " WHERE configuration_group_title = '"
            . $db->prepare_input($title) . "'"
            . " AND NOT EXISTS (SELECT 1 FROM " . $configTable
            . " WHERE " . $configTable . ".configuration_group_id = "
            . $groupTable . ".configuration_group_id)");
    }

    /** Hide this plugin's Configuration section on uninstall while
     *  keeping its setting values for a reinstall (documented in
     *  README/INSTRUCTIONS, with purge SQL there). */
    private function zenxHideConfigurationGroup(string $title): void
    {
        global $db;
        $prefix = defined('DB_PREFIX') ? (string)DB_PREFIX : '';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP')
            ? TABLE_CONFIGURATION_GROUP : $prefix . 'configuration_group';
        $db->Execute("UPDATE " . $groupTable . " SET visible = 0"
            . " WHERE configuration_group_title = '"
            . $db->prepare_input($title) . "'");
    }



    protected function executeUninstall()
    {
        require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxCartAbandonmentManager.php';
        zen_deregister_admin_pages([
            'customersZenxCartAbandonment', 'reportsZenxCartAbandonment',
            'configZenxCartAbandonment',
        ]);
        $keys = array_keys(self::rcsDefs());
        foreach (array_keys(ZenxCartAbandonmentManager::settingDefs()) as $short) {
            $keys[] = ZenxCartAbandonmentManager::PREFIX . $short;
        }
        $this->zenxDeleteConfigurationKeys($keys);
        $this->zenxDeleteEmptyConfigurationGroup('zenX Cart Abandonment');
        parent::executeUninstall();
        return true;
    }
}
