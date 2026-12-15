{{-- Виджет ПВЗ Яндекс Доставки v2 (только РФ). Страница вызывает
     window.__pvzSync(show) из своего sync(): pickup/abroad — false.
     Выбор точки: YaNddWidgetPointSelected → delivery_pvz_id + city + address_line.
     Если виджет не загрузился (adblock) — адрес вводится текстом ниже. --}}
<div class="field" id="pvz-wrap" style="display: none;">
    <label>Пункт выдачи Яндекс Доставки (основной способ по России)</label>
    <div id="delivery-widget"></div>
    <div class="hint">Выберите пункт на карте и нажмите «Продолжить» — город и адрес заполнятся сами,
        почтовый индекс при этом не нужен. Если карта не загрузилась (блокировщик рекламы) —
        впишите адрес пункта ниже текстом.</div>
    <input type="hidden" id="delivery_pvz_id" name="delivery_pvz_id" value="{{ old('delivery_pvz_id') }}">
</div>
<script async src="https://widget-pvz.dostavka.yandex.net/widget.js?v=2"></script>
<script>
    (function () {
        var wrap = document.getElementById('pvz-wrap');
        var cityInput = document.getElementById('city');
        var started = false;
        if (!wrap || !cityInput) { return; }

        function startPvzWidget() {
            if (started || !window.YaDelivery) { return; }
            started = true;
            YaDelivery.createWidget({
                containerId: 'delivery-widget',
                params: {
                    city: cityInput.value || 'Москва',
                    size: { height: '450px', width: '100%' },
                    delivery_price: '',
                    delivery_term: '',
                    show_select_button: true,
                    filter: {
                        type: ['pickup_point', 'terminal'],
                        payment_methods: ['already_paid', 'card_on_receipt'],
                        payment_methods_filter: 'or'
                    }
                }
            });
        }
        document.addEventListener('YaNddWidgetLoad', function () {
            if (wrap.style.display !== 'none') { startPvzWidget(); }
        });
        document.addEventListener('YaNddWidgetPointSelected', function (e) {
            var d = e.detail || {};
            var a = d.address || {};
            if (d.id) { document.getElementById('delivery_pvz_id').value = d.id; }
            if (a.locality) { cityInput.value = a.locality; }
            if (a.full_address) { document.getElementById('address_line').value = a.full_address; }
        });
        cityInput.addEventListener('change', function () {
            if (window.YaDelivery && YaDelivery.setParams && cityInput.value) {
                YaDelivery.setParams({ city: cityInput.value });
            }
        });
        window.__pvzSync = function (show) {
            wrap.style.display = show ? '' : 'none';
            if (show) { startPvzWidget(); }
        };
    })();
</script>
