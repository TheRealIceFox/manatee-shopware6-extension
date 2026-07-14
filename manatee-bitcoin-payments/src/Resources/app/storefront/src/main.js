import ManateePaymentStatusPlugin from './plugin/manatee-payment-status.plugin';

const PluginManager = window.PluginManager;

PluginManager.register(
    'ManateePaymentStatus',
    ManateePaymentStatusPlugin,
    '[data-manatee-payment-status]'
);
