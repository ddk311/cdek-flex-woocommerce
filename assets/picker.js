/* global CFW */
(function () {
    'use strict';
    const request = async (data, signal) => {
        const body = new URLSearchParams(Object.assign({action: 'cfw_checkout', nonce: CFW.nonce}, data));
        const r = await fetch(CFW.ajax, {method: 'POST', credentials: 'same-origin', body, signal});
        let result; try { result = await r.json(); } catch (_) { throw new Error('Не удалось получить ответ. Обновите страницу.'); }
        if (!r.ok || !result.success) throw new Error(result.data?.message || 'Не удалось загрузить пункты выдачи.');
        return result.data;
    };
    let mapsPromise;
    const loadMaps = () => {
        if (!mapsPromise) mapsPromise = new Promise((resolve, reject) => {
            if (window.ymaps) { window.ymaps.ready(() => resolve(window.ymaps)); return; }
            const script = document.createElement('script');
            script.src = 'https://api-maps.yandex.ru/2.1/?lang=ru_RU&apikey=' + encodeURIComponent(CFW.mapKey);
            script.onload = () => window.ymaps ? window.ymaps.ready(() => resolve(window.ymaps)) : reject(new Error('Карта недоступна. Используйте список.'));
            script.onerror = () => { mapsPromise = null; reject(new Error('Карта недоступна. Используйте список.')); };
            document.head.appendChild(script);
        });
        return mapsPromise;
    };
    const node = (tag, text, props = {}) => { const el = document.createElement(tag); if (text) el.textContent = text; Object.assign(el, props); return el; };
    function mount(root, key, save, initial = {}) {
        let disposed = false, lookup, map, sequence = 0;
        const controller = new AbortController(); root.replaceChildren();
        const status = node('p', '', {role: 'status'});
        const cities = node('select', '', {ariaLabel: 'Населённый пункт СДЭК'});
        const points = node('select', '', {ariaLabel: 'Пункт выдачи или постамат СДЭК'});
        const search = node('input', '', {type: 'search', placeholder: 'Поиск ПВЗ по адресу или коду', ariaLabel: 'Поиск пункта выдачи'});
        const apply = node('button', 'Сохранить выбор', {type: 'button', className: 'button'});
        const retry = node('button', 'Загрузить пункты выдачи', {type: 'button', className: 'button'});
        const mapButton = node('button', 'Показать карту', {type: 'button', className: 'button'});
        const mapRoot = node('div', '', {className: 'cfw-map', hidden: true});
        const controls = node('div', '', {className: 'cfw-controls', hidden: true});
        controls.append(node('label', 'Населённый пункт'), cities, node('label', 'ПВЗ / постамат (для доставки курьером оставьте пустым)'), search, points, apply);
        if (CFW.mapKey) controls.append(mapButton);
        root.append(node('h4', 'СДЭК · посылка ' + (Number(key) + 1)), retry, controls, mapRoot, status);
        const fill = (selected = '') => {
            points.replaceChildren(node('option', 'Не выбран — доставка курьером', {value: ''}));
            const query = search.value.toLocaleLowerCase();
            (lookup?.points || []).filter(p => !query || p.label.toLocaleLowerCase().includes(query) || p.code === selected).forEach(p => {
                points.append(node('option', p.label + (p.type === 'POSTAMAT' ? ' · постамат' : ''), {value: p.code}));
            });
            points.value = selected;
        };
        const load = async (city = 0) => {
            const n = ++sequence; apply.disabled = true; retry.disabled = true; controls.hidden = true;
            status.textContent = 'Загружаем справочник СДЭК…';
            if (map) { map.destroy(); map = null; } mapRoot.hidden = true;
            try {
                const result = await request({operation: 'lookup', package: key, city}, controller.signal);
                if (disposed || n !== sequence) return;
                lookup = result; cities.replaceChildren(node('option', 'Выберите населённый пункт', {value: ''}));
                result.cities.forEach(c => cities.append(node('option', c.label, {value: c.code})));
                cities.value = String(result.city || '');
                fill(initial.hash === result.hash && Number(initial.city) === Number(result.city) ? initial.point : '');
                controls.hidden = false; apply.disabled = !result.city;
                status.textContent = initial.hash === result.hash && initial.point && initial.point === points.value ? 'Выбран ПВЗ: ' + points.options[points.selectedIndex].text + '. Выбор сохранён.' : result.cities.length ? 'Выберите пункт и сохраните выбор. При доставке курьером достаточно города.' : 'Город не найден. Проверьте название и индекс в адресе доставки.';
            } catch (e) { if (!disposed && n === sequence && e.name !== 'AbortError') status.textContent = e.message; }
            finally { if (!disposed && n === sequence) retry.disabled = false; }
        };
        cities.addEventListener('change', () => { initial = {}; load(Number(cities.value)); });
        retry.addEventListener('click', () => load());
        search.addEventListener('input', () => fill(points.value));
        points.addEventListener('change', () => { status.textContent = 'Выбор изменён. Нажмите «Сохранить выбор».'; });
        apply.addEventListener('click', async () => {
            apply.disabled = true; status.textContent = 'Сохраняем…';
            try {
                await save({package: key, city: Number(cities.value), point: points.value, hash: lookup.hash});
                if (!disposed) { initial = {city: Number(cities.value), point: points.value, hash: lookup.hash}; status.textContent = 'Выбор сохранён.'; }
            } catch (e) { if (!disposed) status.textContent = e.message || 'Ошибка сохранения.'; }
            finally { if (!disposed) apply.disabled = false; }
        });
        mapButton.addEventListener('click', async () => {
            mapButton.disabled = true;
            try {
                const ymaps = await loadMaps(); if (disposed) return;
                const available = (lookup?.points || []).filter(p => p.lat && p.lon);
                if (!available.length) throw new Error('В этом городе нет пунктов с координатами.');
                mapRoot.hidden = false; if (map) map.destroy();
                map = new ymaps.Map(mapRoot, {center: [available[0].lat, available[0].lon], zoom: 11, controls: ['zoomControl']});
                const escape = text => String(text).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
                available.forEach(p => {
                    const mark = new ymaps.Placemark([p.lat, p.lon], {hintContent: escape(p.label)});
                    mark.events.add('click', () => { search.value = ''; fill(p.code); status.textContent = p.label + '. Нажмите «Сохранить выбор».'; });
                    map.geoObjects.add(mark);
                });
                if (available.length > 1) map.setBounds(map.geoObjects.getBounds(), {checkZoomRange: true, zoomMargin: 24});
            } catch (e) { if (!disposed) status.textContent = e.message; }
            finally { if (!disposed) mapButton.disabled = false; }
        });
        if (initial.city) load(Number(initial.city));
        return () => { disposed = true; controller.abort(); if (map) map.destroy(); };
    }
    window.CFWPicker = {request, mount};
})();
