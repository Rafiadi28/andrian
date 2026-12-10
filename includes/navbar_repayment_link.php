<?php
/** Link navigasi Parameter Repayment — include di navbar per role. */
if (!function_exists('canAccessRepaymentParameterPage')) {
    require_once __DIR__ . '/../helpers/repayment_rbac.php';
}
if (canAccessRepaymentParameterPage()):
?>
<?php $repNavActive = (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'master_parameter_repayment.php') ? 'active' : ''; ?>
<a href="<?= BASE_URL ?>/admin/master_parameter_repayment.php" class="<?= $repNavActive ?>" title="Parameter Repayment">
    <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round"
            d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.066 2.573c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.573 1.066c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.066-2.573c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z">
        </path>
        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
    </svg>
    <span class="nav-text">Parameter Repayment</span>
</a>
<?php endif; ?>
