(function () {
    'use strict';
    const form = document.getElementById('tagbridge-banner-editor');
    if (!form || !window.tagbridgeConsentUI) return;
    const stage = document.getElementById('tagbridge-banner-stage');
    const defaults = JSON.parse(form.dataset.defaults);
    const defaultStrings = JSON.parse(form.dataset.strings);
    const fields = [...form.querySelectorAll('[data-banner-field]')];
    const texts = [...form.querySelectorAll('[data-banner-string]')];
    let preview;
    function luminance(hex) {
        const rgb = hex.slice(1).match(/../g).map(x => parseInt(x, 16) / 255);
        return rgb.map(x => x <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4)
            .reduce((sum, value, i) => sum + value * [0.2126, 0.7152, 0.0722][i], 0);
    }
    function contrast(a, b) {
        const values = [luminance(a), luminance(b)].sort((x, y) => y - x);
        return (values[0] + 0.05) / (values[1] + 0.05);
    }
    function render() {
        const appearance = { ...defaults };
        const strings = { ...defaultStrings };
        fields.forEach(field => { appearance[field.dataset.bannerField] = field.value; });
        texts.forEach(field => {
            if (field.value.trim()) strings[field.dataset.bannerString] = field.value.trim();
        });
        form.querySelector('[data-banner-palette]').hidden = appearance.theme !== 'custom';
        form.querySelector('[data-banner-contrast]').hidden =
            contrast(appearance.background, appearance.text) >= 4.5 &&
            contrast(appearance.primary, appearance.primary_text) >= 4.5;
        if (preview) preview.destroy();
        preview = window.tagbridgeConsentUI.mount(stage, {
            appearance, strings, privacyUrl: appearance.privacy_url || form.dataset.policy
        }, { preview: true });
    }
    fields.concat(texts).forEach(field => field.addEventListener('input', render));
    form.querySelector('[data-banner-reset]').addEventListener('click', render);
    form.querySelector('[data-banner-defaults]').addEventListener('click', () => {
        fields.forEach(field => { field.value = defaults[field.dataset.bannerField]; });
        texts.forEach(field => { field.value = ''; });
        render();
    });
    form.querySelectorAll('[data-banner-device]').forEach(button => {
        button.addEventListener('click', () => {
            stage.dataset.device = button.dataset.bannerDevice;
            form.querySelectorAll('[data-banner-device]').forEach(item => item.setAttribute('aria-pressed', String(item === button)));
        });
    });
    render();
})();
