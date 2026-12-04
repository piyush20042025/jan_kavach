<?php
/**
 * Application settings.
 * @var array $grouped, $groupLabels
 * @var bool|null $isSuperAdmin
 * @var array|null $supportCenter
 */
$pageSubtitle = 'Behaviour that can be changed without touching the code';
$isSuperAdmin = $isSuperAdmin ?? \JanKavach\Core\Auth::isSuperAdmin();
$supportCenter = $supportCenter ?? ['mobile_number' => '+91 98765 43210', 'email' => 'support@jankavach.in', 'updated_at' => null];
$supportCenterRendered = false;

$groupIcons = [
    'general'      => 'bi-gear',
    'matching'     => 'bi-check2-square',
    'followup'     => 'bi-telephone',
    'security'     => 'bi-shield-lock',
    'upload'       => 'bi-upload',
    'notification' => 'bi-bell',
    'report'       => 'bi-file-bar-graph',
];

ob_start(); ?>
    <a href="<?= e(url('/settings/assessment-questions')) ?>" class="btn btn-sm btn-outline-primary">
        <i class="bi bi-clipboard-data me-1"></i>Assessment Questions
    </a>
    <a href="<?= e(url('/settings/eligibility-attributes')) ?>" class="btn btn-sm btn-outline-primary">
        <i class="bi bi-sliders me-1"></i>Eligibility Attributes
    </a>
<?php $pageActions = ob_get_clean();

require VIEW_PATH . '/partials/page-head.php'; ?>

<?php
$supportCenterRendered = false;
$supportCenterCardHtml = '';
if ($isSuperAdmin) {
    ob_start(); ?>
        <div class="col-lg-6" id="supportCenterCardCol">
            <div class="jk-card h-100 d-flex flex-column" id="supportCenterCard"
                 data-endpoint="<?= e(url('/api/admin/settings/support-center')) ?>">
                <div class="jk-card__head">
                    <h3 class="jk-card__title">
                        <i class="bi bi-headset"></i>Support Center
                    </h3>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:.7rem">
                        Super Admin Only
                    </span>
                </div>
                <div class="jk-card__body flex-grow-1 d-flex flex-column">
                    <div class="alert d-none py-2 px-3 small mb-3" id="supportCenterFeedback" role="alert"></div>

                    <div class="mb-3">
                        <label class="form-label" for="supportCenterMobile">
                            Support Mobile Number <span class="text-danger">*</span>
                        </label>
                        <input type="text"
                               class="form-control form-control-sm"
                               id="supportCenterMobile"
                               maxlength="20"
                               placeholder="+91 98765 43210"
                               value="<?= e($supportCenter['mobile_number'] ?? '') ?>">
                        <div class="invalid-feedback" id="supportCenterMobileError"></div>
                        <div class="form-text">Displayed to coordinators in the Flutter mobile app Support Center (10&ndash;15 digits).</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="supportCenterEmail">
                            Support Email ID <span class="text-danger">*</span>
                        </label>
                        <input type="email"
                               class="form-control form-control-sm"
                               id="supportCenterEmail"
                               maxlength="190"
                               placeholder="support@jankavach.in"
                               value="<?= e($supportCenter['email'] ?? '') ?>">
                        <div class="invalid-feedback" id="supportCenterEmailError"></div>
                        <div class="form-text">Official support email synced dynamically to the mobile application.</div>
                    </div>

                    <div class="mt-auto pt-2 border-top d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="text-muted small" id="supportCenterUpdatedMeta">
                            <?php if (!empty($supportCenter['updated_at'])): ?>
                                Last updated <?= fmt_datetime($supportCenter['updated_at']) ?>
                            <?php else: ?>
                                Default active configuration
                            <?php endif; ?>
                        </span>
                        <button type="button" class="btn btn-sm btn-primary" id="supportCenterSaveBtn">
                            <i class="bi bi-check-lg me-1"></i>Save Settings
                        </button>
                    </div>
                </div>
            </div>
        </div>
    <?php
    $supportCenterCardHtml = ob_get_clean();
}
?>

<form method="post" action="<?= e(url('/settings')) ?>" data-guard>
<?= csrf_field() ?>

