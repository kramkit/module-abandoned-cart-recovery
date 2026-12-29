(function () {
    'use strict';
    const grant = /^#(confirm|review|stop)=([a-f0-9]{64})$/.exec(window.location.hash);
    if (!grant) {
        return;
    }
    window.history.replaceState(null, '', window.location.pathname + window.location.search);
    function populate() {
        const input = document.getElementById('recovery-code');
        if (input) {
            input.value = grant[2];
            input.form.querySelectorAll('button[name="operation"]').forEach(function (button) {
                if (button.value !== grant[1]) {
                    button.remove();
                }
            });
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', populate, {once: true});
    } else {
        populate();
    }
}());
