(function ($) {
    'use strict';
    let running = false;
    const status = $('#uniforma-status');
    function request(action, data) {
        return $.ajax({url: UniformaCatDic.url, type: 'POST', timeout: 120000,
            data: $.extend({action: 'uniforma_catdic_' + action, nonce: UniformaCatDic.nonce}, data || {})});
    }
    function errorText(xhr) {
        const data = xhr && xhr.responseJSON && xhr.responseJSON.data;
        return (data && data.message) || 'La conexión se interrumpió. Podés reintentar.';
    }

    /* ---------- Precios ---------- */
    const pstatus = $('#uniforma-price-status');
    let prows = [];
    function priceBusy(v) { $('#uniforma-price-review, #uniforma-price-apply, #uniforma-price-reset, input[name=uniforma-iva]').prop('disabled', v); }
    function resultClass(r) {
        if (r.state !== 'ready') return 'ucd-' + r.state;
        if (r.message.indexOf('+') !== -1) return 'ucd-up';
        if (/X5: -/.test(r.message)) return 'ucd-down';
        return 'ucd-ready';
    }
    function renderPrices() {
        const table = $('<table class="widefat striped"><thead><tr><th style="width:24px"><input type="checkbox" id="ucd-all" checked></th><th>Fila / artículo en la lista</th><th>Producto en la web</th><th>Hoy X5 · X10 · X20 · X50</th><th>Nuevo X5 · X10 · X20 · X50</th><th>Resultado</th></tr></thead></table>');
        const body = $('<tbody>').appendTo(table);
        prows.forEach(function (r) {
            const tr = $('<tr>').attr('data-i', r.i).appendTo(body);
            $('<td>').append(r.state === 'ready' ? $('<input type="checkbox" class="ucd-sel" checked>').val(r.i) : '').appendTo(tr);
            const first = $('<td>').append($('<strong>').text(r.row + '. '), document.createTextNode(r.list_name)).appendTo(tr);
            if (r.note) first.append('<br>', $('<small class="uniforma-note">').text(r.note));
            $('<td>').text(r.target || (r.name + ' (' + r.sku + ')')).appendTo(tr);
            $('<td class="num">').text(r.current && r.current[5] ? [r.current[5], r.current[10], r.current[20], r.current[50]].join(' · ') : '—').appendTo(tr);
            $('<td class="num">').text([r.new[5], r.new[10], r.new[20], r.new[50]].join(' · ')).appendTo(tr);
            $('<td class="ucd-result">').addClass(resultClass(r)).text(r.message).appendTo(tr);
        });
        $('#uniforma-price-table').empty().append(table);
        $('#ucd-all').on('change', function () { $('.ucd-sel').prop('checked', this.checked); });
        $('#uniforma-price-apply').prop('disabled', !prows.some(function (r) { return r.state === 'ready'; }));
    }
    $('#uniforma-price-review').on('click', function () {
        priceBusy(true); pstatus.text('Revisando precios…');
        request('price_review', {mode: $('input[name=uniforma-iva]:checked').val()}).done(function (r) {
            priceBusy(false);
            if (!r.success) { pstatus.text(r.data.message); return; }
            prows = r.data.rows; renderPrices(); pstatus.text(r.data.message + ' Destildá lo que no quieras cargar.');
        }).fail(function (x) { priceBusy(false); pstatus.text(errorText(x)); });
    });
    $('input[name=uniforma-iva]').on('change', function () { $('#uniforma-price-apply').prop('disabled', true); pstatus.text('Cambiaste la columna: volvé a revisar.'); });
    $('#uniforma-price-apply').on('click', function () {
        const queue = $('.ucd-sel:checked').map(function () { return +this.value; }).get();
        if (!queue.length || !window.confirm('Se cargarán los precios de ' + queue.length + ' productos. ¿Continuar?')) return;
        priceBusy(true);
        let done = 0, errors = 0;
        (function next() {
            if (!queue.length) {
                priceBusy(false); $('#uniforma-price-apply').prop('disabled', true);
                pstatus.text('Terminado: ' + done + ' productos actualizados, ' + errors + ' con error. Descargá el registro y purgá LiteSpeed Cache.');
                return;
            }
            const i = queue.shift(), tr = $('#uniforma-price-table tr[data-i=' + i + ']');
            pstatus.text('Cargando precios… faltan ' + queue.length + '.');
            request('price_apply', {i: i}).done(function (r) {
                if (r.success) { done++; tr.find('.ucd-result').attr('class', 'ucd-result ucd-done').text(r.data.message); }
                else { errors++; tr.find('.ucd-result').attr('class', 'ucd-result ucd-error').text(r.data.message); }
            }).fail(function (x) { errors++; tr.find('.ucd-result').attr('class', 'ucd-result ucd-error').text(errorText(x)); })
              .always(function () { tr.find('.ucd-sel').remove(); window.setTimeout(next, 150); });
        })();
    });
    $('#uniforma-price-reset').on('click', function () {
        if (!window.confirm('¿Reiniciar la revisión de precios? Los precios ya cargados no cambian.')) return;
        request('price_reset').done(function (r) { prows = []; $('#uniforma-price-table').empty(); pstatus.text(r.data.message); });
    });

    /* ---------- Fotos ---------- */
    function busy(value) {
        running = value;
        $('#uniforma-review, #uniforma-reset, #uniforma-start, .uniforma-target').prop('disabled', value);
    }
    function failed(xhr) { busy(false); status.text(errorText(xhr)); }
    function show(data) {
        status.text(data.message + ' Productos: ' + data.completed + '/' + data.total + '. Fotos nuevas: ' + data.created + '; reutilizadas: ' + data.reused + '.');
        $('#uniforma-progress').val(data.percent);
    }
    function step() {
        if (!running) return;
        request('step').done(function (r) {
            if (!r.success) { busy(false); status.text(r.data.message); return; }
            show(r.data);
            if (r.data.done) { busy(false); $('#uniforma-start').text('Carga completada'); return; }
            window.setTimeout(step, 200);
        }).fail(failed);
    }
    $('#uniforma-review').on('click', function () {
        if (running) return;
        const selection = {};
        $('.uniforma-target').each(function () { selection[$(this).data('key')] = $(this).val() || 0; });
        busy(true); status.text('Revisando productos y colores…');
        request('review', {selection: JSON.stringify(selection)}).done(function (r) {
            busy(false);
            if (!r.success) { status.text(r.data.message); $('#uniforma-start').prop('disabled', true); return; }
            const box = $('#uniforma-review-results').empty();
            const table = $('<table class="widefat striped"><thead><tr><th>Producto</th><th>Destino</th><th>Fotos</th><th>Resultado</th></tr></thead></table>');
            const body = $('<tbody>').appendTo(table);
            r.data.rows.forEach(function (row) {
                const tr = $('<tr>').appendTo(body);
                [row.product, row.target, row.images, row.message].forEach(function (text) { $('<td>').text(text).appendTo(tr); });
            });
            box.append(table); status.text(r.data.message);
            $('#uniforma-start').prop('disabled', !r.data.ready);
        }).fail(function (xhr) { failed(xhr); $('#uniforma-start').prop('disabled', true); });
    });
    $('.uniforma-target').on('change', function () {
        $('#uniforma-start').prop('disabled', true);
        status.text('Cambiaste una coincidencia. Volvé a revisar antes de iniciar.');
    });
    $('#uniforma-start').on('click', function () {
        if (running) return;
        busy(true);
        request('start').done(function (r) {
            if (!r.success) { busy(false); status.text(r.data.message); return; }
            show(r.data);
            if (r.data.done) { busy(false); return; }
            step();
        }).fail(failed);
    });
    $('#uniforma-reset').on('click', function () {
        if (running || !window.confirm('¿Reiniciar el progreso? Los productos, fotos y respaldos ya guardados se conservan.')) return;
        busy(true);
        request('reset').done(function (r) {
            busy(false); status.text(r.data.message); $('#uniforma-start').prop('disabled', true).text('Iniciar / reanudar carga');
            $('#uniforma-progress').val(0); $('#uniforma-review-results').empty();
        }).fail(failed);
    });
})(jQuery);
