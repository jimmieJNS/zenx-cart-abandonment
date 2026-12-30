<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
// zenX Cart Abandonment admin filenames.
if (!defined('FILENAME_ZENX_CART_ABANDONMENT')) define('FILENAME_ZENX_CART_ABANDONMENT', 'zenx_cart_abandonment');
if (!defined('TABLE_SCART')) define('TABLE_SCART', DB_PREFIX . 'zenx_scart');
