/**
 * Client-Logik für die Domäne "Dog" (Hunde-Verwaltung, Welpen-Gewicht & KI-Futterplanung).
 * Strikt CSP-konform: ausschließlich Event Delegation, keine Inline-Handler,
 * alle dynamischen HTML-Ausgaben laufen über KaiHtml.escape().
 */
(function () {
    'use strict';

    const API_URL = 'api.php';
    const MAX_JOURNAL_PHOTOS = 5;
    // Einträge: { kind: 'existing', id: number, src: string } | { kind: 'new', base64: string, src: string }
    let journalPhotosState = [];
    let lightboxGallery = [];
    let lightboxIndex = 0;
    let pendingJournalAiSuggestion = null;
    let modalBackdropMouseDown = false;

    function showToast(message, isError = false) {
        const el = document.getElementById('dog-toast');
        if (!el) {
            return;
        }
        el.textContent = message;
        el.classList.remove('hidden', 'dog-toast--error', 'dog-toast--ok');
        el.classList.add(isError ? 'dog-toast--error' : 'dog-toast--ok');
        window.clearTimeout(el._hideTimer);
        el._hideTimer = window.setTimeout(() => {
            el.classList.add('hidden');
        }, 4000);
    }

    function openModal(id) {
        const modal = document.getElementById(id);
        if (modal) {
            modal.classList.remove('hidden');
        }
    }

    function closeAllModals() {
        document.querySelectorAll('.modal-overlay').forEach((m) => m.classList.add('hidden'));
    }

    /**
     * Skaliert Smartphone-Fotos clientseitig auf max. 1600px (JPEG), um schnelle Uploads
     * und optimale Lesbarkeit für Gemini / Steuermarke zu gewährleisten.
     */
    function readAndCompressImage(file, maxDimension = 1600) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onerror = () => reject(new Error('Datei konnte nicht gelesen werden.'));
            reader.onload = () => {
                const img = new Image();
                img.onerror = () => reject(new Error('Ungültige Bilddatei.'));
                img.onload = () => {
                    let { width, height } = img;
                    if (width > maxDimension || height > maxDimension) {
                        const ratio = Math.min(maxDimension / width, maxDimension / height);
                        width = Math.round(width * ratio);
                        height = Math.round(height * ratio);
                    }
                    const canvas = document.createElement('canvas');
                    canvas.width = width;
                    canvas.height = height;
                    const ctx = canvas.getContext('2d');
                    if (!ctx) {
                        reject(new Error('Canvas nicht verfügbar.'));
                        return;
                    }
                    ctx.drawImage(img, 0, 0, width, height);
                    const mimeType = file.type === 'image/png' ? 'image/png' : 'image/jpeg';
                    const dataUrl = canvas.toDataURL(mimeType, 0.86);
                    const base64 = dataUrl.split(',')[1] || '';
                    resolve({ mimeType, base64, dataUrl });
                };
                img.src = String(reader.result || '');
            };
            reader.readAsDataURL(file);
        });
    }

    // -------------------------------------------------------------------------
    // Gewichts-Diagramm (Chart.js)
    // -------------------------------------------------------------------------
    function initWeightChart() {
        const wrap = document.getElementById('dog-weight-chart-wrap');
        const canvas = document.getElementById('dog-weight-chart');
        if (!wrap || !canvas || typeof window.Chart === 'undefined') {
            return;
        }

        let points = [];
        try {
            points = JSON.parse(wrap.getAttribute('data-weights') || '[]');
        } catch (_) {
            return;
        }
        if (!Array.isArray(points) || points.length < 2) {
            return;
        }

        new window.Chart(canvas.getContext('2d'), {
            type: 'line',
            data: {
                labels: points.map((p) => p.date),
                datasets: [{
                    label: 'Gewicht (kg)',
                    data: points.map((p) => p.kg),
                    borderColor: '#3b82f6',
                    backgroundColor: 'rgba(59, 130, 246, 0.18)',
                    borderWidth: 2.5,
                    pointRadius: 4,
                    pointBackgroundColor: '#60a5fa',
                    tension: 0.25,
                    fill: true,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            title: (items) => {
                                const idx = items[0]?.dataIndex ?? 0;
                                return points[idx]?.fullDate || '';
                            },
                            label: (item) => `${Number(item.raw).toFixed(2).replace('.', ',')} kg`,
                        },
                    },
                },
                scales: {
                    x: {
                        ticks: { color: '#94a3b8' },
                        grid: { color: 'rgba(148, 163, 184, 0.12)' },
                    },
                    y: {
                        ticks: {
                            color: '#94a3b8',
                            callback: (val) => `${val} kg`,
                        },
                        grid: { color: 'rgba(148, 163, 184, 0.12)' },
                    },
                },
            },
        });
    }

    // -------------------------------------------------------------------------
    // Dynamische Aktualisierung der Fütterungs-Karte
    // -------------------------------------------------------------------------
    function renderFeedingPlan(plan) {
        const box = document.getElementById('feeding-result-box');
        if (!box || !plan) {
            return;
        }

        if (plan.has_recommendation) {
            const maxSpan = plan.daily_max_grams
                ? ` &bull; Tabellenspanne: ${KaiHtml.escape(plan.daily_grams)}–${KaiHtml.escape(plan.daily_max_grams)} g`
                : '';
            const warnClass = plan.match_quality === 'fallback' ? ' dog-hint--warn' : '';
            box.innerHTML = `
                <div class="dog-portion-main">
                    <span class="dog-portion-number">${KaiHtml.escape(plan.grams_per_meal)} g</span>
                    <span class="dog-portion-unit">pro Mahlzeit</span>
                </div>
                <div class="dog-portion-sub">
                    <strong>${KaiHtml.escape(plan.daily_grams)} g / Tag</strong>
                    (bei ${KaiHtml.escape(plan.meals_per_day)}× täglich)${maxSpan}
                </div>
                <div class="dog-portion-hint${warnClass}">
                    ${KaiHtml.escape(plan.reason || '')}
                </div>
            `;
        } else {
            box.innerHTML = `
                <div class="dog-portion-empty">
                    <strong>Noch keine Fütterungsempfehlung berechenbar</strong>
                    <p class="text-muted">${KaiHtml.escape(plan.reason || 'Bitte aktives Futter und Gewicht prüfen.')}</p>
                </div>
            `;
        }
    }

    async function syncFeedingSettings(mealsPerDay, activeFoodId) {
        const res = await KaiHttp.postJson(API_URL, {
            action: 'update_feeding_settings',
            meals_per_day: mealsPerDay,
            active_food_id: activeFoodId || null,
        });
        if (!res.success) {
            showToast(res.message || 'Fehler beim Aktualisieren.', true);
            return;
        }
        renderFeedingPlan(res.feeding_plan);
        showToast('Portionsberechnung aktualisiert.');
    }

    // -------------------------------------------------------------------------
    // Futter- & Rationstabellen-Editor (inkl. KI-Vorschau)
    // -------------------------------------------------------------------------
    function buildRationRowHtml(row = {}) {
        const val = (v) => (v !== null && v !== undefined && v !== '' ? KaiHtml.escape(v) : '');
        return `
            <tr class="js-ration-row">
                <td data-label="Alter von"><input type="number" step="0.5" min="0" class="form-control form-control-sm js-r-min-age" value="${val(row.min_age_months)}" placeholder="0"></td>
                <td data-label="Alter bis"><input type="number" step="0.5" min="0" class="form-control form-control-sm js-r-max-age" value="${val(row.max_age_months)}" placeholder="4"></td>
                <td data-label="Gewicht von"><input type="number" step="0.1" min="0" class="form-control form-control-sm js-r-min-w" value="${val(row.min_weight_kg)}" placeholder="2"></td>
                <td data-label="Gewicht bis"><input type="number" step="0.1" min="0" class="form-control form-control-sm js-r-max-w" value="${val(row.max_weight_kg)}" placeholder="5"></td>
                <td data-label="Min g/Tag"><input type="number" step="1" min="1" class="form-control form-control-sm js-r-min-g" value="${val(row.min_grams_per_day)}" required placeholder="120"></td>
                <td data-label="Max g/Tag"><input type="number" step="1" min="1" class="form-control form-control-sm js-r-max-g" value="${val(row.max_grams_per_day)}" placeholder="150"></td>
                <td data-label=""><button type="button" class="btn btn-sm btn-outline js-remove-ration-row" title="Zeile entfernen">✕</button></td>
            </tr>
        `;
    }

    function populateFoodModal(food = null) {
        const form = document.getElementById('dog-food-form');
        const tbody = document.getElementById('food-rations-tbody');
        const statusEl = document.getElementById('food-ai-status');
        if (!form || !tbody) {
            return;
        }
        form.reset();
        if (statusEl) {
            statusEl.classList.add('hidden');
            statusEl.textContent = '';
        }

        document.getElementById('food-id').value = food?.id ? String(food.id) : '';
        document.getElementById('food-manufacturer').value = food?.manufacturer || '';
        document.getElementById('food-name').value = food?.name || '';
        document.getElementById('food-type').value = food?.food_type || 'dry';
        document.getElementById('food-stage').value = food?.life_stage || 'puppy';
        document.getElementById('food-pkg').value = food?.package_weight_g || '';

        const rations = Array.isArray(food?.rations) ? food.rations : [];
        const detectedBasis = food?.weight_basis || (rations[0]?.weight_basis) || 'current';
        document.getElementById('food-weight-basis').value = detectedBasis;

        if (rations.length > 0) {
            tbody.innerHTML = rations.map((r) => buildRationRowHtml(r)).join('');
        } else {
            tbody.innerHTML = buildRationRowHtml({});
        }
    }

    function collectRationsFromEditor() {
        const basis = document.getElementById('food-weight-basis')?.value || 'current';
        const rows = [];
        document.querySelectorAll('#food-rations-tbody .js-ration-row').forEach((tr) => {
            const minG = tr.querySelector('.js-r-min-g')?.value?.trim();
            if (!minG) {
                return;
            }
            rows.push({
                min_age_months: tr.querySelector('.js-r-min-age')?.value?.trim() || null,
                max_age_months: tr.querySelector('.js-r-max-age')?.value?.trim() || null,
                min_weight_kg: tr.querySelector('.js-r-min-w')?.value?.trim() || null,
                max_weight_kg: tr.querySelector('.js-r-max-w')?.value?.trim() || null,
                weight_basis: basis,
                min_grams_per_day: parseInt(minG, 10),
                max_grams_per_day: tr.querySelector('.js-r-max-g')?.value?.trim()
                    ? parseInt(tr.querySelector('.js-r-max-g').value.trim(), 10)
                    : null,
            });
        });
        return rows;
    }

    // -------------------------------------------------------------------------
    // Event Delegation (Click & Backdrop-Schutz)
    // -------------------------------------------------------------------------
    document.addEventListener('mousedown', (e) => {
        modalBackdropMouseDown = e.target instanceof Element && e.target.classList.contains('modal-overlay');
    });

    document.addEventListener('click', async (e) => {
        const target = e.target;
        if (!(target instanceof Element)) {
            return;
        }

        // Modal schließen (bei Backdrop nur, wenn auch mousedown auf dem Backdrop war)
        if (target.closest('.js-close-modal') || (target.classList.contains('modal-overlay') && modalBackdropMouseDown)) {
            modalBackdropMouseDown = false;
            closeAllModals();
            return;
        }
        modalBackdropMouseDown = false;

        // Tab-Wechsel
        const tabBtn = target.closest('.js-tab-btn');
        if (tabBtn) {
            const tabName = tabBtn.getAttribute('data-tab');
            if (tabName) {
                document.querySelectorAll('.dog-tab-btn').forEach((b) => {
                    b.classList.toggle('is-active', b.getAttribute('data-tab') === tabName);
                });
                document.querySelectorAll('.dog-tab-panel').forEach((p) => {
                    p.classList.toggle('is-active', p.getAttribute('data-tab-panel') === tabName);
                });
                if (tabBtn.classList.contains('js-scroll-to-tabs')) {
                    document.querySelector('.dog-tabs')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            }
            return;
        }

        // Kopieren (Chipnummer)
        const copyBtn = target.closest('.js-copy-text');
        if (copyBtn) {
            const text = copyBtn.getAttribute('data-copy') || '';
            if (text && navigator.clipboard) {
                try {
                    await navigator.clipboard.writeText(text);
                    showToast('In die Zwischenablage kopiert.');
                } catch (_) {
                    showToast('Kopieren fehlgeschlagen.', true);
                }
            }
            return;
        }

        // Profil-Modal öffnen
        if (target.closest('.js-open-profile-modal')) {
            openModal('dog-profile-modal');
            return;
        }

        // Steuermarke-Modal öffnen
        if (target.closest('.js-open-tax-tag-modal')) {
            openModal('dog-tax-tag-modal');
            return;
        }

        // Steuermarken-Bild löschen
        if (target.closest('.js-delete-tax-tag')) {
            if (!window.confirm('Steuermarken-Bild wirklich entfernen?')) {
                return;
            }
            const res = await KaiHttp.postJson(API_URL, { action: 'delete_tax_tag' });
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Fehler beim Entfernen.', true);
            }
            return;
        }

        // Mahlzeiten pro Tag umschalten
        const mealsBtn = target.closest('.js-meals-btn');
        if (mealsBtn && !mealsBtn.hasAttribute('disabled')) {
            const meals = parseInt(mealsBtn.getAttribute('data-meals') || '4', 10);
            document.querySelectorAll('.js-meals-btn').forEach((b) => {
                const isSelected = b === mealsBtn;
                b.classList.toggle('btn-primary', isSelected);
                b.classList.toggle('btn-outline', !isSelected);
            });
            const foodSelect = document.getElementById('feeding-active-food');
            await syncFeedingSettings(meals, foodSelect ? foodSelect.value : null);
            return;
        }

        // Futter-Modal öffnen (manuell oder KI-Scan)
        if (target.closest('.js-open-food-modal') || target.closest('.js-open-ai-food-modal')) {
            populateFoodModal(null);
            openModal('dog-food-modal');
            return;
        }

        // Futter bearbeiten
        const editFoodBtn = target.closest('.js-edit-food');
        if (editFoodBtn) {
            try {
                const foodData = JSON.parse(editFoodBtn.getAttribute('data-food') || '{}');
                populateFoodModal(foodData);
                openModal('dog-food-modal');
            } catch (_) {
                showToast('Futterdaten konnten nicht geladen werden.', true);
            }
            return;
        }

        // Futter löschen
        const delFoodBtn = target.closest('.js-delete-food');
        if (delFoodBtn) {
            if (!window.confirm('Futtersorte inkl. Rationstabelle wirklich löschen?')) {
                return;
            }
            const foodId = parseInt(delFoodBtn.getAttribute('data-food-id') || '0', 10);
            const res = await KaiHttp.postJson(API_URL, { action: 'delete_food', food_id: foodId });
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Löschen fehlgeschlagen.', true);
            }
            return;
        }

        // Rationszeile hinzufügen / entfernen
        if (target.closest('.js-add-ration-row')) {
            const tbody = document.getElementById('food-rations-tbody');
            if (tbody) {
                tbody.insertAdjacentHTML('beforeend', buildRationRowHtml({}));
            }
            return;
        }
        const removeRowBtn = target.closest('.js-remove-ration-row');
        if (removeRowBtn) {
            removeRowBtn.closest('tr')?.remove();
            return;
        }

        // Gewicht löschen
        const delWeightBtn = target.closest('.js-delete-weight');
        if (delWeightBtn) {
            if (!window.confirm('Gewichtseintrag wirklich löschen?')) {
                return;
            }
            const weightId = parseInt(delWeightBtn.getAttribute('data-weight-id') || '0', 10);
            const res = await KaiHttp.postJson(API_URL, { action: 'delete_weight', weight_id: weightId });
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Löschen fehlgeschlagen.', true);
            }
            return;
        }

        // Gesundheitseintrag neu / bearbeiten / löschen
        if (target.closest('.js-open-health-modal')) {
            const form = document.getElementById('dog-health-form');
            if (form) {
                form.reset();
                document.getElementById('health-id').value = '';
                document.getElementById('health-date').value = new Date().toISOString().slice(0, 10);
            }
            openModal('dog-health-modal');
            return;
        }

        const editHealthBtn = target.closest('.js-edit-health');
        if (editHealthBtn) {
            try {
                const ev = JSON.parse(editHealthBtn.getAttribute('data-event') || '{}');
                document.getElementById('health-id').value = ev.id || '';
                document.getElementById('health-type').value = ev.event_type || 'vaccination';
                document.getElementById('health-title').value = ev.title || '';
                document.getElementById('health-product').value = ev.product_name || '';
                document.getElementById('health-method').value = ev.application_method || '';
                document.getElementById('health-batch').value = ev.batch_number || '';
                document.getElementById('health-date').value = ev.administered_at || '';
                document.getElementById('health-interval').value = ev.interval_days || '';
                document.getElementById('health-next-due').value = ev.next_due_at || '';
                document.getElementById('health-notes').value = ev.notes || '';
                openModal('dog-health-modal');
            } catch (_) {
                showToast('Eintrag konnte nicht geladen werden.', true);
            }
            return;
        }

        const delHealthBtn = target.closest('.js-delete-health');
        if (delHealthBtn) {
            if (!window.confirm('Gesundheitseintrag wirklich löschen?')) {
                return;
            }
            const eventId = parseInt(delHealthBtn.getAttribute('data-event-id') || '0', 10);
            const res = await KaiHttp.postJson(API_URL, { action: 'delete_health_event', event_id: eventId });
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Löschen fehlgeschlagen.', true);
            }
            return;
        }

        // Intervall-Preset im Gesundheits-Modal
        const presetBtn = target.closest('.js-interval-preset');
        if (presetBtn) {
            const days = parseInt(presetBtn.getAttribute('data-days') || '0', 10);
            const intervalInput = document.getElementById('health-interval');
            const dateInput = document.getElementById('health-date');
            const dueInput = document.getElementById('health-next-due');
            if (intervalInput && days > 0) {
                intervalInput.value = String(days);
                if (dateInput?.value && dueInput) {
                    const base = new Date(dateInput.value + 'T00:00:00');
                    base.setDate(base.getDate() + days);
                    dueInput.value = base.toISOString().slice(0, 10);
                }
            }
            return;
        }

        // Versicherung neu / bearbeiten / löschen
        const openInsBtn = target.closest('.js-open-insurance-modal');
        if (openInsBtn) {
            const form = document.getElementById('dog-insurance-form');
            if (form) {
                form.reset();
                document.getElementById('ins-id').value = '';
                document.getElementById('ins-status').value = 'active';
                const defaultType = openInsBtn.getAttribute('data-default-type');
                if (defaultType) {
                    document.getElementById('ins-type').value = defaultType;
                }
                updateInsuranceContractPreview();
            }
            openModal('dog-insurance-modal');
            return;
        }

        const editInsBtn = target.closest('.js-edit-insurance');
        if (editInsBtn) {
            try {
                const ins = JSON.parse(editInsBtn.getAttribute('data-insurance') || '{}');
                document.getElementById('ins-id').value = ins.id || '';
                document.getElementById('ins-type').value = ins.insurance_type || 'liability';
                document.getElementById('ins-status').value = ins.status || 'active';
                document.getElementById('ins-provider').value = ins.provider || '';
                document.getElementById('ins-tariff').value = ins.tariff_name || '';
                document.getElementById('ins-policy').value = ins.policy_number || '';
                document.getElementById('ins-start-date').value = ins.start_date || '';
                document.getElementById('ins-end-date').value = ins.end_date || '';
                document.getElementById('ins-monthly-premium').value = ins.monthly_premium ?? '';
                document.getElementById('ins-coverage').value = ins.coverage_amount || '';
                document.getElementById('ins-deductible').value = ins.deductible || '';
                document.getElementById('ins-hotline').value = ins.emergency_hotline || '';
                document.getElementById('ins-bank-contract').value = ins.bank_contract_id || '';
                document.getElementById('ins-notes').value = ins.notes || '';
                updateInsuranceContractPreview();
                openModal('dog-insurance-modal');
            } catch (_) {
                showToast('Versicherungsdaten konnten nicht geladen werden.', true);
            }
            return;
        }

        const delInsBtn = target.closest('.js-delete-insurance');
        if (delInsBtn) {
            if (!window.confirm('Versicherungspolice wirklich löschen?')) {
                return;
            }
            const insId = parseInt(delInsBtn.getAttribute('data-insurance-id') || '0', 10);
            const res = await KaiHttp.postJson(API_URL, { action: 'delete_insurance', insurance_id: insId });
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Löschen fehlgeschlagen.', true);
            }
            return;
        }

        // Tagebuch: Neu / Bearbeiten / Löschen / Foto-Vorschau
        if (target.closest('.js-open-journal-modal')) {
            const form = document.getElementById('dog-journal-form');
            if (form) {
                form.reset();
                document.getElementById('journal-id').value = '';
                document.getElementById('journal-date').value = new Date().toISOString().slice(0, 10);
            }
            journalPhotosState = [];
            renderJournalPhotoPreviews();
            resetJournalAiSuggestion();
            openModal('dog-journal-modal');
            return;
        }

        const editJournalBtn = target.closest('.js-edit-journal');
        if (editJournalBtn) {
            try {
                const entry = JSON.parse(editJournalBtn.getAttribute('data-entry') || '{}');
                document.getElementById('journal-id').value = entry.id || '';
                document.getElementById('journal-date').value = entry.entry_date || '';
                document.getElementById('journal-mood').value = entry.mood || 'happy';
                document.getElementById('journal-title').value = entry.title || '';
                document.getElementById('journal-content').value = entry.content || '';
                const photos = Array.isArray(entry.photos) ? entry.photos : [];
                journalPhotosState = photos.map((p) => ({
                    kind: 'existing',
                    id: Number(p.id || 0),
                    src: p.id
                        ? `media.php?type=journal&photo_id=${encodeURIComponent(String(p.id))}`
                        : `media.php?type=journal&id=${encodeURIComponent(String(entry.id))}`,
                }));
                renderJournalPhotoPreviews();
                resetJournalAiSuggestion();
                openModal('dog-journal-modal');
            } catch (_) {
                showToast('Tagebuch-Eintrag konnte nicht geladen werden.', true);
            }
            return;
        }

        // KI-Schreibhilfe für Tagebuch
        const polishBtn = target.closest('.js-polish-journal-text');
        if (polishBtn) {
            const contentEl = document.getElementById('journal-content');
            const titleEl = document.getElementById('journal-title');
            const dateEl = document.getElementById('journal-date');
            const moodEl = document.getElementById('journal-mood');
            const statusEl = document.getElementById('journal-ai-status');
            const boxEl = document.getElementById('journal-ai-suggestion-box');
            const rawContent = contentEl ? contentEl.value.trim() : '';

            if (!rawContent) {
                showToast('Bitte gib zuerst Stichpunkte oder einen Text ein.', true);
                contentEl?.focus();
                return;
            }

            if (statusEl) {
                statusEl.classList.remove('hidden', 'dog-ai-status--error');
                statusEl.textContent = '⏳ KI formuliert deinen Text…';
            }
            boxEl?.classList.add('hidden');
            polishBtn.setAttribute('disabled', 'disabled');

            try {
                const res = await KaiHttp.postJson(API_URL, {
                    action: 'polish_journal_text',
                    content: rawContent,
                    title: titleEl ? titleEl.value.trim() : '',
                    entry_date: dateEl ? dateEl.value : '',
                    mood: moodEl ? moodEl.value : 'happy',
                });

                if (!res.success || !res.suggestion) {
                    if (statusEl) {
                        statusEl.classList.add('dog-ai-status--error');
                        statusEl.textContent = res.message || 'Vorschlag konnte nicht erstellt werden.';
                    }
                    return;
                }

                pendingJournalAiSuggestion = res.suggestion;
                statusEl?.classList.add('hidden');

                const titleWrap = document.getElementById('journal-ai-title-wrap');
                const titleText = document.getElementById('journal-ai-title-text');
                const contentText = document.getElementById('journal-ai-content-text');
                if (contentText) {
                    contentText.textContent = res.suggestion.content || '';
                }
                if (titleWrap && titleText) {
                    if (res.suggestion.title) {
                        titleText.textContent = res.suggestion.title;
                        titleWrap.classList.remove('hidden');
                    } else {
                        titleWrap.classList.add('hidden');
                    }
                }
                boxEl?.classList.remove('hidden');
            } finally {
                polishBtn.removeAttribute('disabled');
            }
            return;
        }

        if (target.closest('.js-apply-journal-ai')) {
            if (pendingJournalAiSuggestion) {
                const contentEl = document.getElementById('journal-content');
                const titleEl = document.getElementById('journal-title');
                if (contentEl && pendingJournalAiSuggestion.content) {
                    contentEl.value = pendingJournalAiSuggestion.content;
                }
                if (titleEl && pendingJournalAiSuggestion.title && !titleEl.value.trim()) {
                    titleEl.value = pendingJournalAiSuggestion.title;
                }
                contentEl?.focus();
            }
            resetJournalAiSuggestion();
            return;
        }

        if (target.closest('.js-dismiss-journal-ai')) {
            resetJournalAiSuggestion();
            return;
        }

        const delJournalBtn = target.closest('.js-delete-journal');
        if (delJournalBtn) {
            if (!window.confirm('Tagebuch-Eintrag (inkl. Foto) wirklich endgültig löschen?')) {
                return;
            }
            const entryId = parseInt(delJournalBtn.getAttribute('data-entry-id') || '0', 10);
            const res = await KaiHttp.postJson(API_URL, { action: 'delete_journal_entry', entry_id: entryId });
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Löschen fehlgeschlagen.', true);
            }
            return;
        }

        const removeJournalPhotoItem = target.closest('.js-remove-journal-photo-item');
        if (removeJournalPhotoItem) {
            const idx = parseInt(removeJournalPhotoItem.getAttribute('data-photo-idx') || '-1', 10);
            if (idx >= 0 && idx < journalPhotosState.length) {
                journalPhotosState.splice(idx, 1);
                renderJournalPhotoPreviews();
            }
            return;
        }

        const photoBtn = target.closest('.js-open-journal-photo');
        if (photoBtn) {
            const fallbackUrl = photoBtn.getAttribute('data-photo-url') || '';
            const title = photoBtn.getAttribute('data-photo-title') || 'Tagebuch-Foto';
            let gallery = [];
            try {
                gallery = JSON.parse(photoBtn.getAttribute('data-photo-gallery') || '[]');
            } catch (_) {
                gallery = [];
            }
            if (!Array.isArray(gallery) || gallery.length === 0) {
                gallery = fallbackUrl ? [fallbackUrl] : [];
            }
            lightboxGallery = gallery;
            lightboxIndex = Math.max(0, Math.min(gallery.length - 1, parseInt(photoBtn.getAttribute('data-photo-index') || '0', 10)));

            const titleEl = document.getElementById('journal-lightbox-title');
            if (titleEl) {
                titleEl.textContent = title;
            }
            renderLightboxSlide();
            openModal('dog-journal-lightbox');
            return;
        }

        if (target.closest('.js-lightbox-prev')) {
            if (lightboxGallery.length > 1) {
                lightboxIndex = (lightboxIndex - 1 + lightboxGallery.length) % lightboxGallery.length;
                renderLightboxSlide();
            }
            return;
        }

        if (target.closest('.js-lightbox-next')) {
            if (lightboxGallery.length > 1) {
                lightboxIndex = (lightboxIndex + 1) % lightboxGallery.length;
                renderLightboxSlide();
            }
        }
    });

    function resetJournalAiSuggestion() {
        pendingJournalAiSuggestion = null;
        document.getElementById('journal-ai-suggestion-box')?.classList.add('hidden');
        const statusEl = document.getElementById('journal-ai-status');
        if (statusEl) {
            statusEl.classList.add('hidden');
            statusEl.classList.remove('dog-ai-status--error');
            statusEl.textContent = '';
        }
    }

    function renderJournalPhotoPreviews() {
        const grid = document.getElementById('journal-photo-preview-grid');
        const counter = document.getElementById('journal-photo-counter');
        if (counter) {
            counter.textContent = `${journalPhotosState.length} / ${MAX_JOURNAL_PHOTOS} Fotos`;
        }
        if (!grid) {
            return;
        }
        if (journalPhotosState.length === 0) {
            grid.innerHTML = '';
            grid.classList.add('hidden');
            return;
        }
        grid.classList.remove('hidden');
        grid.innerHTML = journalPhotosState.map((item, idx) => `
            <div class="dog-journal-preview-item">
                <img src="${KaiHtml.escape(item.src)}" alt="Foto ${idx + 1}">
                <button type="button"
                        class="dog-journal-preview-remove js-remove-journal-photo-item"
                        data-photo-idx="${idx}"
                        data-read-interactive="1"
                        title="Foto entfernen"
                        aria-label="Foto entfernen">&times;</button>
            </div>
        `).join('');
    }

    function renderLightboxSlide() {
        const img = document.getElementById('journal-lightbox-img');
        const nav = document.getElementById('journal-lightbox-nav');
        const counter = document.getElementById('journal-lightbox-counter');
        if (img instanceof HTMLImageElement && lightboxGallery[lightboxIndex]) {
            img.src = lightboxGallery[lightboxIndex];
        }
        if (nav && counter) {
            if (lightboxGallery.length > 1) {
                nav.classList.remove('hidden');
                counter.textContent = `${lightboxIndex + 1} / ${lightboxGallery.length}`;
            } else {
                nav.classList.add('hidden');
                counter.textContent = '';
            }
        }
    }

    function updateInsuranceContractPreview() {
        const select = document.getElementById('ins-bank-contract');
        const preview = document.getElementById('ins-contract-preview');
        if (!select || !preview) {
            return;
        }
        const opt = select.options[select.selectedIndex];
        if (!opt || !select.value) {
            preview.classList.add('hidden');
            preview.innerHTML = '';
            return;
        }
        const provider = opt.getAttribute('data-provider') || '';
        const amount = opt.getAttribute('data-amount') || '';
        const frequency = opt.getAttribute('data-frequency') || '';
        const start = opt.getAttribute('data-start') || '';
        const end = opt.getAttribute('data-end') || '';
        const status = opt.getAttribute('data-status') || '';

        const parts = [];
        if (provider) {
            parts.push(`Anbieter: <strong>${KaiHtml.escape(provider)}</strong>`);
        }
        if (amount) {
            parts.push(`Beitrag: <strong>${KaiHtml.escape(amount)} € / ${KaiHtml.escape(frequency)}</strong>`);
        }
        if (start || end) {
            parts.push(`Laufzeit: <strong>${KaiHtml.escape(start || '—')} bis ${KaiHtml.escape(end || 'unbefristet')}</strong>`);
        }
        if (status) {
            parts.push(`Vertragsstatus: <strong>${KaiHtml.escape(status)}</strong>`);
        }

        preview.innerHTML = `🏦 Vom Bank-Vertrag übernommen (keine Doppelpflege nötig): ${parts.join(' · ')}`;
        preview.classList.remove('hidden');
    }

    // -------------------------------------------------------------------------
    // Event Delegation (Change: Futterwechsel & Datei-Uploads)
    // -------------------------------------------------------------------------
    document.addEventListener('change', async (e) => {
        const target = e.target;
        if (!(target instanceof HTMLElement)) {
            return;
        }

        if (target.id === 'ins-bank-contract') {
            updateInsuranceContractPreview();
            return;
        }

        // Tagebuch-Fotos auswählen (bis zu 5) & clientseitig auf max. 1280 px skalieren
        if (target.id === 'journal-photo-input' && target instanceof HTMLInputElement && target.files?.length) {
            const files = Array.from(target.files);
            const remaining = MAX_JOURNAL_PHOTOS - journalPhotosState.length;
            if (remaining <= 0) {
                showToast(`Es sind maximal ${MAX_JOURNAL_PHOTOS} Fotos pro Eintrag möglich.`, true);
                target.value = '';
                return;
            }

            if (files.length > remaining) {
                showToast(`Nur ${remaining} weitere(s) Foto(s) übernommen (Limit: ${MAX_JOURNAL_PHOTOS}).`, true);
            }

            try {
                for (const file of files.slice(0, remaining)) {
                    const imgData = await readAndCompressImage(file, 1280);
                    journalPhotosState.push({
                        kind: 'new',
                        base64: imgData.base64,
                        src: imgData.dataUrl,
                    });
                }
                renderJournalPhotoPreviews();
            } catch (err) {
                showToast(err.message || 'Foto konnte nicht verarbeitet werden.', true);
            } finally {
                target.value = '';
            }
            return;
        }

        // Aktives Futter gewechselt
        if (target.id === 'feeding-active-food') {
            const activeBtn = document.querySelector('.js-meals-btn.btn-primary');
            const meals = parseInt(activeBtn?.getAttribute('data-meals') || '4', 10);
            await syncFeedingSettings(meals, target.value);
            return;
        }

        // Steuermarke Bild-Upload
        if (target.id === 'tax-tag-file-input' && target instanceof HTMLInputElement && target.files?.[0]) {
            try {
                showToast('Lade Steuermarke hoch…');
                const imgData = await readAndCompressImage(target.files[0], 1600);
                const res = await KaiHttp.postJson(API_URL, {
                    action: 'upload_tax_tag',
                    base64_data: imgData.base64,
                });
                if (res.success) {
                    window.location.reload();
                } else {
                    showToast(res.message || 'Upload fehlgeschlagen.', true);
                }
            } catch (err) {
                showToast(err.message || 'Bildverarbeitung fehlgeschlagen.', true);
            }
            return;
        }

        // KI-Futtertabelle Foto-Scan
        if (target.id === 'food-label-file-input' && target instanceof HTMLInputElement && target.files?.[0]) {
            const statusEl = document.getElementById('food-ai-status');
            if (statusEl) {
                statusEl.classList.remove('hidden', 'dog-ai-status--error');
                statusEl.textContent = '⏳ Foto wird analysiert (Gemini KI)… bitte kurz warten.';
            }
            try {
                const imgData = await readAndCompressImage(target.files[0], 1800);
                const res = await KaiHttp.postJson(API_URL, {
                    action: 'parse_food_label',
                    mime_type: imgData.mimeType,
                    base64_data: imgData.base64,
                });

                if (!res.success || !res.parsed) {
                    if (statusEl) {
                        statusEl.classList.add('dog-ai-status--error');
                        statusEl.textContent = res.message || 'Tabelle konnte nicht erkannt werden.';
                    }
                    return;
                }

                const parsed = res.parsed;
                if (parsed.manufacturer && !document.getElementById('food-manufacturer').value) {
                    document.getElementById('food-manufacturer').value = parsed.manufacturer;
                }
                if (parsed.name && !document.getElementById('food-name').value) {
                    document.getElementById('food-name').value = parsed.name;
                }
                if (parsed.food_type) {
                    document.getElementById('food-type').value = parsed.food_type;
                }
                if (parsed.life_stage) {
                    document.getElementById('food-stage').value = parsed.life_stage;
                }
                if (parsed.package_weight_g) {
                    document.getElementById('food-pkg').value = String(parsed.package_weight_g);
                }
                if (parsed.weight_basis) {
                    document.getElementById('food-weight-basis').value = parsed.weight_basis;
                }

                const tbody = document.getElementById('food-rations-tbody');
                if (tbody && Array.isArray(parsed.rations) && parsed.rations.length > 0) {
                    tbody.innerHTML = parsed.rations.map((r) => buildRationRowHtml(r)).join('');
                }

                if (statusEl) {
                    statusEl.textContent = `✅ ${res.message || 'Erkannt! Bitte Werte prüfen und speichern.'}`;
                }
            } catch (err) {
                if (statusEl) {
                    statusEl.classList.add('dog-ai-status--error');
                    statusEl.textContent = err.message || 'Fehler beim Verarbeiten des Fotos.';
                }
            } finally {
                target.value = '';
            }
        }
    });

    // -------------------------------------------------------------------------
    // Event Delegation (Form Submits)
    // -------------------------------------------------------------------------
    document.addEventListener('submit', async (e) => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        // Hinweis: form.getAttribute('id') statt form.id, da ein <input name="id"> im Formular form.id überschreibt!
        const formId = form.getAttribute('id') || '';
        if (formId.startsWith('dog-')) {
            e.preventDefault();
        }

        if (formId === 'dog-profile-form') {
            e.preventDefault();
            const fd = new FormData(form);
            const payload = Object.fromEntries(fd.entries());
            payload.action = 'save_profile';
            payload.neutered = fd.has('neutered') ? 1 : 0;

            const res = await KaiHttp.postJson(API_URL, payload);
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Speichern fehlgeschlagen.', true);
            }
            return;
        }

        if (formId === 'dog-weight-form') {
            e.preventDefault();
            const fd = new FormData(form);
            const res = await KaiHttp.postJson(API_URL, {
                action: 'add_weight',
                measured_at: fd.get('measured_at'),
                weight_kg: fd.get('weight_kg'),
                note: fd.get('note'),
            });
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Gewicht konnte nicht gespeichert werden.', true);
            }
            return;
        }

        if (formId === 'dog-food-form') {
            e.preventDefault();
            const fd = new FormData(form);
            const rations = collectRationsFromEditor();
            const payload = {
                action: 'save_food',
                id: fd.get('id') || null,
                manufacturer: fd.get('manufacturer'),
                name: fd.get('name'),
                food_type: fd.get('food_type'),
                life_stage: fd.get('life_stage'),
                package_weight_g: fd.get('package_weight_g') || null,
                set_as_active: fd.has('set_as_active') ? 1 : 0,
                rations,
            };

            const res = await KaiHttp.postJson(API_URL, payload);
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Futter konnte nicht gespeichert werden.', true);
            }
            return;
        }

        if (formId === 'dog-health-form') {
            e.preventDefault();
            const fd = new FormData(form);
            const payload = Object.fromEntries(fd.entries());
            payload.action = 'save_health_event';

            const res = await KaiHttp.postJson(API_URL, payload);
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Speichern fehlgeschlagen.', true);
            }
            return;
        }

        if (formId === 'dog-insurance-form') {
            e.preventDefault();
            const fd = new FormData(form);
            const payload = Object.fromEntries(fd.entries());
            payload.action = 'save_insurance';

            const res = await KaiHttp.postJson(API_URL, payload);
            if (res.success) {
                window.location.reload();
            } else {
                showToast(res.message || 'Speichern fehlgeschlagen.', true);
            }
            return;
        }

        if (formId === 'dog-journal-form') {
            e.preventDefault();
            const submitBtn = form.querySelector('button[type="submit"]');
            const origBtnText = submitBtn ? submitBtn.textContent : '';
            if (submitBtn) {
                submitBtn.setAttribute('disabled', 'disabled');
                submitBtn.textContent = '⏳ Speichern…';
            }

            try {
                const fd = new FormData(form);
                const payload = {
                    action: 'save_journal_entry',
                    id: fd.get('id') || null,
                    entry_date: fd.get('entry_date'),
                    mood: fd.get('mood'),
                    title: fd.get('title'),
                    content: fd.get('content'),
                    keep_photo_ids: journalPhotosState
                        .filter((item) => item.kind === 'existing' && item.id > 0)
                        .map((item) => item.id),
                    new_photos_base64: journalPhotosState
                        .filter((item) => item.kind === 'new' && item.base64)
                        .map((item) => item.base64),
                };

                const res = await KaiHttp.postJson(API_URL, payload);
                if (res && res.success === true) {
                    window.location.reload();
                } else {
                    showToast(res?.message || 'Tagebuch-Eintrag konnte nicht gespeichert werden.', true);
                }
            } catch (err) {
                showToast(err?.message || 'Netzwerkfehler beim Speichern.', true);
            } finally {
                if (submitBtn) {
                    submitBtn.removeAttribute('disabled');
                    submitBtn.textContent = origBtnText || '💾 Speichern';
                }
            }
        }
    });

    // Escape schließt offene Modale
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closeAllModals();
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        initWeightChart();
    });
})();