<div class="row g-3">
    <?php foreach ($grouped as $group => $settings): ?>
        <div class="col-lg-6">
            <div class="jk-card h-100">
                <div class="jk-card__head">
                    <h3 class="jk-card__title">
                        <i class="bi <?= e($groupIcons[$group] ?? 'bi-gear') ?>"></i>
                        <?= e($groupLabels[$group] ?? ucfirst($group)) ?>
                    </h3>
                </div>
                <div class="jk-card__body">
                    <?php foreach ($settings as $setting): ?>
                        <div class="mb-3">
                            <?php if ($setting['value_type'] === 'bool'): ?>
                                <div class="form-check form-switch">
                                    <input type="hidden" name="settings[<?= e($setting['setting_key']) ?>]" value="0">
                                    <input class="form-check-input" type="checkbox"
                                           id="s_<?= e($setting['setting_key']) ?>"
                                           name="settings[<?= e($setting['setting_key']) ?>]" value="1"
                                           <?= $setting['setting_value'] === '1' ? 'checked' : '' ?>
                                           <?= (int)$setting['is_editable'] === 0 ? 'disabled' : '' ?>>
                                    <label class="form-check-label" for="s_<?= e($setting['setting_key']) ?>">
                                        <?= e($setting['label']) ?>
                                    </label>
                                </div>
                                <?php if (!empty($setting['description'])): ?>
                                    <div class="form-text ms-4"><?= e($setting['description']) ?></div>
                                <?php endif; ?>

                            <?php elseif ($setting['value_type'] === 'text' || $setting['value_type'] === 'json'): ?>
                                <label class="form-label" for="s_<?= e($setting['setting_key']) ?>">
                                    <?= e($setting['label']) ?>
                                </label>
                                <textarea class="form-control form-control-sm" rows="3"
                                          id="s_<?= e($setting['setting_key']) ?>"
                                          name="settings[<?= e($setting['setting_key']) ?>]"
                                          <?= (int)$setting['is_editable'] === 0 ? 'readonly' : '' ?>><?= e($setting['setting_value']) ?></textarea>
                                <?php if (!empty($setting['description'])): ?>
                                    <div class="form-text"><?= e($setting['description']) ?></div>
                                <?php endif; ?>

                            <?php else: ?>
                                <label class="form-label" for="s_<?= e($setting['setting_key']) ?>">
                                    <?= e($setting['label']) ?>
                                </label>
                                <input type="<?= $setting['value_type'] === 'int' ? 'number' : 'text' ?>"
                                       class="form-control form-control-sm"
                                       id="s_<?= e($setting['setting_key']) ?>"
                                       name="settings[<?= e($setting['setting_key']) ?>]"
                                       value="<?= e($setting['setting_value']) ?>"
                                       <?= $setting['value_type'] === 'int' ? 'min="0"' : '' ?>
                                       <?= (int)$setting['is_editable'] === 0 ? 'readonly' : '' ?>>
                                <?php if (!empty($setting['description'])): ?>
                                    <div class="form-text"><?= e($setting['description']) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php if ($group === 'upload' && $isSuperAdmin): ?>
            <?php $supportCenterRendered = true; ?>
            <?= $supportCenterCardHtml ?>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$supportCenterRendered && $isSuperAdmin): ?>
        <?= $supportCenterCardHtml ?>
    <?php endif; ?>
</div>

<div class="jk-card">
    <div class="jk-card__body d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="text-muted small">
            <i class="bi bi-info-circle me-1"></i>
            Changes are written to the audit trail and take effect immediately for every user.
        </span>
        <button type="submit" class="btn btn-primary">
            <i class="bi bi-check-lg me-1"></i>Save Settings
        </button>
    </div>
</div>
</form>

<div class="jk-card">
    <div class="jk-card__head">
        <h3 class="jk-card__title"><i class="bi bi-bell"></i>Notification Channels</h3>
    </div>
    <div class="jk-card__body">
        <p class="text-muted small">
            In-app notifications work today. Email, SMS and WhatsApp are scaffolded but not connected:
            every notification row already carries channel flags and a dispatch status, so a delivery worker
            can pick up pending rows once a gateway is configured &mdash; no schema change is needed.
            Switching a channel on here has no effect until that integration exists.
        </p>
        <?php if (can('settings.manage')): ?>
            <form method="post" action="<?= e(url('/notifications/generate')) ?>" class="d-inline">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-arrow-repeat me-1"></i>Generate notifications now
                </button>
            </form>
            <span class="text-muted small ms-2">
                Sweeps for overdue follow-ups, pending documents and stalled applications.
                In production this would run on a schedule.
            </span>
        <?php endif; ?>
    </div>
</div>

