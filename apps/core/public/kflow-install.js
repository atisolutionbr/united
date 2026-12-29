(() => {
    'use strict';
    const standalone = matchMedia('(display-mode: standalone)');
    const inApp = () => standalone.matches || navigator.standalone === true ||
        matchMedia('(display-mode: window-controls-overlay)').matches;
    const ios = /iPhone|iPad|iPod/.test(navigator.userAgent) ||
        (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const installedKey = 'kflow-installed';
    const laterKey = 'kflow-next-invite';
    const get = key => { try { return localStorage.getItem(key); } catch { return null; } };
    const set = (key, value) => { try { localStorage.setItem(key, value); } catch {} };
    const invite = document.createElement('aside');
    invite.className = 'kflow-install';
    invite.hidden = true;
    invite.setAttribute('aria-labelledby', 'install-heading');
    invite.innerHTML = `<img src="/images/kflow-app-192.png" width="48" height="48" alt="">
        <strong id="install-heading">Deseja instalar o KFlow360?</strong>
        <div class="kf-install-actions">
          <button type="button" data-install class="btn btn-primary">Instalar</button>
          <button type="button" data-later class="btn btn-outline-secondary">Agora não</button>
        </div>
        <p data-help hidden></p>
        <button class="kf-install-done" type="button" data-done hidden>Já instalei</button>`;
    const install = invite.querySelector('[data-install]');
    const done = invite.querySelector('[data-done]');
    const later = invite.querySelector('[data-later]');
    const help = invite.querySelector('[data-help]');
    const manual = document.querySelector('[data-install-manual]');
    let nativePrompt, found = false, busy = false, dismissed = false;
    function installed() {
        found = true;
        set(installedKey, '1');
        nativePrompt = null;
        invite.hidden = true;
        if (manual) manual.hidden = true;
    }
    function pause() {
        dismissed = true;
        set(laterKey, String(Date.now() + 7 * 86400000));
        invite.hidden = true;
    }
    async function offer(force = false) {
        if (inApp()) return installed();
        if (found || busy) return;
        if (!force && (get(installedKey) || dismissed || Number(get(laterKey)) > Date.now())) return;
        if (!force && !nativePrompt && !ios) return;
        if (!invite.isConnected) document.body.append(invite);
        install.textContent = nativePrompt ? 'Instalar' : 'Como instalar';
        install.hidden = false;
        help.hidden = true;
        done.hidden = !!nativePrompt;
        invite.hidden = false;
    }
    function guide() {
        help.textContent = ios
            ? 'Abra no Safari. Toque em Compartilhar, depois em Adicionar à Tela de Início. Se aparecer Abrir como App da Web, ative e toque em Adicionar.'
            : 'Abra o menu do navegador e escolha Instalar aplicativo ou Adicionar à tela inicial. Se a opção não existir, tente abrir este site no Chrome ou Edge.';
        install.hidden = true;
        help.hidden = done.hidden = false;
        help.setAttribute('role', 'status');
    }
    window.addEventListener('beforeinstallprompt', event => {
        event.preventDefault();
        nativePrompt = event;
        detection.then(() => offer());
    });
    window.addEventListener('appinstalled', installed);
    standalone.addEventListener?.('change', () => { if (inApp()) installed(); });
    window.addEventListener('storage', e => {
        if (e.key === installedKey && e.newValue) installed();
        if (e.key === laterKey && Number(e.newValue) > Date.now()) invite.hidden = true;
    });
    later.onclick = pause;
    done.onclick = installed;
    manual?.addEventListener('click', () => { if (!found) offer(true); });
    install.onclick = async () => {
        if (busy || found) return;
        if (!nativePrompt) return guide();
        const prompt = nativePrompt;
        nativePrompt = null;
        busy = true;
        install.disabled = true;
        try {
            await prompt.prompt();
            const choice = await prompt.userChoice;
            if (choice.outcome === 'accepted') installed();
            else pause();
        } catch { if (!found) guide(); }
        finally { busy = false; install.disabled = false; }
    };
    async function detect() {
        if (inApp()) return installed();
        try {
            const apps = await navigator.getInstalledRelatedApps?.();
            if (apps?.some(a => a.platform === 'webapp' && a.url &&
                new URL(a.url, location.href).origin === location.origin &&
                new URL(a.url, location.href).pathname === '/manifest.webmanifest')) installed();
        } catch { /* Some browsers disable detection in private windows. */ }
    }
    const detection = detect();
    detection.then(() => {
        if (manual) manual.hidden = found || !!get(installedKey);
        if (ios) offer();
    });
    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register('/kflow-sw.js', {updateViaCache: 'none'}).catch(() => {
            // Navigation and login remain available without a service worker.
        });
    }
})();
