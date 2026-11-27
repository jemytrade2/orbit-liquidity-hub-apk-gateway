(function () {
    if (!window.wc || !window.wc.wcBlocksRegistry) {
        return;
    }

    const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
    const { getSetting } = window.wc.wcSettings;
    const { decodeEntities } = window.wp.htmlEntities;
    const { createElement } = window.wp.element;

    const settings = getSetting('lp_ewallet_data', {});

    // Default label and title from settings
    const label = decodeEntities(settings.title) || 'E-Wallet / Bank Transfer (Local Egypt)';

    // Component that renders the description underneath the payment method in the block
    const Content = () => {
        return createElement(
            'div',
            null,
            decodeEntities(settings.description || '')
        );
    };

    const Block_Gateway = {
        name: 'lp_ewallet',
        label: createElement(
            'span',
            null,
            label
        ),
        content: createElement(Content, null),
        edit: createElement(Content, null),
        canMakePayment: () => true,
        ariaLabel: label,
        supports: {
            features: settings.supports || ['products'],
        },
    };

    registerPaymentMethod(Block_Gateway);
})();
