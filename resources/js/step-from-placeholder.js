// Number fields that are left empty on purpose ("Kosong = ikut batas jenis sensor")
// show the inherited value as a grey placeholder. Browsers step an empty number
// field from 0, so the first arrow click / ArrowUp would jump 22 -> 1.
// For inputs marked data-step-from-placeholder, the first step from empty
// starts at the placeholder instead (22 -> 23). Typing, pasting and clearing
// are untouched, so leaving the field empty still means "follow the type".
const SELECTOR = 'input[type="number"][data-step-from-placeholder]';
const TYPED = /^(insert|delete|history|format)/;

function remember(e) {
    const el = e.target;
    if (el instanceof HTMLInputElement && el.matches(SELECTOR)) el._prevValue = el.value;
}

document.addEventListener('pointerdown', remember, true);
document.addEventListener('focusin', remember, true);
document.addEventListener('keydown', remember, true);

// Capture phase: runs before Alpine's x-model listener on the input itself,
// so the model receives the corrected value.
document.addEventListener('input', (e) => {
    const el = e.target;
    if (!(el instanceof HTMLInputElement) || !el.matches(SELECTOR)) return;
    const wasEmpty = el._prevValue === '';
    el._prevValue = el.value;
    if (!wasEmpty || el.value === '' || TYPED.test(e.inputType || '')) return;

    const base = parseFloat(el.placeholder);
    const delta = parseFloat(el.value); // stepped from 0, so value = +step / -step
    if (!Number.isFinite(base) || !Number.isFinite(delta)) return;

    el.value = String(parseFloat((base + delta).toFixed(10)));
    el._prevValue = el.value;
}, true);