<?php if ($isSuperAdmin): ?>
<?php \JanKavach\Core\View::startSection('scripts'); ?>
<script>
(function () {
    const cardEl = document.getElementById('supportCenterCard');
    if (!cardEl) return;

    const endpoint = cardEl.dataset.endpoint || '/api/admin/settings/support-center';
    const mobileEl = document.getElementById('supportCenterMobile');
    const emailEl = document.getElementById('supportCenterEmail');
    const mobileErrEl = document.getElementById('supportCenterMobileError');
    const emailErrEl = document.getElementById('supportCenterEmailError');
    const feedbackEl = document.getElementById('supportCenterFeedback');
    const metaEl = document.getElementById('supportCenterUpdatedMeta');
    const saveBtn = document.getElementById('supportCenterSaveBtn');

    let isSaving = false;

    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        const formToken = document.querySelector('input[name="_token"]');
        return (window.JK_CONFIG && window.JK_CONFIG.csrfToken)
            || (formToken && formToken.value)
            || (meta && meta.getAttribute('content'))
            || '';
    }

    function clearFeedback() {
        if (feedbackEl) {
            feedbackEl.textContent = '';
            feedbackEl.className = 'alert d-none py-2 px-3 small mb-3';
        }
        [mobileEl, emailEl].forEach(function (input) {
            if (input) input.classList.remove('is-invalid');
        });
        if (mobileErrEl) mobileErrEl.textContent = '';
        if (emailErrEl) emailErrEl.textContent = '';
    }

    function showFeedback(message, type) {
        if (feedbackEl) {
            const cls = type === 'error' ? 'alert-danger' : 'alert-success';
            feedbackEl.className = 'alert ' + cls + ' py-2 px-3 small mb-3';
            feedbackEl.textContent = message;
        }
        if (window.JK && typeof window.JK.notify === 'function') {
            window.JK.notify(message, type === 'error' ? 'error' : 'success');
        }
    }

    function setFieldError(input, errorEl, message) {
        if (input) input.classList.add('is-invalid');
        if (errorEl) errorEl.textContent = message;
    }

    function validateInputs() {
        clearFeedback();
        const mobile = mobileEl ? mobileEl.value.trim().replace(/\s+/g, ' ') : '';
        const email = emailEl ? emailEl.value.trim().toLowerCase() : '';
        let valid = true;

        if (!mobile) {
            setFieldError(mobileEl, mobileErrEl, 'Support mobile number is required.');
            valid = false;
        } else if (mobile.length > 20) {
            setFieldError(mobileEl, mobileErrEl, 'Support mobile number cannot exceed 20 characters.');
            valid = false;
        } else if (!/^\+?[0-9][0-9\s\-]*[0-9]$/.test(mobile)) {
            setFieldError(mobileEl, mobileErrEl, 'Use digits, spaces, hyphens, and an optional leading +.');
            valid = false;
        } else {
            const digits = mobile.replace(/\D+/g, '');
            if (digits.length < 10 || digits.length > 15) {
                setFieldError(mobileEl, mobileErrEl, 'Support mobile number must contain between 10 and 15 digits.');
                valid = false;
            }
        }

        if (!email) {
            setFieldError(emailEl, emailErrEl, 'Support email ID is required.');
            valid = false;
        } else if (email.length > 190) {
            setFieldError(emailEl, emailErrEl, 'Support email ID cannot exceed 190 characters.');
            valid = false;
        } else if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) {
            setFieldError(emailEl, emailErrEl, 'Please enter a valid support email address.');
            valid = false;
        }

        return { valid, mobile, email };
    }

    function applyData(data) {
        if (!data) return;
        if (mobileEl && typeof data.mobile_number === 'string') {
            mobileEl.value = data.mobile_number;
        }
        if (emailEl && typeof data.email === 'string') {
            emailEl.value = data.email;
        }
        if (metaEl && data.updated_at) {
            metaEl.textContent = 'Last updated ' + data.updated_at;
        }
    }

    async function loadCurrentSettings() {
        try {
            const response = await fetch(endpoint, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
            });
            if (!response.ok) return;
            const payload = await response.json();
            if (payload && payload.success && payload.data) {
                applyData(payload.data);
            }
        } catch (e) {
            // Keep server-rendered values cleanly if background fetch fails.
        }
    }

    async function saveSupportCenter() {
        if (isSaving) return;

        const check = validateInputs();
        if (!check.valid) {
            showFeedback('Please fix the highlighted Support Center fields before saving.', 'error');
            return;
        }

        const originalHtml = saveBtn ? saveBtn.innerHTML : '';
        isSaving = true;
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Saving...';
        }

        try {
            const response = await fetch(endpoint, {
                method: 'PUT',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': getCsrfToken()
                },
                body: JSON.stringify({
                    mobile_number: check.mobile,
                    email: check.email
                })
            });

            const rawText = await response.text();
            let payload = null;
            try {
                payload = rawText ? JSON.parse(rawText) : null;
            } catch (parseErr) {
                payload = null;
            }

            if (response.status === 419 || (payload && payload.csrf)) {
                throw new Error((payload && payload.message) || 'Session expired. Please refresh and try again.');
            }

            if (!response.ok || !payload || payload.success !== true) {
                if (payload && payload.errors) {
                    if (payload.errors.mobile_number) {
                        setFieldError(mobileEl, mobileErrEl, payload.errors.mobile_number);
                    }
                    if (payload.errors.email) {
                        setFieldError(emailEl, emailErrEl, payload.errors.email);
                    }
                }
                throw new Error((payload && payload.message) || ('Failed to save Support Center settings (HTTP ' + response.status + ').'));
            }

            applyData(payload.data || { mobile_number: check.mobile, email: check.email });
            showFeedback(payload.message || 'Support Center settings saved successfully.', 'success');
        } catch (err) {
            showFeedback((err && err.message) || 'Unable to save Support Center settings.', 'error');
        } finally {
            isSaving = false;
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.innerHTML = originalHtml;
            }
        }
    }

    if (saveBtn) {
        saveBtn.addEventListener('click', saveSupportCenter);
    }

    [mobileEl, emailEl].forEach(function (input) {
        if (!input) return;
        input.addEventListener('input', function () {
            input.classList.remove('is-invalid');
        });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                saveSupportCenter();
            }
        });
    });

    loadCurrentSettings();
})();
</script>
<?php \JanKavach\Core\View::endSection(); ?>
<?php endif; ?>
