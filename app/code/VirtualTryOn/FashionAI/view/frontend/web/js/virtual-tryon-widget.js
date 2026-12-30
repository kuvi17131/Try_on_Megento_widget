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
            // 1. Standard Magento 2 / Luma / Hyvä color swatch selectors
            const nativeSelectors = [
                '.swatch-attribute.color .swatch-option.selected',
                '.swatch-attribute[data-attribute-code="color"] .swatch-option.selected',
                '[data-attribute-code="color"] [aria-checked="true"]',
                '[data-attribute-code="color"] input:checked'
            ];
            for (let i = 0; i < nativeSelectors.length; i++) {
                const $el = $(nativeSelectors[i]).first();
                if ($el.length) {
                    const c = ($el.attr('aria-label') || $el.attr('data-option-label') || $el.attr('option-label') || $el.attr('title') || '').trim();
                    if (c) return c;
                }
            }

            // 2. Optional Admin-configured custom theme selectors
            const customSelectors = Array.isArray(config.customSwatchSelectors) ? config.customSwatchSelectors : [];
            for (let i = 0; i < customSelectors.length; i++) {
                const sel = String(customSelectors[i] || '').trim();
                if (!sel) continue;
                try {
                    const $el = $(sel).first();
                    if ($el.length) {
                        const raw = ($el.attr('aria-label') || $el.attr('data-option-label') || $el.attr('title') || $el.text() || '').replace(/^[:\s-]+/, '').trim();
                        if (raw) return raw;
                    }
                } catch (e) {
                    // ignore invalid selector from config
                }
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


        let stageTimer = null;

        function setProgress(pct, label, activeStep) {
            const clamped = Math.max(0, Math.min(100, Math.round(pct)));
            $('#vto-progress-fill').css('width', clamped + '%');
            $('#vto-progress-pct').text(clamped + '%');
            $('.vto-progress-bar').attr('aria-valuenow', clamped);
            if (label) {
                $('#vto-progress-text').text(label);
            }
            $('.vto-progress-step').each(function () {
                const stepNum = Number($(this).data('step'));
                $(this).toggleClass('is-done', stepNum < activeStep)
                       .toggleClass('is-active', stepNum === activeStep);
            });
        }

        function stopStageTicker() {
            if (stageTimer) {
                clearInterval(stageTimer);
                stageTimer = null;
            }
        }

        function showSkeletons() {
            const $result = $('#vto-result-section');
            $result.prop('hidden', false).removeAttr('hidden');
            $('#vto-original-wrap').addClass('is-loading');
            $('#vto-generated-wrap').addClass('is-loading');
            $('#vto-limitation-note').prop('hidden', true);

            const origImg = document.getElementById('vto-original-img');
            if (origImg && state.views.FRONT) {
                const finishOrig = function () {
                    $('#vto-original-wrap').removeClass('is-loading');
                };
                origImg.onload = finishOrig;
                origImg.onerror = finishOrig;
                origImg.src = state.views.FRONT;
                if (origImg.complete && origImg.naturalWidth > 0) {
                    finishOrig();
                } else {
                    setTimeout(finishOrig, 1500);
                }
            } else {
                $('#vto-original-wrap').removeClass('is-loading');
            }

            // Smoothly bring progress bar and skeletons into view inside the modal
            const progEl = document.getElementById('vto-progress-wrap');
            if (progEl && typeof progEl.scrollIntoView === 'function') {
                setTimeout(function () {
                    progEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }, 80);
            }
        }

        function revealGeneratedImage(base64, note) {
            stopStageTicker();
            setProgress(100, 'Virtual Try-On ready!', 5);
            $('#vto-result-section').prop('hidden', false).removeAttr('hidden');
            $('#vto-original-wrap').removeClass('is-loading');

            const mime = String(base64).indexOf('iVBOR') === 0 ? 'image/png' : 'image/jpeg';
            const genImg = document.getElementById('vto-generated-img');
            const finishGen = function () {
                $('#vto-generated-wrap').removeClass('is-loading');
                setTimeout(function () {
                    $('#vto-progress-wrap').prop('hidden', true);
                }, 350);
            };

            if (genImg) {
                genImg.onload = finishGen;
                genImg.onerror = finishGen;
                genImg.src = 'data:' + mime + ';base64,' + base64;
                if (genImg.complete && genImg.naturalWidth > 0) {
                    finishGen();
                } else {
                    setTimeout(finishGen, 2000);
                }
            } else {
                finishGen();
            }

            if (note) {
                $('#vto-limitation-note').text(note).prop('hidden', false).removeAttr('hidden');
            }
        }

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
                                revealGeneratedImage(res.result_image_base64, res.multi_view_limitation_note);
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
            stopStageTicker();
            const selectedColor = detectSelectedColor();
            refreshProductBanner();

            const run = function () {
                showSkeletons();
                $('#vto-progress-wrap').prop('hidden', false);
                setProgress(22, 'Matching ' + (selectedColor || 'garment') + ' image...', 2);

                let simPct = 22;
                stageTimer = setInterval(function () {
                    if (simPct < 86) {
                        simPct += Math.floor(Math.random() * 7) + 4;
                        if (simPct > 86) simPct = 86;
                        const label = simPct < 55
                            ? 'Matching ' + (selectedColor || 'garment') + ' details...'
                            : 'Rendering Virtual Try-On...';
                        const step = simPct < 55 ? 2 : 3;
                        setProgress(simPct, label, step);
                    }
                }, 900);

                apiCall('/tryon', 'POST', {
                    productId: config.productId,
                    sessionToken: state.sessionToken,
                    modelCategory: $('#vto-model-category').val(),
                    selectedSize: $sizeSelect.val(),
                    selectedColor: selectedColor || null
                }).done(function (job) {
                    if (job && job.success && job.job_id) {
                        if (job.status === 'COMPLETED') {
                            setProgress(92, 'Finalizing result image...', 4);
                            apiCall('/jobs/' + encodeURIComponent(job.job_id) + '/result', 'GET').done(function (res) {
                                if (res && res.success && res.result_image_base64) {
                                    revealGeneratedImage(res.result_image_base64, res.multi_view_limitation_note);
                                } else {
                                    stopStageTicker();
                                    $('#vto-progress-wrap').prop('hidden', true);
                                    $('#vto-generated-wrap').removeClass('is-loading');
                                    showError((res && res.message) || 'Try-on result unavailable.');
                                }
                            }).fail(function () {
                                stopStageTicker();
                                $('#vto-progress-wrap').prop('hidden', true);
                                $('#vto-generated-wrap').removeClass('is-loading');
                                showError('Unable to load generated Try-On image.');
                            });
                        } else {
                            pollJob(job.job_id);
                        }
                    } else {
                        stopStageTicker();
                        $('#vto-progress-wrap').prop('hidden', true);
                        $('#vto-generated-wrap').removeClass('is-loading');
                        showError((job && job.message) || 'Unable to start virtual try-on.');
                    }
                }).fail(function () {
                    stopStageTicker();
                    $('#vto-progress-wrap').prop('hidden', true);
                    $('#vto-generated-wrap').removeClass('is-loading');
                    showError('Virtual try-on request failed.');
                });
            };

            if (!state.sessionToken) {
                $('#vto-progress-wrap').prop('hidden', false);
                setProgress(12, 'Uploading your Front View photo...', 1);
                uploadCustomerImages().done(function (res) {
                    if (res && res.success) {
                        run();
                    } else {
                        stopStageTicker();
                        $('#vto-progress-wrap').prop('hidden', true);
                    }
                }).fail(function () {
                    stopStageTicker();
                    $('#vto-progress-wrap').prop('hidden', true);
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
