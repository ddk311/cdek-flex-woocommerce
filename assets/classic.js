/* global jQuery, CFWPicker */
jQuery(function ($) {
    let cleanups = [], generation = 0;
    async function init() {
        const current = ++generation; cleanups.forEach(fn => fn()); cleanups = [];
        const section = document.querySelector('.cfw-checkout'); if (!section) return;
        const container = section.querySelector('.cfw-pickers'); container.replaceChildren();
        try {
            const packages = await CFWPicker.request({operation: 'packages'});
            if (current !== generation) return;
            section.hidden = !packages.length;
            packages.forEach(entry => {
                const key = Number(entry.key), root = document.createElement('div'); root.className = 'cfw-picker'; container.appendChild(root);
                cleanups.push(CFWPicker.mount(root, key, async data => {
                    await CFWPicker.request(Object.assign({operation: 'select'}, data));
                    $(document.body).trigger('update_checkout');
                }, entry.selection.hash === entry.hash ? entry.selection : {}));
            });
        } catch (e) { if (current === generation) container.textContent = e.message; }
    }
    $(document.body).on('updated_checkout', init); init();
});
