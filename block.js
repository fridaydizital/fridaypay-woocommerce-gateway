(() => {
    const data = window.wc.wcSettings.getSetting('fridaypay_data', {});
    const content = window.wp.element.createElement('span', null, data.description);
    window.wc.wcBlocksRegistry.registerPaymentMethod({
        name: 'fridaypay', label: data.title || 'FridayPay', ariaLabel: data.title || 'FridayPay',
        content, edit: content, canMakePayment: () => true, supports: { features: ['products'] }
    });
})();
