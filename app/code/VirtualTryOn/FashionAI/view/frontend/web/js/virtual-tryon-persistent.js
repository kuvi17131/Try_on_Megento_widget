define(['jquery'], function ($) {
    'use strict';

    return function (config) {
        if (!config || !config.enabled) {
            return;
        }
        const $drawer = $('#vto-global-drawer');
        let filtersLoaded = false;

        function parseFilters(res) {
            if (Array.isArray(res)) {
                return { colors: res[1] || [], sizes: res[2] || [], categories: res[3] || [] };
            }
            return { categories: (res && res.categories) || [], colors: (res && res.colors) || [], sizes: (res && res.sizes) || [] };
        }

        function loadDynamicFilters() {
            if (filtersLoaded) return;
            $.ajax({ url: config.apiBase + '/catalogue-filters', type: 'GET' })
                .done(function (res) {
                    const data = parseFilters(res);
                    filtersLoaded = true;
                    const $cat = $('#vto-global-category');
                    const $col = $('#vto-global-color');
                    const $sz  = $('#vto-global-size');
                    (data.categories || []).forEach(c => $cat.append($('<option>', { value: c, text: String(c).charAt(0).toUpperCase() + String(c).slice(1) })));
                    (data.colors || []).forEach(c => $col.append($('<option>', { value: c, text: c })));
                    (data.sizes || []).forEach(s => $sz.append($('<option>', { value: s, text: s })));
                });
        }

        $('#vto-floating-launcher').on('click', function () {
            const $productOpenBtn = $('#vto-open-btn');
            if (config.isProductPage && config.productEligible && $productOpenBtn.length) {
                $productOpenBtn.trigger('click');
                return;
            }
            loadDynamicFilters();
            $drawer.addClass('is-open').attr('aria-hidden', 'false');
        });

        $('#vto-global-close, #vto-global-drawer .vto-modal-backdrop').on('click', function () {
            $drawer.removeClass('is-open').attr('aria-hidden', 'true');
        });

        $('#vto-global-find-btn').on('click', function () {
            const $list = $('#vto-global-recs').html('<p style="padding:12px 0;color:#5f5952;">Searching store catalogue...</p>');
            $.ajax({
                url: config.apiBase + '/recommendations',
                type: 'POST',
                contentType: 'application/json',
                data: JSON.stringify({
                    modelCategory: $('#vto-global-model').val(),
                    productCategory: $('#vto-global-category').val() || null,
                    colorPreference: $('#vto-global-color').val() || null,
                    sizePreference: $('#vto-global-size').val() || null
                })
            }).done(function (res) {
                $list.empty();
                const items = Array.isArray(res) ? (Array.isArray(res[2]) ? res[2] : []) : ((res && res.recommendations) || []);
                if (!items.length) {
                    $list.html('<p style="padding:12px 0;color:#5f5952;">No compatible products found for these filters.</p>');
                    return;
                }
                items.forEach(function (item) {
                    const badge = item.tryon_eligible ? 'Try_on Ready' : 'Catalogue Item';
                    const $card = $('<div class="vto-rec-card tryon-rec-card">');
                    if (item.image_url) {
                        $card.append($('<img>', { src: item.image_url, alt: item.name, class: 'tryon-rec-thumb' }));
                    }
                    const $info = $('<div class="tryon-rec-info">')
                        .append($('<strong>').text(item.name))
                        .append($('<div class="tryon-rec-meta">').text('$' + Number(item.price || 0).toFixed(2) + ' · SKU: ' + item.sku))
                        .append($('<span>', { class: item.tryon_eligible ? 'tryon-rec-badge is-ready' : 'tryon-rec-badge', text: badge }));
                    if (item.color) {
                        $info.append($('<div class="tryon-rec-colors">').text('Colors: ' + item.color));
                    }
                    $info.append($('<a>', { href: item.url, class: 'tryon-rec-link', text: 'Open Product →' }));
                    $card.append($info);
                    $list.append($card);
                });
            }).fail(function () {
                $list.html('<p style="padding:12px 0;color:#b42318;">Unable to load recommendations right now.</p>');
            });
        });

        // Accessibility: Escape to close + focus return to launcher
        $(document).off('keydown.vtoGlobal').on('keydown.vtoGlobal', function (e) {
            if (e.key === 'Escape' && $drawer.hasClass('is-open')) {
                $drawer.removeClass('is-open').attr('aria-hidden', 'true');
                $('#vto-floating-launcher').trigger('focus');
            }
        });
        $('#vto-floating-launcher').off('click.vtoFocus').on('click.vtoFocus', function () {
            if ($drawer.hasClass('is-open')) {
                setTimeout(function () { $('#vto-global-close').trigger('focus'); }, 60);
            }
        });
        $('#vto-global-close').off('click.vtoFocus').on('click.vtoFocus', function () {
            $('#vto-floating-launcher').trigger('focus');
        });
    };
});
