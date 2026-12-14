(function () {
    'use strict';

    const pending = new Map();

    window.addEventListener('submit', (event) => {
        if (!pending.has(event.target)) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);

    window.addEventListener('submit', (event) => {
        const form = event.target;
        const submitter = event.submitter;
        const method = submitter?.getAttribute('formmethod') || form.method;
        const target = submitter?.getAttribute('formtarget') || form.target;
        if (event.defaultPrevented || method.toLowerCase() !== 'post' || (target && target.toLowerCase() !== '_self')) return;

        const controls = new Set(Array.from(form.elements).filter(control =>
            !control.matches(':disabled') && (control.type === 'submit' || control.type === 'image')));
        if (submitter && !submitter.matches(':disabled')) controls.add(submitter);
        const state = {controls, busy: form.getAttribute('aria-busy')};
        pending.set(form, state);
        form.setAttribute('aria-busy', 'true');

        function disableControls() {
            if (pending.get(form) !== state) return;
            window.clearTimeout(state.timer);
            for (const control of controls) {
                control.disabled = true;
                control.dataset.submitPending = '';
            }
        }

        // Keep the clicked button's name/value in the native request before disabling it.
        state.disable = disableControls;
        form.addEventListener('formdata', disableControls, {once: true});
        state.timer = window.setTimeout(disableControls, 0);
    });

    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        for (const [form, state] of pending) {
            window.clearTimeout(state.timer);
            form.removeEventListener('formdata', state.disable);
            for (const control of state.controls) {
                if (!control.hasAttribute('data-submit-pending')) continue;
                control.disabled = false;
                delete control.dataset.submitPending;
            }
            if (state.busy === null) form.removeAttribute('aria-busy');
            else form.setAttribute('aria-busy', state.busy);
        }
        pending.clear();
    });
})();
