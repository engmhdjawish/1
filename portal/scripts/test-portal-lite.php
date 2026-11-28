<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Portal\Support\PortalLite;

$failures = 0;

$assertTrue = static function (bool $cond, string $label) use (&$failures): void {
    if ($cond) {
        echo "OK  {$label}\n";

        return;
    }
    echo "FAIL {$label}\n";
    ++$failures;
};

putenv('PORTAL_LITE=0');
$_ENV['PORTAL_LITE'] = '0';
$assertTrue(!PortalLite::isEnabled(), 'PORTAL_LITE=0 disables lite');

putenv('PORTAL_LITE=1');
$_ENV['PORTAL_LITE'] = '1';
$assertTrue(PortalLite::isEnabled(), 'PORTAL_LITE=1 enables lite');

$patched = PortalLite::applyDisplayOptions([
    'show_price' => true,
    'allow_cart' => true,
    'allow_order' => true,
]);
$assertTrue(($patched['allow_order'] ?? true) === false, 'lite forces allow_order=false');
$assertTrue(($patched['allow_cart'] ?? false) === true, 'lite keeps allow_cart');

putenv('PORTAL_LITE=0');
$_ENV['PORTAL_LITE'] = '0';
$normal = PortalLite::applyDisplayOptions(['allow_order' => true]);
$assertTrue(($normal['allow_order'] ?? false) === true, 'non-lite keeps allow_order');

exit($failures > 0 ? 1 : 0);
