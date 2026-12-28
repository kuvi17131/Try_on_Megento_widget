define(['jquery'], function ($) {
    'use strict';

    return function (config, element) {
        if (!config || !config.eligible) {
            return;
        }

        const state = {
            views: { FRONT: null, BACK: null, SIDE_1: null, SIDE_2: null },
            sessionToken: null,
            pollTimer: null
        };

        const $modal = $('#vto-modal');
        const $errorBox = $('#vto-error-box');
        const $sizeSelect = $('#vto-size-select');

        /**
         * Detect currently selected color from the PDP swatch UI (read-only DOM inspection).
         */
        function detectSelectedColor() {
            // 1. K-Cart active swatch button
            const $activeKc = $('.kc-color-swatches .kc-swatch-btn.is-selected').first();
            if ($activeKc.length) {
                const c = ($activeKc.attr('aria-label') || $activeKc.attr('title') || '').trim();
                if (c) return c;
            }
            // 2. K-Cart selected color label span
            const $kcLabel = $('.kc-selected-color-name').first();
            if ($kcLabel.length) {
                const c = $kcLabel.text().replace(/^[:\s-]+/, '').trim();
                if (c) return c;
            }
            // 3. Magento native swatch fallback
            const $native = $('.swatch-attribute.color .swatch-option.selected').first();
            if ($native.length) {
                const c = ($native.attr('aria-label') || $native.attr('data-option-label') || $native.attr('option-label') || '').trim();
                if (c) return c;
            }
            return '';
        }

        function refreshProductBanner() {
            $('#vto-product-name').text(config.productName + ' (' + config.sku + ')');
            const selectedColor = detectSelectedColor();
            const parts = [];
            if (config.classification) parts.push(config.classification);
            if (config.garmentCategory) parts.push(config.garmentCategory);
            if (selectedColor) parts.push('Color: ' + selectedColor);
            $('#vto-product-meta').text(parts.join(' · '));
        }

        refreshProductBanner();

        (config.availableSizes || ['XS', 'S', 'M', 'L', 'XL', 'XXL']).forEach(function (sz) {
            $sizeSelect.append($('<option>', { value: sz, text: sz }));
        });

        function showError(msg) {
            let $container = $('#vto-toast-container');
            if (!$container.length) {
                $container = $('<div id="vto-toast-container" class="vto-toast-container" aria-live="assertive"></div>').appendTo('body');
            }
            const $toast = $('<div class="vto-toast vto-toast-error" role="alert">')
                .append($('<div class="vto-toast-body">')
                    .append($('<strong class="vto-toast-title">').text('Try_on Notice'))
                    .append($('<p class="vto-toast-msg">').text(msg)))
                .append($('<button type="button" class="vto-toast-close" aria-label="Dismiss">&times;</button>').on('click', function () {
                    $toast.remove();
                }));

            $container.append($toast);
            setTimeout(function () {
                $toast.fadeOut(250, function () { $toast.remove(); });
            }, 6500);
        }

        function clearError() {
            $errorBox.text('').prop('hidden', true);
        }

        function apiCall(path, method, data) {
            return $.ajax({
                url: config.apiBase + path,
                type: method,
                contentType: 'application/json',
                data: data ? JSON.stringify(data) : undefined
            });
        }

        function loadRelatedRecommendations() {
            const selectedColor = detectSelectedColor();
            apiCall('/recommendations', 'POST', {
                modelCategory: $('#vto-model-category').val() || 'MALE',
                colorPreference: selectedColor || null,
                sizePreference: null,
                productCategory: config.garmentCategory || null,
                currentProductId: config.productId
            }).done(function (res) {
                const items = Array.isArray(res)
                    ? (Array.isArray(res[2]) ? res[2] : [])
                    : ((res && res.recommendations) || []);
                const $list = $('#vto-recs-list').empty();

                if (items.length === 0) {
                    $list.append($('<p class="vto-guide">').text('No related products found yet.'));
                } else {
                    items.forEach(function (item) {
                        const $card = $('<div class="vto-rec-card">');
                        if (item.image_url) {
                            $card.append(
                                $('<a>', { href: item.url, class: 'vto-rec-thumb-wrap' }).append(
                                    $('<img>', { src: item.image_url, alt: item.name, class: 'vto-rec-thumb', loading: 'lazy' })
                                )
                            );
                        }
                        const $info = $('<div class="vto-rec-info">');
                        $info.append($('<strong class="vto-rec-name">').text(item.name));
                        const priceTxt = (item.price !== undefined && item.price !== null) ? '$' + Number(item.price).toFixed(2) : '';
                        $info.append($('<div class="vto-rec-meta">').text([priceTxt, item.color].filter(Boolean).join(' · ')));
                        if (item.tryon_eligible) {
                            $info.append($('<span class="vto-rec-badge">').text('✦ Try_on Available'));
                        }
                        $info.append($('<a>', { href: item.url, class: 'vto-rec-link', text: 'View Product' }));
                        $card.append($info);
                        $list.append($card);
                    });
                }
                $('#vto-recs-section').prop('hidden', false);
            });
        }

        // Default model category selector based on product classification
        if (config.classification === 'FEMALE_EXCLUSIVE') {
            $('#vto-model-category').val('FEMALE');
        } else if (config.classification === 'KIDS_EXCLUSIVE') {
            $('#vto-model-category').val('KIDS');
        } else {
            $('#vto-model-category').val('MALE');
        }

        $('#vto-open-btn').on('click', function () {
            clearError();
            refreshProductBanner();
            $modal.addClass('is-open').attr('aria-hidden', 'false');
            loadRelatedRecommendations();
        });

        $('#vto-close-btn, .vto-modal-backdrop').on('click', function () {
            $modal.removeClass('is-open').attr('aria-hidden', 'true');
            if (state.pollTimer) {
                clearInterval(state.pollTimer);
            }
        });

        $('.vto-file-input').on('change', function (e) {
            clearError();
            const file = e.target.files[0];
            const viewKey = $(this).data('view');
            if (!file) {
                return;
            }
            if (file.size > config.maxImageSizeMb * 1024 * 1024) {
                showError('Image exceeds maximum allowed size of ' + config.maxImageSizeMb + ' MB.');
                return;
            }
            const reader = new FileReader();
            reader.onload = function (ev) {
                const dataUrl = ev.target.result;
                state.views[viewKey] = dataUrl;
                state.sessionToken = null;
                $('#vto-preview-' + viewKey).html($('<img>', { src: dataUrl, alt: viewKey }));
            };
            reader.readAsDataURL(file);
        });

        function uploadCustomerImages() {
            clearError();
            if (config.requireConsent && !$('#vto-consent-checkbox').is(':checked')) {
                showError('Please accept the privacy consent before uploading photographs.');
                return $.Deferred().reject().promise();
            }
            if (!state.views.FRONT) {
                showError('Please upload at least your Front View photograph.');
                return $.Deferred().reject().promise();
            }

            $('#vto-photo-status').text('Validating photographs...');
            return apiCall('/customer-images', 'POST', {
                consentAccepted: $('#vto-consent-checkbox').is(':checked'),
                modelCategory: $('#vto-model-category').val(),
                frontImageBase64: state.views.FRONT,
                backImageBase64: state.views.BACK || '',
                side1ImageBase64: state.views.SIDE_1 || '',
                side2ImageBase64: state.views.SIDE_2 || ''
            }).done(function (res) {
                if (res && res.success) {
                    state.sessionToken = res.session_token;
                    $('#vto-photo-status').text('Photograph ready for Virtual Try-On.');
                } else {
                    $('#vto-photo-status').text('');
                    showError((res && res.message) || 'Photograph validation failed.');
                }
            }).fail(function () {
                $('#vto-photo-status').text('');
                showError('Unable to validate photographs with server.');
            });
        }

        $('#vto-validate-photos-btn').on('click', uploadCustomerImages);

        $('#vto-recommend-size-btn').on('click', function () {
            clearError();
            apiCall('/size/recommend', 'POST', {
                productId: config.productId,
                chestCm: parseFloat($('#vto-chest').val()) || null,
                waistCm: parseFloat($('#vto-waist').val()) || null,
                heightCm: parseFloat($('#vto-height').val()) || null,
                weightKg: parseFloat($('#vto-weight').val()) || null
            }).done(function (res) {
                if (res && res.success) {
                    if ($sizeSelect.find('option[value="' + res.recommended_size + '"]').length) {
                        $sizeSelect.val(res.recommended_size);
                    }
                    const badge = res.is_estimate ? ' (Regular-Fit Estimate)' : ' (Size Chart Match)';
                    $('#vto-size-result')
                        .html($('<strong>').text('Recommended Size: ' + res.recommended_size + badge))
                        .append($('<div style="margin-top:4px;font-size:12px;">').text(res.reason))
                        .prop('hidden', false);
                } else {
                    showError((res && res.reason) || 'Unable to recommend size.');
                }
            }).fail(function () {
                showError('Size recommendation service unavailable.');
            });
        });

        function pollJob(jobId) {
            state.pollTimer = setInterval(function () {
                apiCall('/jobs/' + encodeURIComponent(jobId), 'GET').done(function (job) {
                    $('#vto-progress-fill').css('width', (job.progress_percent || 25) + '%');
                    $('#vto-progress-text').text('Status: ' + job.status + ' (' + (job.progress_percent || 0) + '%)');

                    if (job.status === 'COMPLETED') {
                        clearInterval(state.pollTimer);
                        apiCall('/jobs/' + encodeURIComponent(jobId) + '/result', 'GET').done(function (res) {
                            $('#vto-progress-wrap').prop('hidden', true);
                            if (res && res.success && res.result_image_base64) {
                                $('#vto-original-img').attr('src', state.views.FRONT);
                                const mime = String(res.result_image_base64).indexOf('iVBOR') === 0 ? 'image/png' : 'image/jpeg';
                                $('#vto-generated-img').attr('src', 'data:' + mime + ';base64,' + res.result_image_base64);
                                if (res.multi_view_limitation_note) {
                                    $('#vto-limitation-note').text(res.multi_view_limitation_note).prop('hidden', false);
                                }
                                $('#vto-result-section').prop('hidden', false);
                            } else {
                                showError((res && res.message) || 'Try-on result unavailable.');
                            }
                        });
                    } else if (job.status === 'FAILED') {
                        clearInterval(state.pollTimer);
                        $('#vto-progress-wrap').prop('hidden', true);
                        showError(job.message || 'Virtual try-on failed.');
                    }
                });
            }, 1500);
        }

        function startTryon() {
            clearError();
            const selectedColor = detectSelectedColor();
            refreshProductBanner();

            const run = function () {
                $('#vto-progress-wrap').prop('hidden', false);
                $('#vto-progress-fill').css('width', '20%');
                $('#vto-progress-text').text(
                    'Generating Virtual Try-On' + (selectedColor ? ' for ' + selectedColor : '') + '...'
                );
                apiCall('/tryon', 'POST', {
                    productId: config.productId,
                    sessionToken: state.sessionToken,
                    modelCategory: $('#vto-model-category').val(),
                    selectedSize: $sizeSelect.val(),
                    selectedColor: selectedColor || null
                }).done(function (job) {
                    if (job && job.success && job.job_id) {
                        if (job.status === 'COMPLETED') {
                            $('#vto-progress-fill').css('width', '100%');
                            $('#vto-progress-text').text('Loading generated image...');
                            apiCall('/jobs/' + encodeURIComponent(job.job_id) + '/result', 'GET').done(function (res) {
                                $('#vto-progress-wrap').prop('hidden', true);
                                if (res && res.success && res.result_image_base64) {
                                    $('#vto-original-img').attr('src', state.views.FRONT);
                                    const mime = String(res.result_image_base64).indexOf('iVBOR') === 0 ? 'image/png' : 'image/jpeg';
                                    $('#vto-generated-img').attr('src', 'data:' + mime + ';base64,' + res.result_image_base64);
                                    if (res.multi_view_limitation_note) {
                                        $('#vto-limitation-note').text(res.multi_view_limitation_note).prop('hidden', false);
                                    }
                                    $('#vto-result-section').prop('hidden', false);
                                } else {
                                    showError((res && res.message) || 'Try-on result unavailable.');
                                }
                            });
                        } else {
                            pollJob(job.job_id);
                        }
                    } else {
                        $('#vto-progress-wrap').prop('hidden', true);
                        showError((job && job.message) || 'Unable to start virtual try-on.');
                    }
                }).fail(function () {
                    $('#vto-progress-wrap').prop('hidden', true);
                    showError('Virtual try-on request failed.');
                });
            };

            if (!state.sessionToken) {
                uploadCustomerImages().done(function (res) {
                    if (res && res.success) {
                        run();
                    }
                });
            } else {
                run();
            }
        }

        $('#vto-start-tryon-btn, #vto-retry-btn').on('click', startTryon);
        $('#vto-get-recs-btn').on('click', loadRelatedRecommendations);

        // Accessibility: Escape to close + focus return to opener
        $(document).off('keydown.vtoPdp').on('keydown.vtoPdp', function (e) {
            if (e.key === 'Escape' && $modal.hasClass('is-open')) {
                $modal.removeClass('is-open').attr('aria-hidden', 'true');
                if (state.pollTimer) { clearInterval(state.pollTimer); }
                $('#vto-open-btn').trigger('focus');
            }
        });
        $('#vto-open-btn').off('click.vtoFocus').on('click.vtoFocus', function () {
            setTimeout(function () { $('#vto-close-btn').trigger('focus'); }, 60);
        });
        $('#vto-close-btn').off('click.vtoFocus').on('click.vtoFocus', function () {
            $('#vto-open-btn').trigger('focus');
        });
    };
});
