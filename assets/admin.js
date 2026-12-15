/* global jQuery, CFWAdmin */
jQuery(function ($) {
    function send(data, $scope) {
        const $buttons = $scope.find('button').prop('disabled', true);
        $scope.find('.cfw-result').text('Выполняется…');
        return $.post(CFWAdmin.ajax, Object.assign({action: 'cfw_admin', nonce: CFWAdmin.nonce}, data))
            .done(function (r) { $scope.find('.cfw-result').text(typeof r.data === 'string' ? r.data : JSON.stringify(r.data, null, 2)); })
            .fail(function (r) { $scope.find('.cfw-result').text(r.responseJSON?.data?.message || 'Нет ответа. Проверьте состояние перед повторной отправкой.'); })
            .always(function () { $buttons.prop('disabled', false); });
    }
    $(document).on('click', '.cfw-action', function () {
        const $scope = $(this).closest('.cfw-shipment'), operation = this.dataset.action;
        if (['create', 'cancel', 'intake', 'intake_cancel'].includes(operation) && !window.confirm('Выполнить операцию в СДЭК?')) return;
        const data = {order: $('#cfw-admin').data('order'), item: $scope.data('item'), operation,
            packing: $scope.find('.cfw-packing').val(), date: $scope.find('.cfw-date').val(), from: $scope.find('.cfw-from').val(), to: $scope.find('.cfw-to').val()};
        if (operation.startsWith('download_')) {
            const form = document.createElement('form'); form.method = 'POST'; form.action = CFWAdmin.download; form.target = '_blank';
            Object.entries(Object.assign(data, {action: 'cfw_download', nonce: CFWAdmin.nonce})).forEach(([name, value]) => {
                const input = document.createElement('input'); input.type = 'hidden'; input.name = name; input.value = value || ''; form.appendChild(input);
            });
            document.body.appendChild(form); form.submit(); form.remove(); return;
        }
        send(data, $scope);
    });
    $(document).on('click', '.cfw-prepare-button', function () {
        const $scope = $(this).closest('.cfw-prepare');
        if (!window.confirm('Преобразовать выбранную строку доставки в CDEK Flex?')) return;
        send({order: $('#cfw-admin').data('order'), operation: 'prepare', item: $scope.find('.cfw-line').val(), instance: $scope.find('.cfw-instance').val(), city: $scope.find('.cfw-city').val(), tariff: $scope.find('.cfw-tariff').val(), point: $scope.find('.cfw-point').val()}, $scope);
    });
});
