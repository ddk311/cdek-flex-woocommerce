/* global wp, wc, CFWPicker */
(function () {
    const {createElement: h, useEffect, useRef, useState} = wp.element;
    const {ExperimentalOrderMeta, extensionCartUpdate} = wc.blocksCheckout;
    function Picker({entry}) {
        const ref = useRef(null);
        useEffect(() => CFWPicker.mount(ref.current, entry.key, data => extensionCartUpdate({namespace: 'cdek-flex', data}), entry.selection.hash === entry.hash ? entry.selection : {}), [entry.key, entry.hash]);
        return h('div', {ref, className: 'cfw-picker'});
    }
    function Panel({cart}) {
        const [packages, setPackages] = useState([]), [error, setError] = useState('');
        const address = JSON.stringify(cart?.shippingAddress || cart?.shipping_address || {});
        useEffect(() => {
            let active = true;
            CFWPicker.request({operation: 'packages'}).then(data => { if (active) { setPackages(data); setError(''); } }).catch(e => { if (active) setError(e.message); });
            return () => { active = false; };
        }, [address]);
        if (!packages.length && !error) return null;
        return h('section', {className: 'cfw-checkout', 'aria-label': 'Доставка СДЭК'},
            error ? h('p', {role: 'alert'}, error) : null,
            ...packages.map(entry => h(Picker, {key: entry.key, entry})));
    }
    if (ExperimentalOrderMeta) wp.plugins.registerPlugin('cdek-flex', {scope: 'woocommerce-checkout', render: () => h(ExperimentalOrderMeta, null, h(Panel))});
})();
