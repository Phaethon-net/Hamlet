<?php
// Banner: title left, Phaethon credit + eye-order toggle right.
$odFirst    = $_SESSION['od_first'] ?? false;
$orderLabel = $odFirst ? 'OD &nbsp;|&nbsp; OS' : 'OS &nbsp;|&nbsp; OD';
$toggleUrl  = htmlspecialchars($baseURL . 'set_eye_order.php');
?>
<hr>
<div class='banner-content'>
    <div class='banner-left'>
        <span class='title-script'>Hamlet</span>&nbsp;<span class='title-plain'>Fields</span>
    </div>
    <div class='banner-right'>
<?php if (!empty($user) && function_exists('lec_auth_badge_html')): ?>
        <span class='signed-in'><?= lec_auth_badge_html() ?></span><br>
<?php endif; ?>
        <span class='phaethon'>Phaethon.net</span><br>
        <span class='version'>v.<?= htmlspecialchars($version) ?></span><br>
        <span class='eye-toggle-label'>OD/OS Precedence</span>
        <a class='eye-order-link<?= $odFirst ? ' active' : '' ?>' href='<?= $toggleUrl ?>'><?= $orderLabel ?></a>
    </div>
</div>
