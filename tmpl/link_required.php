<?php defined('_JEXEC') or die; ?>
<link rel="stylesheet" href="<?= $this->assetUrl('css/consent.css') ?>">
<div id="googleauth-link-overlay" class="googleauth-overlay googleauth-blur-<?= (int) $blur ?>" role="alertdialog" aria-modal="true" aria-labelledby="googleauth-link-title" aria-describedby="googleauth-link-description googleauth-link-hint">
  <div class="googleauth-modal googleauth-link-modal" tabindex="-1">
    <h1 id="googleauth-link-title"><?= $e($title) ?></h1>
    <p id="googleauth-link-description"><?= $e($message) ?></p>
    <p id="googleauth-link-hint" class="googleauth-link-hint"><?= $e($hint) ?></p>
    <a class="googleauth-submit" href="<?= $e($loginUrl) ?>"><?= $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_LINK_REQUIRED_LOGIN_BUTTON')) ?></a>
    <a class="googleauth-cancel" href="<?= $e($cancelUrl) ?>"><?= $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_CANCEL')) ?></a>
    <a class="googleauth-close" href="<?= $e($cancelUrl) ?>" aria-label="<?= $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_CLOSE')) ?>">×</a>
  </div>
</div>
<script defer src="<?= $this->assetUrl('js/link_required.js') ?>"></script>
