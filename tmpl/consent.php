<?php defined('_JEXEC') or die; ?>
<?php if ($standalone): ?>
<!doctype html><html lang="<?= $e($language) ?>" dir="<?= $e($direction) ?>"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $e($title) ?></title></head><body>
<?php endif; ?>
<link rel="stylesheet" href="<?= $this->assetUrl('css/consent.css') ?>">
<div id="googleauth-overlay" class="googleauth-overlay googleauth-blur-<?= $blur ?>" role="dialog" aria-modal="true" aria-labelledby="googleauth-title" aria-describedby="googleauth-description">
  <div class="googleauth-modal" tabindex="-1">
    <h1 id="googleauth-title"><?= $e($title) ?></h1>
    <p id="googleauth-description"><?= $e($description) ?></p>
    <?php if (!empty($pending['error'])): ?><p class="googleauth-error" role="alert"><?= $e($pending['error']) ?></p><?php endif; ?>
    <form method="post" action="<?= $e($action) ?>" class="googleauth-consent-form">
      <input type="hidden" name="consent_token" value="<?= $e($pending['token']) ?>">
      <label class="googleauth-check"><input type="checkbox" name="accept_terms" value="1" required>
        <span><?= $checkbox ?></span>
      </label>
      <button class="googleauth-submit" type="submit"><?= $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_SUBMIT_BUTTON')) ?></button>
      <button class="googleauth-close" type="submit" name="cancel" value="1" formnovalidate aria-label="<?= $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_CLOSE')) ?>">×</button>
      <button class="googleauth-cancel" type="submit" name="cancel" value="1" formnovalidate><?= $e($this->pluginText('PLG_SYSTEM_GOOGLEAUTH_CANCEL')) ?></button>
    </form>
  </div>
</div>
<script defer src="<?= $this->assetUrl('js/consent.js') ?>"></script>
<?php if ($standalone): ?></body></html><?php endif; ?>
