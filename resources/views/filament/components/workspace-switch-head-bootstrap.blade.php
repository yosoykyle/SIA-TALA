@php($nonce = \Illuminate\Support\Facades\Vite::cspNonce())
<script @if (filled($nonce)) nonce="{{ $nonce }}" @endif data-tala-role-switch-bootstrap>
(() => {
    try {
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            sessionStorage.removeItem('talaRoleSwitchTransition');
            return;
        }
        const raw = sessionStorage.getItem('talaRoleSwitchTransition');
        if (! raw) {
            return;
        }
        const payload = JSON.parse(raw);
        const ts = Number(payload && payload.ts);
        const targetLabel = typeof (payload && payload.targetLabel) === 'string' ? payload.targetLabel.trim() : '';
        const targetContext = typeof (payload && payload.targetContext) === 'string' ? payload.targetContext.trim() : '';
        const fromLabel = typeof (payload && payload.fromLabel) === 'string' ? payload.fromLabel.trim() : '';
        const fromContext = typeof (payload && payload.fromContext) === 'string' ? payload.fromContext.trim() : '';
        const personName = typeof (payload && payload.personName) === 'string' ? payload.personName.trim() : '';
        const age = Date.now() - ts;
        if (! Number.isFinite(ts) || age >= 15000 || age < -1000 || ! targetLabel) {
            sessionStorage.removeItem('talaRoleSwitchTransition');
            return;
        }
        const root = document.documentElement;
        root.dataset.talaRoleSwitching = 'arriving';
        root.dataset.talaRoleTarget = targetLabel;
        if (targetContext) {
            root.dataset.talaRoleTargetContext = targetContext;
        }
        if (fromLabel) {
            root.dataset.talaRoleFrom = fromLabel;
        }
        if (fromContext) {
            root.dataset.talaRoleFromContext = fromContext;
        }
        if (personName) {
            root.dataset.talaRolePerson = personName;
        }
    } catch {
        try {
            sessionStorage.removeItem('talaRoleSwitchTransition');
        } catch {}
    }
})();
</script>
