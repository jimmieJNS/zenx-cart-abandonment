<?php 
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/** zenX Cart Abandonment unsubscribe confirmation. */ ?>
<div class="centerColumn" id="abandonedCartUnsubscribe" style="max-width:640px;margin:32px auto;padding:0 16px;">
  <h1>Cart Reminders</h1>
  <p><?php echo htmlspecialchars((string)($GLOBALS['zenxAcMessage'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></p>
  <p><a href="<?php echo zen_href_link(FILENAME_DEFAULT); ?>">Continue shopping</a></p>
</div>
