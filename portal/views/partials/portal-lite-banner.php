<?php

declare(strict_types=1);

use Portal\Support\PortalLite;

if (!PortalLite::isEnabled()) {
    return;
}
?>
<div class="portal-lite-banner mb-3 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-amber-950" role="status" aria-live="polite">
  <div class="flex items-start gap-2">
    <span class="material-symbols-outlined text-amber-700 shrink-0" aria-hidden="true">lan</span>
    <div class="min-w-0">
      <strong class="block text-sm font-extrabold">نسخة محلية (Lite)</strong>
      <p class="text-xs mt-0.5 leading-relaxed"><?= h(PortalLite::bannerMessage()) ?></p>
    </div>
  </div>
</div>
